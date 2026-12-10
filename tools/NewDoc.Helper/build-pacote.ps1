<#
.SYNOPSIS
  Gera o pacote autocontido do NewDOC Helper (Windows x64) com o endereço do servidor embutido.
.EXAMPLE
  powershell -ExecutionPolicy Bypass -File .\tools\NewDoc.Helper\build-pacote.ps1 -BaseUrl http://192.168.0.10:8000
#>
param(
    [Parameter(Mandatory = $true)][string]$BaseUrl
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$utf8Bom = New-Object System.Text.UTF8Encoding($true)
$utf8 = New-Object System.Text.UTF8Encoding($false)

$url = $BaseUrl.Trim().TrimEnd('/')
if ($url -notmatch '^https?://[A-Za-z0-9._-]+(:[0-9]{1,5})?$') {
    throw "BaseUrl inválido: '$BaseUrl'. Use http://servidor:8000 ou https://servidor (sem caminho)."
}
if (-not (Get-Command dotnet -ErrorAction SilentlyContinue)) {
    throw 'O SDK do .NET 8 é necessário apenas nesta máquina de build, não nos colaboradores.'
}

$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$root = Resolve-Path (Join-Path $here '..\..')
$project = Join-Path $here 'NewDoc.Helper.csproj'
$publish = Join-Path $root 'dist\helper-publish'
$package = Join-Path $root 'dist\NewDOC-Helper'
$zip = Join-Path $root 'dist\NewDOC-Helper.zip'

Remove-Item -Path $publish, $package, $zip -Recurse -Force -ErrorAction SilentlyContinue
New-Item -ItemType Directory -Path $publish, $package -Force | Out-Null

dotnet publish $project -c Release -r win-x64 --self-contained true `
    -p:PublishSingleFile=true -p:IncludeNativeLibrariesForSelfExtract=true `
    -p:EnableCompressionInSingleFile=true -p:DebugType=none -o $publish
if ($LASTEXITCODE -ne 0) { throw 'Falha ao compilar o helper.' }

Copy-Item -Path (Join-Path $publish 'NewDoc.Helper.exe') -Destination $package -Force
[System.IO.File]::WriteAllText((Join-Path $package 'helper.config.json'), (@{ BaseUrl = $url } | ConvertTo-Json), $utf8)
foreach ($arquivo in @('instalar-helper.ps1', 'instalar-helper.cmd', 'desinstalar-helper.ps1', 'desinstalar-helper.cmd', 'LEIA-ME.txt')) {
    Copy-Item -Path (Join-Path $here ('pacote\' + $arquivo)) -Destination $package -Force
}

Compress-Archive -Path (Join-Path $package '*') -DestinationPath $zip -Force
$tamanho = [math]::Round((Get-Item $zip).Length / 1MB, 1)
Write-Host "Pacote gerado: $zip ($tamanho MB)" -ForegroundColor Green
Write-Host "Servidor embutido: $url"
Write-Host 'Distribua o ZIP aos colaboradores: eles só precisam extrair e abrir instalar-helper.cmd.'
