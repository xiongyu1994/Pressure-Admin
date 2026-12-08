param(
    [string]$TaskName = 'InspectionPdfWorker'
)

$ErrorActionPreference = 'Stop'

$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$vbs = Join-Path $scriptDir 'convert_task.vbs'

if (-not (Test-Path $vbs)) {
    throw "VBS launcher not found: $vbs"
}

$action = New-ScheduledTaskAction -Execute 'C:\Windows\System32\wscript.exe' -Argument ('"' + $vbs + '"')

# 每分钟触发一次作为保活；worker 常驻运行且用 flock 保证单实例，
# 重复触发只会快速退出，不会并发转换。StartWhenAvailable 保证错过触发后补跑。
$repeatTrigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Days 3650)

$userId = "$env:USERDOMAIN\$env:USERNAME"
$principal = New-ScheduledTaskPrincipal -UserId $userId -LogonType Interactive -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet `
    -MultipleInstances Parallel `
    -ExecutionTimeLimit ([TimeSpan]::Zero) `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -Hidden:$false

Register-ScheduledTask -TaskName $TaskName `
    -Action $action `
    -Trigger @($repeatTrigger) `
    -Principal $principal `
    -Settings $settings `
    -Force | Out-Null

Start-ScheduledTask -TaskName $TaskName
Write-Output "Registered and started task: $TaskName"
