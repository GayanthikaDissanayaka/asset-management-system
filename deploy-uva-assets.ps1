$ErrorActionPreference = 'Stop'

$ProjectRoot = $PSScriptRoot
$FrontendRoot = Join-Path $ProjectRoot 'frontend'
$BackendRoot = Join-Path $ProjectRoot 'backend'
$FrontendDeploy = 'C:\xampp\htdocs\uva-assets'
$BackendDeploy = 'C:\xampp\htdocs\uva-assets-api'
$Php = 'C:\xampp\php\php.exe'
$ComposerPhar = Join-Path $env:USERPROFILE 'composer.phar'
$NeedsKeyGeneration = $false

function Invoke-Robocopy {
    param([string[]] $Arguments)
    & robocopy @Arguments
    $code = $LASTEXITCODE
    if ($code -gt 7) {
        throw "robocopy failed with exit code $code."
    }
}

function Invoke-PhpArtisan {
    param([string[]] $Arguments)
    & $Php artisan @Arguments
    if ($LASTEXITCODE -ne 0) {
        throw "php artisan $($Arguments -join ' ') failed with exit code $LASTEXITCODE."
    }
}

if (-not (Test-Path -LiteralPath $Php -PathType Leaf)) {
    throw "XAMPP PHP was not found at $Php."
}

Write-Host '[1/8] Building frontend'
Push-Location $FrontendRoot
try {
    if (-not (Test-Path -LiteralPath (Join-Path $FrontendRoot 'node_modules') -PathType Container)) {
        npm install
        if ($LASTEXITCODE -ne 0) { throw 'npm install failed; frontend deployment stopped.' }
    }
    npm run build
    if ($LASTEXITCODE -ne 0) { throw 'npm run build failed; frontend deployment stopped.' }
} finally {
    Pop-Location
}

Write-Host '[2/8] Mirroring frontend build to C:\xampp\htdocs\uva-assets'
$FrontendBuild = Join-Path $FrontendRoot 'build'
if (-not (Test-Path -LiteralPath $FrontendBuild -PathType Container)) {
    throw "Frontend build output is missing: $FrontendBuild"
}
Invoke-Robocopy @($FrontendBuild, $FrontendDeploy, '/MIR', '/R:2', '/W:2')

Write-Host '[3/8] Mirroring Laravel source to C:\xampp\htdocs\uva-assets-api'
$ExcludedDirs = @(
    (Join-Path $BackendRoot '.git'),
    (Join-Path $BackendRoot '.claude'),
    (Join-Path $BackendRoot '.postman'),
    (Join-Path $BackendRoot 'node_modules'),
    (Join-Path $BackendRoot 'tests'),
    (Join-Path $BackendRoot 'storage\logs'),
    (Join-Path $BackendRoot 'storage\app'),
    (Join-Path $BackendRoot 'storage\framework\cache'),
    (Join-Path $BackendRoot 'storage\framework\sessions'),
    (Join-Path $BackendRoot 'storage\framework\views'),
    (Join-Path $BackendRoot 'vendor')
)
$RootScratchFiles = @(Get-ChildItem -LiteralPath $BackendRoot -File -Filter '*.txt' | Select-Object -ExpandProperty Name)
$BackendCopyArgs = @($BackendRoot, $BackendDeploy, '/MIR', '/R:2', '/W:2', '/XD') + $ExcludedDirs + @('/XF', '.env', '.env.*') + $RootScratchFiles
Invoke-Robocopy $BackendCopyArgs

Write-Host '[4/8] Checking the deployed environment file'
$DeployedEnv = Join-Path $BackendDeploy '.env'
if (-not (Test-Path -LiteralPath $DeployedEnv -PathType Leaf)) {
    Copy-Item -LiteralPath (Join-Path $BackendRoot '.env.production.example') -Destination $DeployedEnv
    $NeedsKeyGeneration = $true
    Write-Warning 'A new .env was created. Fill in and verify its database settings before using the application.'
} else {
    Write-Host 'Existing server .env preserved.'
}

