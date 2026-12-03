# ==============================================================================
# Bibliotheque numerique EAE - orchestrateur d'ingestion hebdomadaire
# ==============================================================================
#
# Ce script est prevu pour tourner sans surveillance via Windows Task Scheduler,
# tous les dimanches a 2h du matin. Il enchaine :
#
#   1. Refresh inventaire edenaeden.org + wiki.edenaeden.org
#   2. Telechargement des nouveaux PDF detectes
#   3. Refresh inventaire chaine YouTube @EDENAEDEN + liste nouvelles videos
#   4. Whisper sur les nouvelles videos (limit 20 max, GPU si dispo)
#   5. Copie des nouveaux .pdf et .txt vers fiches_import/ (bind-mounte Docker)
#   6. Import Omeka via scripts PHP (dedup par dcterms:identifier)
#   7. Reindex chunks + pgvector pour les nouveaux items
#   8. Resume dans log + fichier de synthese "last_ingestion.txt"
#
# Chaque etape est robuste : si une source echoue, le reste continue. Le log
# unique agrege tout. Idempotent : rejouable sans effet de bord.
#
# Prerequis (cote PC) :
#   - Python 3.11+ avec : yt-dlp, faster-whisper, requests, beautifulsoup4
#   - Docker Desktop en marche
#   - GPU NVIDIA optionnelle (accelere Whisper x5-10)
#
# Config personnalisable en tete (WHISPER_MODEL, MAX_VIDEOS, etc.)
#
# Installation Task Scheduler : voir setup_task_scheduler.ps1
# ==============================================================================

param(
    [string]$WhisperModel = "large-v3",
    [int]$MaxVideos = 20,
    [switch]$SkipWhisper = $false,
    [switch]$SkipDownload = $false,
    [switch]$DryRun = $false
)

$ErrorActionPreference = "Continue"
$startTime = Get-Date

# Force Python a utiliser UTF-8 pour stdout/stderr, sinon les scripts Python
# 3.14 sur console Windows utilisent cp1252 par defaut et crashent des qu'un
# titre YouTube contient un accent (UnicodeEncodeError sur ́ etc.).
$env:PYTHONIOENCODING = "utf-8"
$env:PYTHONUTF8 = "1"

# --- Paths ---
$RepoRoot   = "D:\Repos\Bibliotheque-numerique-EAE"
$DriveRoot  = "D:\Google Drive\Eden A Eden"
$ScriptsDir = Join-Path $DriveRoot "firebase-rag\scripts"
$LogDir     = Join-Path $RepoRoot "scripts\logs"
$ImportDir  = Join-Path $RepoRoot "fiches_import"

New-Item -Path $LogDir -ItemType Directory -Force | Out-Null
$LogFile = Join-Path $LogDir ("ingestion_{0}.log" -f (Get-Date -Format "yyyy-MM-dd_HHmm"))
$Summary = Join-Path $RepoRoot "scripts\last_ingestion.txt"

function Log([string]$msg) {
    $line = "[{0}] {1}" -f (Get-Date -Format "HH:mm:ss"), $msg
    Write-Host $line
    Add-Content -Path $LogFile -Value $line
}

function LogSection([string]$title) {
    Log ""
    Log ("=" * 70)
    Log "  $title"
    Log ("=" * 70)
}

# --- Verifications preliminaires ---
LogSection ("Ingestion hebdomadaire - demarrage " + (Get-Date -Format 'yyyy-MM-dd HH:mm'))
Log "Repo    : $RepoRoot"
Log "Drive   : $DriveRoot"
Log "Whisper : $WhisperModel (max $MaxVideos videos)"
Log "Log     : $LogFile"

if (-not (Test-Path $ScriptsDir)) {
    Log "! Dossier scripts Python introuvable : $ScriptsDir"
    exit 1
}

# Verifie Docker
try {
    docker version --format '{{.Server.Version}}' > $null 2>&1
    if ($LASTEXITCODE -ne 0) { throw }
} catch {
    Log "! Docker n'est pas en marche. Lance Docker Desktop et relance."
    exit 1
}
Log "OK Docker en marche"

Push-Location $RepoRoot

# ==============================================================================
# ETAPE 1 - Crawl edenaeden.org + wiki
# ==============================================================================
LogSection "1. Crawl edenaeden.org + wiki"

try {
    Push-Location $ScriptsDir
    py -3.14 edenaeden_crawl_nouveautes.py --deep 2>&1 | Out-String | ForEach-Object { Log $_ }
    Pop-Location
    Log "OK crawl termine"
} catch {
    Log "! Erreur crawl : $_"
}

