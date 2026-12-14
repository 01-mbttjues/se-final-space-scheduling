param([switch]$Init, [switch]$Demo, [int]$Port = 8000)

$phpExe = (Get-Command php -ErrorAction Stop).Source
$extensionFolder = Join-Path (Split-Path $phpExe) 'ext'
$phpOptions = @()
if ((& $phpExe -m) -notcontains 'pdo_sqlite' -or (& $phpExe -m) -notcontains 'mbstring') {
    $phpOptions = @('-d', "extension_dir=$extensionFolder")
    foreach ($extension in @('pdo_sqlite', 'mbstring')) {
        if ((& $phpExe @phpOptions -m) -notcontains $extension) {
            $phpOptions += @('-d', "extension=$extension")
        }
    }
}
foreach ($extension in @('pdo_sqlite', 'mbstring')) {
    if ((& $phpExe @phpOptions -m) -notcontains $extension) {
        throw "PHP needs the $extension extension enabled."
    }
}

if ($Init -or $Demo) {
    $seedOptions = @()
    if ($Demo) { $seedOptions += '--demo' }
    & $phpExe @phpOptions (Join-Path $PSScriptRoot 'database/init.php') @seedOptions
    exit $LASTEXITCODE
} else {
    & $phpExe @phpOptions (Join-Path $PSScriptRoot 'database/init.php')
    if ($LASTEXITCODE -ne 0) {
        throw 'Database initialization or upgrade failed.'
    }
    & $phpExe @phpOptions -S "127.0.0.1:$Port" -t (Join-Path $PSScriptRoot 'public')
}
exit $LASTEXITCODE
