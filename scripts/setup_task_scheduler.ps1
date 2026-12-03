# ==============================================================================
# Installe la tâche Windows planifiée pour l'ingestion hebdomadaire.
#
# Lance ce script UNE FOIS en tant qu'admin :
#   PowerShell -ExecutionPolicy Bypass -File setup_task_scheduler.ps1
#
# La tâche « BibliothequeEAE-Ingestion » sera créée avec :
#   - Trigger : chaque dimanche à 2h du matin
#   - Action  : lance weekly_ingestion.ps1 avec les paramètres par défaut
#   - Utilisateur : celui qui lance ce script d'installation
#   - Réveille l'ordinateur si en veille
# ==============================================================================

param(
    [string]$TaskName = "BibliothequeEAE-Ingestion",
    [string]$Time = "02:00"
)

$RepoRoot   = "D:\Repos\Bibliotheque-numerique-EAE"
$ScriptPath = Join-Path $RepoRoot "scripts\weekly_ingestion.ps1"

if (-not (Test-Path $ScriptPath)) {
    Write-Error "Script d'ingestion introuvable : $ScriptPath"
    exit 1
}

# Vérifie admin (nécessaire pour créer une tâche planifiée système)
$isAdmin = ([Security.Principal.WindowsPrincipal] `
    [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole( `
    [Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin) {
    Write-Warning "Ce script doit être lancé en administrateur pour créer la tâche."
    Write-Host "Relance dans un PowerShell admin, ou installe manuellement via Task Scheduler."
    exit 1
}

# Supprime la tâche existante si présente (idempotent)
Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue | Unregister-ScheduledTask -Confirm:$false

# Action : lancer PowerShell qui exécute le script
$action = New-ScheduledTaskAction `
    -Execute "PowerShell.exe" `
    -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$ScriptPath`""

# Trigger : chaque dimanche à l'heure spécifiée
$trigger = New-ScheduledTaskTrigger -Weekly -DaysOfWeek Sunday -At $Time

# Paramètres : réveille le PC, retry en cas d'échec, timeout 6h
$settings = New-ScheduledTaskSettingsSet `
    -WakeToRun `
    -StartWhenAvailable `
    -RestartCount 2 `
    -RestartInterval (New-TimeSpan -Minutes 30) `
    -ExecutionTimeLimit (New-TimeSpan -Hours 6) `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries

# Principal : utilisateur courant, avec les plus hauts privilèges
$principal = New-ScheduledTaskPrincipal `
    -UserId "$env:USERDOMAIN\$env:USERNAME" `
    -LogonType Interactive `
    -RunLevel Highest

# Enregistre la tâche
Register-ScheduledTask `
    -TaskName $TaskName `
    -Description "Bibliothèque numérique EAE — ingestion hebdomadaire (edenaeden.org + wiki + YouTube Whisper + import Omeka + réindex pgvector)" `
    -Action $action `
    -Trigger $trigger `
    -Settings $settings `
    -Principal $principal | Out-Null

Write-Host ""
Write-Host "✓ Tâche « $TaskName » créée avec succès" -ForegroundColor Green
Write-Host "   Prochain lancement : dimanche à $Time"
Write-Host ""
Write-Host "Commandes utiles :"
Write-Host "  - Voir la tâche          : Get-ScheduledTask -TaskName $TaskName"
Write-Host "  - Lancer manuellement    : Start-ScheduledTask -TaskName $TaskName"
Write-Host "  - Voir dernière exécution: Get-ScheduledTaskInfo -TaskName $TaskName"
Write-Host "  - Désinstaller           : Unregister-ScheduledTask -TaskName $TaskName -Confirm:`$false"
Write-Host ""
Write-Host "Logs d'ingestion : $RepoRoot\scripts\logs\"
