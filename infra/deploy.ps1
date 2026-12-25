<#
.SYNOPSIS
  Déploie La Dépêche du Septentrion sur l'hébergement Camoo par FTP (T009), sans SSH.

.DESCRIPTION
  1. Prépare une copie de production dans un dossier de travail (composer install --no-dev).
  2. Envoie par FTP seulement les fichiers modifiés depuis le dernier envoi (manifeste de hachages).
  3. Appelle POST /_deploy/migrate avec le jeton de déploiement pour appliquer les migrations.

  Le fichier .env n'est jamais envoyé : il est déposé une fois à la main sur le serveur,
  hors de la racine web si Camoo le permet.

  Deux dispositions :
   - Split  (recommandée) : le code dans -RemoteAppDir, le contenu de public/ dans -RemoteWebDir.
            public/app-root.php indique au site où se trouve le code (-ServerAppPath, chemin absolu côté serveur).
   - Single : tout le projet dans -RemoteWebDir ; le .htaccess racine renvoie vers public/ et bloque le reste.

  -Archive (Single seulement) : envoie les fichiers modifiés dans une seule archive zip, décompressée sur le
  serveur par un script à usage unique protégé par le jeton de déploiement. Bien plus rapide quand l'hébergeur
  limite le débit fichier par fichier (Camoo : une dizaine de secondes par fichier).

  Variables d'environnement attendues : DDS_FTP_HOST, DDS_FTP_USER, DDS_FTP_PASSWORD, DDS_DEPLOY_TOKEN.

.EXAMPLE
  .\infra\deploy.ps1 -SiteUrl https://www.exemple.cm -Layout Split -RemoteAppDir /dds -RemoteWebDir /public_html -ServerAppPath /home/compte/dds
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$SiteUrl,
    [ValidateSet('Split', 'Single')][string]$Layout = 'Split',
    [string]$RemoteAppDir = '/dds',
    [string]$RemoteWebDir = '/public_html',
    [string]$ServerAppPath = '',
    [switch]$Ftps,
    [switch]$DryRun,
    [switch]$Archive,
    [switch]$SkipMigrate
)

$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$work = Join-Path $repo 'storage\deploy'
$build = Join-Path $work 'build'
$manifestPath = Join-Path $work "manifest-$Layout.json"

foreach ($name in 'DDS_FTP_HOST', 'DDS_FTP_USER', 'DDS_FTP_PASSWORD') {
    if (-not [Environment]::GetEnvironmentVariable($name)) { throw "Variable d'environnement manquante : $name" }
}
if ($Layout -eq 'Split' -and -not $ServerAppPath) { throw 'En disposition Split, -ServerAppPath est obligatoire.' }

# 1. Copie de production
Write-Host '1/3 Préparation de la copie de production'
if (Test-Path $build) { Remove-Item -Recurse -Force $build }
New-Item -ItemType Directory -Force $build | Out-Null
foreach ($item in 'app', 'bin', 'database', 'public', 'templates', 'composer.json', 'composer.lock', '.htaccess') {
    Copy-Item -Recurse -Force (Join-Path $repo $item) (Join-Path $build $item)
}
# Données produites sur le serveur (pages en cache, médias, visuels publicitaires, direct) : jamais envoyées depuis le poste
foreach ($dir in 'public\cache', 'public\media', 'public\pub', 'public\alertes', 'public\direct') {
    $path = Join-Path $build $dir
    if (Test-Path $path) { Remove-Item -Recurse -Force $path }
}
foreach ($dir in 'storage\cache', 'storage\logs') {
    New-Item -ItemType Directory -Force (Join-Path $build $dir) | Out-Null
    Set-Content -Path (Join-Path $build "$dir\.gitkeep") -Value '' -Encoding ascii
}
Set-Content -Path (Join-Path $build 'storage\.htaccess') -Value 'Require all denied' -Encoding ascii
if ($Layout -eq 'Split') {
    $escaped = $ServerAppPath.Replace("'", "\'")
    Set-Content -Path (Join-Path $build 'public\app-root.php') -Value "<?php return '$escaped';" -Encoding ascii
}

