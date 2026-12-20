# Cria (ou recria) a tarefa agendada "Bovino Novo, rodada da noite" (CI menos vezes, DCIM10; produtor, 19/12/2026).
# Rodar no PowerShell, com o usuario do produtor conectado (nao precisa de administrador):
#   powershell -NoProfile -ExecutionPolicy Bypass -File "F:\Cunha-Engenharia-Digital\laragon\www\bovino-novo-wt\noite\.github\noite\instalar-tarefa-noite.ps1"
#   ... -Desligar     desliga a tarefa (Disable-ScheduledTask), sem apagar
#   ... -Ligar        liga de novo
#   ... -Mostrar      so mostra como a tarefa esta
#
# O que a tarefa e:
#   - todo dia as 01:00 do PC (02:00 em Brasilia);
#   - a acao e a do backup do disco F: conhost.exe --headless, o bash do Git pelo caminho inteiro (o "bash" do
#     PATH do PowerShell e o do WSL), rodando o rodar-noite.sh da copia bovino-novo-wt\noite;
#   - SO com o usuario conectado (a tela pode estar bloqueada): o gh e o login do Claude Code sao os dele,
#     e nenhuma senha fica guardada na tarefa;
#   - despertar o computador para rodar (WakeToRun), uma instancia por vez, limite do Windows em 6 h;
#   - SEM "rodar assim que possivel" depois de perder a hora: um PC desligado de madrugada nao vira rodada
#     pesada de manha.
# Este script NAO roda a rodada. A primeira rodada de verdade e do CIM-08 do PLAN.md, com a maquina livre.
param(
    [switch]$Desligar,
    [switch]$Ligar,
    [switch]$Mostrar
)

$ErrorActionPreference = 'Stop'
$nome   = 'Bovino Novo, rodada da noite'
$bash   = 'C:\Program Files\Git\bin\bash.exe'
$script = '/f/Cunha-Engenharia-Digital/laragon/www/bovino-novo-wt/noite/.github/noite/rodar-noite.sh'

function Mostrar-Tarefa {
    $t = Get-ScheduledTask -TaskName $nome -ErrorAction SilentlyContinue
    if (-not $t) { Write-Host "A tarefa '$nome' nao existe."; return }
    $info = Get-ScheduledTaskInfo -TaskName $nome
    Write-Host ''
    Write-Host "Tarefa: $($t.TaskName)   Estado: $($t.State)"
    Write-Host "Proxima execucao: $($info.NextRunTime)   Ultima: $($info.LastRunTime)   Resultado da ultima: $($info.LastTaskResult)"
    Write-Host 'Gatilhos:'
    $t.Triggers | ForEach-Object { Write-Host "  $($_.CimClass.CimClassName)  inicio $($_.StartBoundary)  a cada $($_.DaysInterval) dia(s)  ativo: $($_.Enabled)" }
    Write-Host 'Acao:'
    $t.Actions | ForEach-Object { Write-Host "  $($_.Execute) $($_.Arguments)" }
    Write-Host 'Quem roda:'
    Write-Host "  $($t.Principal.UserId)  tipo de logon: $($t.Principal.LogonType)  nivel: $($t.Principal.RunLevel)"
    Write-Host 'Opcoes:'
    $s = $t.Settings
    Write-Host "  despertar para rodar: $($s.WakeToRun)"
    Write-Host "  instancias: $($s.MultipleInstances)"
    Write-Host "  limite de execucao: $($s.ExecutionTimeLimit)"
    Write-Host "  rodar assim que possivel se perder a hora: $($s.StartWhenAvailable)"
    Write-Host "  iniciar na bateria: $($s.DisallowStartIfOnBatteries -eq $false)   parar na bateria: $($s.StopIfGoingOnBatteries)"
}

if ($Desligar) { Disable-ScheduledTask -TaskName $nome | Out-Null; Write-Host "Tarefa '$nome' desligada."; Mostrar-Tarefa; return }
if ($Ligar)    { Enable-ScheduledTask  -TaskName $nome | Out-Null; Write-Host "Tarefa '$nome' ligada.";    Mostrar-Tarefa; return }
if ($Mostrar)  { Mostrar-Tarefa; return }

if (-not (Test-Path $bash)) { throw "Nao achei o bash do Git em $bash." }

$argumento = '--headless "' + $bash + '" -lc "bash ' + $script + '"'
$acao      = New-ScheduledTaskAction -Execute 'C:\Windows\System32\conhost.exe' -Argument $argumento
$gatilho   = New-ScheduledTaskTrigger -Daily -At '01:00'
$quem      = New-ScheduledTaskPrincipal -UserId "$env:USERDOMAIN\$env:USERNAME" -LogonType Interactive
$opcoes    = New-ScheduledTaskSettingsSet -WakeToRun -ExecutionTimeLimit (New-TimeSpan -Hours 6) -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

Register-ScheduledTask -TaskName $nome -Action $acao -Trigger $gatilho -Principal $quem -Settings $opcoes -Force `
    -Description 'Roda de madrugada a suite de tela dos PRs prontos do site do Bovino Novo (CI menos vezes, DCIM10). Ver .github/noite/LEIA-ME.md da API.' | Out-Null
Write-Host "Tarefa '$nome' criada (ou recriada)."
Mostrar-Tarefa
