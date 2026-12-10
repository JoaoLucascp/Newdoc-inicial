<#
.SYNOPSIS
  Remove o NewDOC Helper deste usuário: encerra o pareamento, apaga o protocolo, a credencial e os arquivos.
#>
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Continue'

$destino = Join-Path $env:LOCALAPPDATA 'NewDOC\Helper'
$exe = Join-Path $destino 'NewDoc.Helper.exe'

Write-Host 'NewDOC Helper - desinstalação' -ForegroundColor Cyan
Write-Host "Pasta: $destino"

if (Test-Path $exe) {
    Write-Host 'Encerrando o pareamento no servidor...'
    try { & $exe '--logout' } catch { Write-Warning "Não foi possível avisar o servidor: $($_.Exception.Message)" }
}
Get-Process -Name 'NewDoc.Helper' -ErrorAction SilentlyContinue | Stop-Process -Force
cmdkey /delete:NewDoc.Helper.Token | Out-Null
Remove-Item -Path 'HKCU:\Software\Classes\newdoc' -Recurse -Force -ErrorAction SilentlyContinue
$temporarios = Join-Path $env:TEMP 'NewDOC'
if (Test-Path $temporarios) { Remove-Item -Path $temporarios -Recurse -Force -ErrorAction SilentlyContinue }
if (Test-Path $destino) { Remove-Item -Path $destino -Recurse -Force -ErrorAction SilentlyContinue }

Write-Host 'Desinstalação concluída. Se este computador foi pareado, peça ao administrador para conferir a lista de Dispositivos autorizados.' -ForegroundColor Green