# ==============================================================================
# ETAPE 2 - Download nouveaux PDF edenaeden.org
# ==============================================================================
LogSection "2. Download nouveaux PDF"

$nouveautesCsv = Join-Path $DriveRoot "edenaeden_nouveautes.csv"
if ($SkipDownload) {
    Log "Skip download (-SkipDownload)"
} elseif (-not (Test-Path $nouveautesCsv)) {
    Log "Pas de fichier nouveautes.csv, rien a telecharger"
} else {
    try {
        Push-Location $ScriptsDir
        py -3.14 edenaeden_download_2026.py 2>&1 | Out-String | ForEach-Object { Log $_ }
        Pop-Location
        Log "OK download termine"
    } catch {
        Log "! Erreur download : $_"
    }
}

# ==============================================================================
# ETAPE 3 - Refresh inventaire YouTube + filtrage nouvelles videos
# ==============================================================================
LogSection "3. Refresh inventaire YouTube @EDENAEDEN"

try {
    Push-Location $ScriptsDir
    py -3.14 youtube_list_channel.py 2>&1 | Out-String | ForEach-Object { Log $_ }
    Pop-Location
    Log "OK inventaire refresh"
} catch {
    Log "! Erreur YouTube list : $_"
}

# ==============================================================================
# ETAPE 4 - Whisper sur nouvelles videos
# ==============================================================================
LogSection "4. Whisper $WhisperModel (limit $MaxVideos)"

if ($SkipWhisper) {
    Log "Skip Whisper (-SkipWhisper)"
} else {
    try {
        Push-Location $ScriptsDir
        py -3.14 whisper_batch_recent_fast.py --limit $MaxVideos --model $WhisperModel 2>&1 | Out-String | ForEach-Object { Log $_ }
        Pop-Location
        Log "OK Whisper termine"
    } catch {
        Log "! Erreur Whisper : $_"
    }
}

# ==============================================================================
# ETAPE 4.5 - Reformatage editorial des nouvelles transcriptions Whisper
# ==============================================================================
# Transforme chaque .txt brut Whisper en .md structure (dialogue identifie,
# sections, prieres, notes de bas de page) + .pdf, via Claude Opus. Le .txt
# brut est SUPPRIME apres succes.
LogSection "4.5 Reformatage editorial Whisper -> Markdown + PDF"

if ($SkipWhisper) {
    Log "Skip reformatage (Whisper a ete skip)"
} else {
    try {
        Push-Location $ScriptsDir
        py -3.14 whisper_to_editorial.py --batch --limit $MaxVideos 2>&1 | Out-String | ForEach-Object { Log $_ }
        Pop-Location
        Log "OK reformatage termine"
    } catch {
        Log "! Erreur reformatage : $_"
    }
}

# ==============================================================================
# ETAPE 5 - Copie des nouveaux fichiers vers fiches_import (Docker mount)
# ==============================================================================
LogSection "5. Copie nouveaux fichiers vers fiches_import/"

# a) PDF edenaeden
$srcEdenaeden = Join-Path $DriveRoot "_downloads_edenaeden_2026"
$dstEdenaeden = Join-Path $ImportDir "edenaeden_2026"
New-Item -Path $dstEdenaeden -ItemType Directory -Force | Out-Null

if (Test-Path $srcEdenaeden) {
    $newPdfs = @(Get-ChildItem "$srcEdenaeden\*.pdf" | Where-Object {
        -not (Test-Path (Join-Path $dstEdenaeden $_.Name))
    })
    foreach ($f in $newPdfs) {
        Copy-Item -Path $f.FullName -Destination $dstEdenaeden
        Log ("PDF copie : " + $f.Name)
    }
    Log ("PDF nouveaux copies : " + $newPdfs.Count)
} else {
    Log "Dossier PDF edenaeden absent"
}

# b) Transcriptions reformulees (MD + PDF editoriaux)
# Depuis l'etape 4.5, Whisper -> whisper_to_editorial produit du MD + PDF
# dans Etudes\Transcriptions_Editoriales\. On importe les deux.
$srcEditorial = Join-Path $DriveRoot "Etudes\Transcriptions_Editoriales"
$dstEditorial = Join-Path $ImportDir "transcriptions_editoriales"
New-Item -Path $dstEditorial -ItemType Directory -Force | Out-Null

