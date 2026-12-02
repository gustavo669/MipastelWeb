param(
    [Parameter(Mandatory = $true)]
    [string]$DestinationDirectory,
    [string]$OutputDirectory = (Join-Path $PSScriptRoot "..\backups"),
    [string]$TaskName = "MiPastelMySQLWeeklyBackup",
    [datetime]$At = [datetime]::Today.AddHours(8)
)

$ErrorActionPreference = "Stop"

if ($DestinationDirectory.Contains('"')) {
    throw 'La ruta de destino no puede contener comillas dobles.'
}

$backupScript = Join-Path $PSScriptRoot "backup-mysql.ps1"
$backupScript = (Resolve-Path $backupScript).Path
$OutputDirectory = [System.IO.Path]::GetFullPath($OutputDirectory)

$action = New-ScheduledTaskAction `
    -Execute "powershell.exe" `
    -Argument ('-NoProfile -ExecutionPolicy Bypass -File "{0}" -OutputDirectory "{1}" -DestinationDirectory "{2}"' -f $backupScript, $OutputDirectory, $DestinationDirectory)
$trigger = New-ScheduledTaskTrigger -Weekly -DaysOfWeek Sunday -At $At
$principal = New-ScheduledTaskPrincipal `
    -UserId ([System.Security.Principal.WindowsIdentity]::GetCurrent().Name) `
    -LogonType Interactive `
    -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew

Register-ScheduledTask `
    -TaskName $TaskName `
    -Action $action `
    -Trigger $trigger `
    -Principal $principal `
    -Settings $settings `
    -Description "Exporta Mi Pastel MySQL y copia el dump al destino externo configurado." `
    -Force | Out-Null

Write-Output "Tarea '$TaskName' registrada para ejecutarse cada domingo a las $($At.ToString('HH:mm'))."
