# Convertit import_fiches.tsv (séparateur tab) en import_fiches_v3.csv (RFC 4180).
#
# v3 change vs v2 :
#   - retire les colonnes o:resource_class et o:item_set (configurées au niveau
#     du processeur BulkImport, pas besoin dans le CSV, elles créent conflit).
$src = "D:\Repos\Bibliotheque-numerique-EAE\fiches_import\import_fiches.tsv"
$dst = "D:\Repos\Bibliotheque-numerique-EAE\fiches_import\import_fiches_v3.csv"

# Colonnes à retirer (redondantes avec la config du processeur BulkImport)
$colsToDrop = @('o:resource_class', 'o:item_set')

$lines = Get-Content -LiteralPath $src -Encoding UTF8
if ($lines.Count -lt 2) { throw "Fichier source vide ou sans données." }

# Détecter les colonnes à garder à partir de la ligne d'entête
$headers = $lines[0] -split "`t"
$keepIdx = @()
for ($i = 0; $i -lt $headers.Count; $i++) {
    if ($colsToDrop -notcontains $headers[$i]) { $keepIdx += $i }
}

$csv = foreach ($line in $lines) {
    if ([string]::IsNullOrWhiteSpace($line)) { continue }
    $fields = $line -split "`t"
    $selected = foreach ($i in $keepIdx) { $fields[$i] }
    $quoted = foreach ($f in $selected) {
        '"' + ($f -replace '"', '""') + '"'
    }
    $quoted -join ','
}

# UTF-8 SANS BOM : le BOM colle au nom de la première colonne (ex.
# "﻿dcterms:title") et casse la reconnaissance automatique des entêtes
# préfixées par le module BulkImport.
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[System.IO.File]::WriteAllLines($dst, $csv, $utf8NoBom)

Write-Host "OK : $dst créé, $($csv.Count) lignes."
Write-Host "Colonnes conservées : $($headers | Where-Object { $colsToDrop -notcontains $_ })"
Get-Content -LiteralPath $dst -TotalCount 2