Write-Host '[5/8] Installing production Composer dependencies'
$PhpModules = @(& $Php -m)
if ($LASTEXITCODE -ne 0 -or $PhpModules -notcontains 'gd') {
    throw 'The XAMPP PHP GD extension is required by the locked PhpSpreadsheet dependency. Enable extension=gd in C:\xampp\php\php.ini, restart Apache, then rerun this script. This script does not edit php.ini.'
}
Push-Location $BackendDeploy
try {
    $Composer = Get-Command composer -ErrorAction SilentlyContinue
    if ($Composer) {
        & $Composer.Source install --no-dev --optimize-autoloader
    } elseif (Test-Path -LiteralPath $ComposerPhar -PathType Leaf) {
        & $Php $ComposerPhar install --no-dev --optimize-autoloader
    } else {
        throw "Composer is not on PATH and $ComposerPhar was not found."
    }
    if ($LASTEXITCODE -ne 0) { throw 'composer install failed.' }
} finally {
    Pop-Location
}

if ($NeedsKeyGeneration -or -not (Select-String -LiteralPath $DeployedEnv -Pattern '^APP_KEY=\s*$', -Quiet)) {
    Push-Location $BackendDeploy
    try { Invoke-PhpArtisan @('key:generate', '--force') } finally { Pop-Location }
}

Write-Host '[6/8] Creating Laravel storage directories and checking write access'
$StorageDirs = @('storage\app\public', 'storage\framework\cache', 'storage\framework\sessions', 'storage\framework\views', 'storage\logs')
foreach ($relative in $StorageDirs) {
    $path = Join-Path $BackendDeploy $relative
    New-Item -ItemType Directory -Force -Path $path | Out-Null
    $probe = Join-Path $path ('.deploy-write-check-' + [guid]::NewGuid().ToString('N'))
    try { [System.IO.File]::WriteAllText($probe, 'write check') }
    catch { throw "Storage directory is not writable: $path. Grant write access to the Apache/PHP user." }
    finally { Remove-Item -LiteralPath $probe -Force -ErrorAction SilentlyContinue }
}

Write-Host '[7/8] Preparing Laravel caches and public storage link'
Push-Location $BackendDeploy
try {
    try {
        Invoke-PhpArtisan @('storage:link')
    } catch {
        Write-Warning 'Could not create the storage symlink (Windows may require Developer Mode or an elevated terminal). Copying current public uploads as a fallback; repeat this copy after future uploads.'
        $PublicStorage = Join-Path $BackendDeploy 'public\storage'
        New-Item -ItemType Directory -Force -Path $PublicStorage | Out-Null
        Invoke-Robocopy @((Join-Path $BackendDeploy 'storage\app\public'), $PublicStorage, '/E', '/XO', '/R:2', '/W:2')
        Write-Warning 'The public disk URL is already derived from APP_URL, which should be http://localhost/uva-assets-api/public; it resolves to /uva-assets-api/public/storage.'
    }
    Invoke-PhpArtisan @('config:clear')
    Invoke-PhpArtisan @('route:clear')
    Invoke-PhpArtisan @('view:clear')
    Invoke-PhpArtisan @('config:cache')

    $routesJson = & $Php artisan route:list --json
    if ($LASTEXITCODE -ne 0) { throw 'php artisan route:list failed; route caching was skipped.' }
    $routeData = $routesJson | ConvertFrom-Json
    $hasClosure = @($routeData | Where-Object { $_.action -match 'Closure|\{closure\}' }).Count -gt 0
    if ($hasClosure) {
        Write-Warning 'Route actions contain closures; route:cache was skipped.'
    } else {
        Invoke-PhpArtisan @('route:cache')
    }
} finally {
    Pop-Location
}

Write-Host ''
Write-Host 'Deployment steps completed.'
Write-Host 'Frontend: http://localhost/uva-assets/'
Write-Host 'API:      http://localhost/uva-assets-api/public/api/'
Write-Host 'Public GET endpoint: http://localhost/uva-assets-api/public/api/public/stats'
Write-Host 'Reminder: verify database settings and backups, then run php artisan migrate --force manually in C:\xampp\htdocs\uva-assets-api.'
