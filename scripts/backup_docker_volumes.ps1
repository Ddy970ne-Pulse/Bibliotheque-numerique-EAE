# Backup quotidien des volumes Docker critiques (MySQL Omeka + PostgreSQL pgvector).
# Rotation sur 14 jours. Destination : Google Drive (synchro cloud automatique).
#
# Usage : .\backup_docker_volumes.ps1
# Planifier via Task Scheduler : tous les jours à 23h30 par exemple.

$ErrorActionPreference = "Stop"
$BackupRoot = "D:\Google Drive\Eden A Eden\backups\docker"
$Date = Get-Date -Format "yyyy-MM-dd_HHmm"
$RetentionDays = 14

# Créer dossier backup si absent
New-Item -ItemType Directory -Force -Path $BackupRoot | Out-Null

Write-Host "=== Backup Docker volumes $Date ==="

# 1. Dump MySQL Omeka
$MysqlFile = "$BackupRoot\omeka_mysql_$Date.sql.gz"
Write-Host "[1/2] Dump MySQL Omeka -> $MysqlFile"
cd "D:\Repos\Bibliotheque-numerique-EAE"

# Lit les credentials depuis .env
$envContent = Get-Content ".env" | Where-Object { $_ -match "^MYSQL_" }
$mysqlDb = ($envContent | Where-Object { $_ -match "MYSQL_DATABASE=" }) -replace "MYSQL_DATABASE=", ""
$mysqlRootPwd = ($envContent | Where-Object { $_ -match "MYSQL_ROOT_PASSWORD=" }) -replace "MYSQL_ROOT_PASSWORD=", ""

# Dump avec root pour tous les droits + --no-tablespaces pour éviter warning PROCESS
# MYSQL_PWD en variable d'env, pas en argument CLI (évite "password insecure")
docker compose exec -T -e MYSQL_PWD="$mysqlRootPwd" db mysqldump `
    --single-transaction --quick --lock-tables=false --no-tablespaces `
    --routines --triggers --events `
    -u root "$mysqlDb" | `
    & "C:\Program Files\7-Zip\7z.exe" a -tgzip -si "$MysqlFile"

if (Test-Path $MysqlFile) {
    $sizeMB = [math]::Round((Get-Item $MysqlFile).Length / 1MB, 2)
    Write-Host "  OK : $sizeMB MB"
} else {
    Write-Error "  FAIL : dump MySQL vide"
}

# 2. Dump PostgreSQL pgvector
$PgFile = "$BackupRoot\vectors_pg_$Date.sql.gz"
Write-Host "[2/2] Dump PostgreSQL pgvector -> $PgFile"

$vectorsUser = ($envContent | Where-Object { $_ -match "VECTORS_USER=" }) -replace "VECTORS_USER=", ""
$vectorsDb = ($envContent | Where-Object { $_ -match "VECTORS_DATABASE=" }) -replace "VECTORS_DATABASE=", ""
if (-not $vectorsUser) { $vectorsUser = "vectors" }
if (-not $vectorsDb) { $vectorsDb = "vectors" }

docker compose exec -T vectors pg_dump -U "$vectorsUser" -d "$vectorsDb" | `
    & "C:\Program Files\7-Zip\7z.exe" a -tgzip -si "$PgFile"

if (Test-Path $PgFile) {
    $sizeMB = [math]::Round((Get-Item $PgFile).Length / 1MB, 2)
    Write-Host "  OK : $sizeMB MB"
} else {
    Write-Error "  FAIL : dump pgvector vide"
}

# 3. Rotation : supprimer backups > RetentionDays jours
Write-Host "Rotation : suppression des backups > $RetentionDays jours"
Get-ChildItem "$BackupRoot" -Filter "*.sql.gz" | `
    Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-$RetentionDays) } | `
    ForEach-Object {
        Write-Host "  rm $($_.Name)"
        Remove-Item $_.FullName
    }

Write-Host "=== Backup terminé ==="
