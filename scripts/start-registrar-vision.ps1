param(
    [Parameter(Mandatory)] [string] $Python,
    [Parameter(Mandatory)] [string] $Models,
    [string[]] $PackageFolders
)
$ErrorActionPreference = 'Stop'
$project = Split-Path $PSScriptRoot -Parent
$key = Join-Path $project 'storage/registrar-vision-secret.json'
if (-not $env:REGISTRAR_VISION_TOKEN) {
    $env:REGISTRAR_VISION_TOKEN = (Get-Content -LiteralPath $key -Raw | ConvertFrom-Json).token
}
$env:REGISTRAR_VISION_MODELS = (Resolve-Path -LiteralPath $Models).Path
if ($PackageFolders) {
    $env:PYTHONPATH = ($PackageFolders | ForEach-Object { (Resolve-Path -LiteralPath $_).Path }) -join [IO.Path]::PathSeparator
}
& $Python (Join-Path $PSScriptRoot 'registrar_vision.py')
exit $LASTEXITCODE
