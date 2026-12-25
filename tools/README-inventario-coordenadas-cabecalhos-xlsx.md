# Inventário estrutural de coordenadas candidatas a cabeçalho

Este scanner prepara a revisão humana de layouts sem extrair rótulos ou valores.

## O que ele consulta

- Metadados de xl/workbook.xml e xl/_rels/workbook.xml.rels para identificar abas e worksheets.
- Atributo r de elementos row para identificar o número da linha.
- Atributo r de elementos c para registrar coordenadas A1.

## O que ele não consulta

- Não consulta atributo t (tipo de armazenamento).
- Não lê fórmulas, valores, índices de shared strings, textos ou conteúdo de células.
- Não abre xl/sharedStrings.xml.
- Não conecta ao SQLite, não importa dados e não altera planilhas originais.

## Limites

- Primeiras 40 linhas de cada aba.
- Até 256 coordenadas registradas por linha; linhas maiores são marcadas como truncadas.
- 8 MiB para cada parte de metadados e 128 MiB por worksheet.
- XLSX somente; arquivos XLS legados não são processados.

## Execução (PowerShell)

```powershell
php .\tools\inventariar-coordenadas-cabecalhos-xlsx.php
```

Com caminhos explícitos:

```powershell
php .\tools\inventariar-coordenadas-cabecalhos-xlsx.php C:\NewtelSistema\newdoc\planilhas-excel inventario-coordenadas-cabecalhos.json
```

O JSON contém nome relativo do arquivo, nome da aba, número da linha, quantidade de células e coordenadas. Esses dados são somente evidência estrutural: não identificam semanticamente um cabeçalho e não aprovam allowlists.

## Próxima etapa

Revisar os perfis estruturais por família de layout e selecionar manualmente as coordenadas candidatas. Somente depois da aprovação explícita de cada allowlist o leitor controlado poderá comparar rótulos nessas coordenadas. Não executar o leitor contra as planilhas reais antes dessa revisão.