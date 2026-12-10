<#
.SYNOPSIS
  Instala o NewDOC Helper na pasta do usuário (sem administrador) e registra o protocolo newdoc://.
.NOTES
  Pacote autocontido: não exige .NET nem SDK instalados.
#>
param(
    [string]$BaseUrl,
    [switch]$Silencioso
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$origem = Split-Path -Parent $MyInvocation.MyCommand.Path
$destino = Join-Path $env:LOCALAPPDATA 'NewDOC\Helper'
$exeOrigem = Join-Path $origem 'NewDoc.Helper.exe'
$configOrigem = Join-Path $origem 'helper.config.json'
$configDestino = Join-Path $destino 'helper.config.json'
$exeDestino = Join-Path $destino 'NewDoc.Helper.exe'
$utf8 = New-Object System.Text.UTF8Encoding($false)

function Get-ConfiguredUrl([string]$caminho) {
    if (-not (Test-Path $caminho)) { return '' }
    try {
        $json = Get-Content -Path $caminho -Raw | ConvertFrom-Json
        return [string]$json.BaseUrl
    } catch {
        return ''
    }
}

function ConvertTo-BaseUrl([string]$valor) {
    $texto = $valor.Trim().TrimEnd('/')
    if ($texto -notmatch '^https?://[A-Za-z0-9._-]+(:[0-9]{1,5})?$') {
        throw "Endereço inválido: '$valor'. Use o formato http://servidor:8000 ou https://servidor (sem caminho)."
    }
    return $texto
}

if (-not (Test-Path $exeOrigem)) {
    throw 'NewDoc.Helper.exe não foi encontrado ao lado deste instalador. Extraia o pacote completo antes de instalar.'
}

Write-Host ''
Write-Host 'NewDOC Helper - instalação' -ForegroundColor Cyan
Write-Host "Pasta de instalação: $destino"
Write-Host 'Este pacote é autocontido: não precisa de .NET nem do SDK instalados.'
Write-Host ''

$padrao = $BaseUrl
if ([string]::IsNullOrWhiteSpace($padrao)) {
    $doPacote = Get-ConfiguredUrl $configOrigem
    $instalado = Get-ConfiguredUrl $configDestino
    $ehLocal = ($doPacote -match '^https?://(localhost|127\.0\.0\.1)(:|$)')
    if (($doPacote -eq '' -or $ehLocal) -and $instalado -ne '') {
        $padrao = $instalado
    } else {
        $padrao = $doPacote
    }
}
if (-not $Silencioso) {
    $resposta = Read-Host "Endereço do servidor NewDOC [$padrao] (ENTER para confirmar)"
    if ($resposta.Trim() -ne '') { $padrao = $resposta.Trim() }
}
$url = ConvertTo-BaseUrl $padrao
$uri = [Uri]$url
Write-Host "Servidor configurado: $url"

if ($uri.Scheme -eq 'http' -and @('localhost', '127.0.0.1') -notcontains $uri.Host) {
    Write-Warning 'O endereço usa HTTP sem criptografia: o e-mail, a senha do pareamento e os arquivos trafegam em texto puro na rede.'
    if (-not $Silencioso) {
        $continuar = Read-Host 'Digite S para continuar mesmo assim'
        if ($continuar -notmatch '^[Ss]') { Write-Host 'Instalação cancelada.'; exit 1 }
    }
}

try {
    $resposta = Invoke-WebRequest -Uri ($url + '/login') -UseBasicParsing -TimeoutSec 8
    Write-Host "Servidor respondeu (HTTP $($resposta.StatusCode))." -ForegroundColor Green
} catch {
    Write-Warning "Não foi possível falar com o servidor em ${url}: $($_.Exception.Message)"
    if (-not $Silencioso) {
        $continuar = Read-Host 'Digite S para instalar mesmo assim'
        if ($continuar -notmatch '^[Ss]') { Write-Host 'Instalação cancelada.'; exit 1 }
    }
}

Get-Process -Name 'NewDoc.Helper' -ErrorAction SilentlyContinue | Stop-Process -Force
New-Item -ItemType Directory -Path $destino -Force | Out-Null
Unblock-File -Path $exeOrigem -ErrorAction SilentlyContinue
Copy-Item -Path $exeOrigem -Destination $exeDestino -Force
foreach ($extra in @('desinstalar-helper.ps1', 'desinstalar-helper.cmd')) {
    $caminho = Join-Path $origem $extra
    if (Test-Path $caminho) { Copy-Item -Path $caminho -Destination (Join-Path $destino $extra) -Force }
}
$config = @{ BaseUrl = $url } | ConvertTo-Json
[System.IO.File]::WriteAllText($configDestino, $config, $utf8)

$chave = 'HKCU:\Software\Classes\newdoc'
New-Item -Path $chave -Force | Out-Null
Set-ItemProperty -Path $chave -Name '(default)' -Value 'URL:NewDOC Helper'
New-ItemProperty -Path $chave -Name 'URL Protocol' -Value '' -PropertyType String -Force | Out-Null
New-Item -Path "$chave\shell\open\command" -Force | Out-Null
Set-ItemProperty -Path "$chave\shell\open\command" -Name '(default)' -Value ('"{0}" "%1"' -f $exeDestino)
$registrado = (Get-ItemProperty -Path "$chave\shell\open\command").'(default)'

Write-Host ''
Write-Host 'Instalação concluída.' -ForegroundColor Green
Write-Host "Pasta do helper:   $destino"
Write-Host "Servidor:          $url"
Write-Host "Protocolo newdoc:  $registrado"
Write-Host ''

if (-not $Silencioso) {
    $parear = Read-Host 'Parear este computador agora? Você informará seu e-mail e senha do NewDOC uma única vez (S/n)'
    if ($parear -notmatch '^[Nn]') {
        & $exeDestino
    } else {
        Write-Host 'Sem problema: o helper pedirá o login no primeiro clique em "Abrir no aplicativo".'
    }
}