$composer = if ($env:COMPOSER_PHAR) { @('php', $env:COMPOSER_PHAR) } else { @('composer') }
Push-Location $build
$previousPreference = $ErrorActionPreference
$ErrorActionPreference = 'Continue'  # composer écrit sa progression sur stderr
try {
    & $composer[0] $composer[1..($composer.Length - 1)] install --no-dev --optimize-autoloader --no-interaction --no-progress
    if ($LASTEXITCODE -ne 0) { throw 'composer install a échoué' }
} finally { Pop-Location; $ErrorActionPreference = $previousPreference }

# 2. Liste des envois : chemin local -> chemin distant
$files = Get-ChildItem -Recurse -File $build
$plan = @{}
foreach ($f in $files) {
    $rel = $f.FullName.Substring($build.Length + 1).Replace('\', '/')
    if ($Layout -eq 'Split') {
        if ($rel.StartsWith('public/')) { $remote = "$RemoteWebDir/" + $rel.Substring(7) }
        elseif ($rel -eq '.htaccess') { continue }
        else { $remote = "$RemoteAppDir/$rel" }
    } else {
        $remote = "$RemoteWebDir/$rel"
    }
    $plan[$remote] = $f.FullName
}

$previous = @{}
if (Test-Path $manifestPath) {
    (Get-Content $manifestPath -Raw | ConvertFrom-Json).PSObject.Properties | ForEach-Object { $previous[$_.Name] = $_.Value }
}
$current = @{}
$changed = New-Object System.Collections.Generic.List[string]
foreach ($remote in $plan.Keys) {
    $hash = (Get-FileHash -Algorithm SHA256 $plan[$remote]).Hash
    $current[$remote] = $hash
    if ($previous[$remote] -ne $hash) { $changed.Add($remote) }
}
Write-Host ("2/3 Envoi FTP : {0} fichier(s) modifié(s) sur {1}" -f $changed.Count, $plan.Count)

if ($Archive -and $Layout -ne 'Single') { throw '-Archive ne fonctionne qu''en disposition Single.' }
if ($Archive -and -not $DryRun -and $changed.Count -gt 0) {
    if (-not $env:DDS_DEPLOY_TOKEN) { throw "Variable d'environnement manquante : DDS_DEPLOY_TOKEN" }
    Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
    $suffix = -join ((48..57) + (97..122) | Get-Random -Count 24 | ForEach-Object { [char]$_ })
    $zipName = "envoi-$suffix.zip"
    $zipPath = Join-Path $work $zipName
    if (Test-Path $zipPath) { Remove-Item -Force $zipPath }
    $zip = [System.IO.Compression.ZipFile]::Open($zipPath, 'Create')
    try {
        foreach ($remote in $changed) {
            $entry = $remote.Substring($RemoteWebDir.Length).TrimStart('/')  # barres obliques, pas de \ (PowerShell 5.1)
            [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $plan[$remote], $entry, 'Optimal') | Out-Null
        }
    } finally { $zip.Dispose() }
    $sha = [System.Security.Cryptography.SHA256]::Create()
    $tokenHash = -join ($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($env:DDS_DEPLOY_TOKEN)) | ForEach-Object { $_.ToString('x2') })
    $extractor = Join-Path $work "_extract-$suffix.php"
    $code = (Get-Content (Join-Path $PSScriptRoot 'extract.php') -Raw -Encoding utf8).Replace('__TOKEN_HASH__', $tokenHash).Replace('__ARCHIVE__', $zipName)
    [IO.File]::WriteAllText($extractor, $code, (New-Object System.Text.UTF8Encoding $false))  # sans BOM : declare(strict_types) doit venir en premier
    Write-Host ("   Archive : {0:N0} Ko" -f ((Get-Item $zipPath).Length / 1KB))
    $netrc = Join-Path $work 'netrc.tmp'
    Set-Content -Path $netrc -Encoding ascii -Value ("machine {0} login {1} password {2}" -f $env:DDS_FTP_HOST, $env:DDS_FTP_USER, $env:DDS_FTP_PASSWORD)
    try {
        foreach ($pair in @(@($zipPath, "$RemoteWebDir/storage/$zipName"), @($extractor, "$RemoteWebDir/public/_extract-$suffix.php"))) {
            $ErrorActionPreference = 'Continue'
            & curl.exe --silent --show-error --retry 5 --retry-delay 5 --retry-all-errors --ftp-create-dirs --netrc-file $netrc -T $pair[0] ("ftp://{0}{1}" -f $env:DDS_FTP_HOST, $pair[1])
            $ErrorActionPreference = 'Stop'
            if ($LASTEXITCODE -ne 0) { throw "Échec de l'envoi de $($pair[1]) (curl $LASTEXITCODE)" }
        }
    } finally { Remove-Item -Force -ErrorAction SilentlyContinue $netrc, $extractor, $zipPath }
    $result = Invoke-RestMethod -Method Post -Uri ($SiteUrl.TrimEnd('/') + "/_extract-$suffix.php") -Headers @{ 'X-Deploy-Token' = $env:DDS_DEPLOY_TOKEN } -TimeoutSec 300
    Write-Host "   Fichiers écrits sur le serveur : $($result.written)"
    $current | ConvertTo-Json | Set-Content -Path $manifestPath -Encoding utf8
} elseif (-not $DryRun -and $changed.Count -gt 0) {
    # Identifiants dans un fichier netrc temporaire plutôt que sur la ligne de commande
    $netrc = Join-Path $work 'netrc.tmp'
    Set-Content -Path $netrc -Encoding ascii -Value ("machine {0} login {1} password {2}" -f $env:DDS_FTP_HOST, $env:DDS_FTP_USER, $env:DDS_FTP_PASSWORD)
    try {
        # Le code d'abord, public/index.php en dernier pour limiter la fenêtre où les deux ne correspondent pas
        $ordered = $changed | Sort-Object { if ($_ -like '*/index.php' -and $_.StartsWith($RemoteWebDir)) { 1 } else { 0 } }, { $_ }
        $done = 0
        $sent = @{}
        foreach ($k in $previous.Keys) { $sent[$k] = $previous[$k] }
        foreach ($remote in $ordered) {
            $curlArgs = @('--silent', '--show-error', '--retry', '3', '--retry-delay', '3', '--retry-all-errors', '--ftp-create-dirs', '--netrc-file', $netrc, '-T', $plan[$remote], ("ftp://{0}{1}" -f $env:DDS_FTP_HOST, $remote))
            if ($Ftps) { $curlArgs = @('--ssl-reqd') + $curlArgs }
            $ErrorActionPreference = 'Continue'
            & curl.exe @curlArgs
            $ErrorActionPreference = 'Stop'
            if ($LASTEXITCODE -ne 0) {
                # On garde la trace de ce qui est parti pour reprendre là où l'envoi s'est arrêté
                $sent | ConvertTo-Json | Set-Content -Path $manifestPath -Encoding utf8
                throw "Échec de l'envoi de $remote (curl $LASTEXITCODE). Relancez le script pour reprendre."
            }
            $sent[$remote] = $current[$remote]
            $done++
            if ($done % 50 -eq 0) { Write-Host "   $done / $($changed.Count)" }
        }
    } finally { Remove-Item -Force -ErrorAction SilentlyContinue $netrc }
    $current | ConvertTo-Json | Set-Content -Path $manifestPath -Encoding utf8
}

# 3. Migrations
if ($SkipMigrate -or $DryRun) {
    Write-Host '3/3 Migrations non lancées'
} else {
    if (-not $env:DDS_DEPLOY_TOKEN) { throw "Variable d'environnement manquante : DDS_DEPLOY_TOKEN" }
    Write-Host '3/3 Migrations'
    $result = Invoke-RestMethod -Method Post -Uri ($SiteUrl.TrimEnd('/') + '/_deploy/migrate') -Headers @{ 'X-Deploy-Token' = $env:DDS_DEPLOY_TOKEN }
    if ($result.applied.Count -eq 0) { Write-Host '   Base déjà à jour' } else { Write-Host ('   Appliquées : ' + ($result.applied -join ', ')) }
}

Write-Host 'Déploiement terminé.'