if (Test-Path $srcEditorial) {
    $newEds = @(Get-ChildItem "$srcEditorial\*.pdf", "$srcEditorial\*.md" | Where-Object {
        -not (Test-Path (Join-Path $dstEditorial $_.Name))
    })
    foreach ($f in $newEds) {
        Copy-Item -Path $f.FullName -Destination $dstEditorial
        Log ("Transcription editoriale copiee : " + $f.Name)
    }
    Log ("Transcriptions editoriales copiees : " + $newEds.Count)
} else {
    Log "Dossier Transcriptions_Editoriales absent (pas de retro ou de nouveautes reformulees)"
}

# c) Legacy : copie encore les .txt bruts restants (devrait etre vide depuis
#    que whisper_to_editorial supprime les .txt apres reformulation)
$srcTrans = Join-Path $DriveRoot "Etudes\Transcriptions_Whisper"
$dstTrans = Join-Path $ImportDir "transcriptions_whisper"
New-Item -Path $dstTrans -ItemType Directory -Force | Out-Null

if (Test-Path $srcTrans) {
    $newTxts = @(Get-ChildItem "$srcTrans\*.txt" -ErrorAction SilentlyContinue | Where-Object {
        -not (Test-Path (Join-Path $dstTrans $_.Name))
    })
    foreach ($f in $newTxts) {
        Copy-Item -Path $f.FullName -Destination $dstTrans
        Log ("Transcription brute (legacy) copiee : " + $f.Name)
    }
    if ($newTxts.Count -gt 0) {
        Log ("Transcriptions brutes legacy copiees : " + $newTxts.Count + " (devraient etre 0 depuis V2.3)")
    }
}

# ==============================================================================
# ETAPE 6 - Import Omeka via scripts PHP (dedup automatique)
# ==============================================================================
LogSection "6. Import Omeka (PDF + transcriptions)"

if ($DryRun) {
    Log "DRY RUN - pas d'import reel"
    docker compose exec -T omeka php /var/www/html/modules/AiLibrarian/scripts/import_pdfs_batch.php 2>&1 | Out-String | ForEach-Object { Log $_ }
    docker compose exec -T omeka php /var/www/html/modules/AiLibrarian/scripts/import_transcriptions_editoriales_to_omeka.php 2>&1 | Out-String | ForEach-Object { Log $_ }
} else {
    Log "Import PDF..."
    $pdfOutput = docker compose exec -T omeka php /var/www/html/modules/AiLibrarian/scripts/import_pdfs_batch.php --apply 2>&1 | Out-String
    Log $pdfOutput

    Log "Import transcriptions editoriales (V2.3 : MD -> HTML)..."
    $trOutput = docker compose exec -T omeka php /var/www/html/modules/AiLibrarian/scripts/import_transcriptions_editoriales_to_omeka.php --apply 2>&1 | Out-String
    Log $trOutput

    # Extraction des IDs crees uniquement (lignes commencant par +).
    # La regex precedente matchait aussi "= deja present -> item #XXXX",
    # ce qui gonflait la liste avec des faux positifs.
    $newIds = @()
    $combined = $pdfOutput + "`n" + $trOutput
    foreach ($line in ($combined -split "`n")) {
        # Ligne "+ ... -> item #NNNN" ou "+ ... item #NNNN"
        if ($line -match '^\s*\+.*item\s*#(\d+)') {
            $newIds += $matches[1]
        }
    }
    $newIds = @($newIds | Sort-Object -Unique)
    Log ("IDs nouveaux items : " + $newIds.Count + " - " + ($newIds -join ', '))

    # ETAPE 7 - Reindex
    if ($newIds.Count -gt 0) {
        LogSection ("7. Reindex " + $newIds.Count + " nouveaux items")
        # Passage des IDs comme arguments separes (pas comme string unique)
        # pour que docker exec les propage bien au script PHP.
        $args = @('compose', 'exec', '-T', 'omeka', 'php',
                  '/var/www/html/modules/AiLibrarian/scripts/reindex_new_fiches.php') + $newIds
        & docker @args 2>&1 | Out-String | ForEach-Object { Log $_ }
        Log "OK reindex terminee"
    } else {
        Log "Aucun nouvel item a reindexer"
    }
}

# ==============================================================================
# Resume final
# ==============================================================================
$duration = [math]::Round(((Get-Date) - $startTime).TotalMinutes, 1)
LogSection ("Termine en " + $duration + " minutes")

$summaryText = @"
Derniere ingestion : $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')
Duree              : $duration min
Whisper modele     : $WhisperModel
Log complet        : $LogFile
"@
Set-Content -Path $Summary -Value $summaryText -Encoding UTF8

Pop-Location
exit 0
