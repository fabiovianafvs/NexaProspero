# Nexa Próspero - Gera as planilhas de migração a partir do banco do CPlus5.
# Só LÊ o banco (comandos COPY ... TO STDOUT). Nada é alterado no CPlus5.
# Uso: clique duas vezes em Gerar_Planilhas_CPlus5.bat (no servidor onde o CPlus5 está instalado).
$ErrorActionPreference = 'Stop'
$pasta = Split-Path -Parent $MyInvocation.MyCommand.Path
$sqlDir = Join-Path $pasta 'sql'

function Achar-Psql {
  $candidatos = @()
  $candidatos += Get-ChildItem 'C:\Program Files\PostgreSQL\*\bin\psql.exe' -ErrorAction SilentlyContinue
  $candidatos += Get-ChildItem 'C:\Program Files (x86)\PostgreSQL\*\bin\psql.exe' -ErrorAction SilentlyContinue
  $naPasta = Join-Path $pasta 'psql.exe'
  if (Test-Path $naPasta) { return $naPasta }
  $cmd = Get-Command psql.exe -ErrorAction SilentlyContinue
  if ($cmd) { return $cmd.Source }
  if ($candidatos.Count -gt 0) { return ($candidatos | Sort-Object FullName -Descending | Select-Object -First 1).FullName }
  return $null
}

Write-Host ''
Write-Host '=== Nexa Próspero - Planilhas de migração do CPlus5 ===' -ForegroundColor Cyan
$psql = Achar-Psql
if (-not $psql) {
  $psql = Read-Host 'Não encontrei o psql.exe. Informe o caminho completo (ex.: C:\Program Files\PostgreSQL\16\bin\psql.exe)'
}
if (-not (Test-Path $psql)) { throw "psql.exe não encontrado em: $psql" }
Write-Host "psql: $psql"

$servidor = Read-Host 'Servidor do banco [localhost]'; if (-not $servidor) { $servidor = 'localhost' }
$porta = Read-Host 'Porta [5432]'; if (-not $porta) { $porta = '5432' }
$usuario = Read-Host 'Usuário do PostgreSQL [postgres]'; if (-not $usuario) { $usuario = 'postgres' }
$senhaSegura = Read-Host 'Senha do PostgreSQL' -AsSecureString
$senha = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($senhaSegura))
$env:PGPASSWORD = $senha
$env:PGCLIENTENCODING = 'UTF8'

Write-Host ''
Write-Host 'Bancos encontrados neste servidor:'
& $psql -X -q -At -h $servidor -p $porta -U $usuario -d postgres -c "SELECT datname FROM pg_database WHERE NOT datistemplate ORDER BY 1"
$banco = Read-Host 'Nome do banco do CPlus5 (ex.: CPlus5_LOJA)'
if (-not $banco) { throw 'Informe o nome do banco.' }

$data = Get-Date -Format 'yyyyMMdd_HHmm'
$seguro = ($banco -replace '[^A-Za-z0-9_-]', '_')
$saida = Join-Path ([Environment]::GetFolderPath('Desktop')) "Migracao_CPlus5_${seguro}_$data"
New-Item -ItemType Directory -Force -Path $saida | Out-Null

$bom = [byte[]](0xEF, 0xBB, 0xBF)
$resumo = @()
foreach ($arq in (Get-ChildItem $sqlDir -Filter '*.sql' | Sort-Object Name)) {
  $nome = [IO.Path]::GetFileNameWithoutExtension($arq.Name)
  $csv = Join-Path $saida "$nome.csv"
  Write-Host "Gerando $nome.csv ..." -NoNewline
  & $psql -X -q -h $servidor -p $porta -U $usuario -d $banco -v ON_ERROR_STOP=1 -f $arq.FullName -o $csv
  if ($LASTEXITCODE -ne 0) { throw "Falha ao gerar $nome (código $LASTEXITCODE)." }
  if ($nome -notlike '*xml*') {
    # BOM UTF-8 para o Excel mostrar os acentos certos (o Nexa aceita com ou sem).
    $bytes = [IO.File]::ReadAllBytes($csv)
    [IO.File]::WriteAllBytes($csv, $bom + $bytes)
  }
  $linhas = (Get-Content $csv | Measure-Object -Line).Lines - 1
  Write-Host " ok ($linhas linhas)" -ForegroundColor Green
  $resumo += "$nome.csv;$linhas"
}
$resumo | Set-Content -Encoding UTF8 (Join-Path $saida 'manifesto.txt')
"banco=$banco`nservidor=$servidor`ngerado_em=$(Get-Date -Format 'dd/MM/yyyy HH:mm:ss')" | Add-Content -Encoding UTF8 (Join-Path $saida 'manifesto.txt')

$zip = "$saida.zip"
if (Test-Path $zip) { Remove-Item $zip -Force }
Compress-Archive -Path (Join-Path $saida '*') -DestinationPath $zip
$env:PGPASSWORD = ''
Write-Host ''
Write-Host "Pronto! Planilhas na pasta: $saida" -ForegroundColor Cyan
Write-Host "Pacote para enviar ao Nexa: $zip" -ForegroundColor Cyan
Write-Host 'No Nexa: Central de Importações > Migração do CPlus5 > Enviar pacote.'
