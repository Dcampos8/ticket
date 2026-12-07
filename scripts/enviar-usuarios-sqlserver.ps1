# Ejecutar en el servidor web de la red privada con una cuenta SQL de solo lectura.
[CmdletBinding(DefaultParameterSetName = 'Entorno')]
param(
    [Parameter(ParameterSetName = 'Interactivo')][switch]$Interactivo,
    [Parameter(ParameterSetName = 'Programar')][switch]$Programar,
    [Parameter(ParameterSetName = 'Programado')][switch]$Programado
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$taskName = 'Tickets - Puente SQL Server'
$taskDirectory = Join-Path $env:LOCALAPPDATA 'TicketsSqlServer'
$taskConfig = Join-Path $taskDirectory 'credenciales.xml'
$connectionString = $env:SQLSERVER_BRIDGE_CONNECTION_STRING
$secret = ([string]$env:SQLSERVER_BRIDGE_SECRET).Trim()
if ($Interactivo -or $Programar) {
    $database = Read-Host 'Nombre de la base de datos'
    $credential = Get-Credential -UserName 'tickets_lectura' -Message 'Contraseña del usuario de SQL Server'
    if (-not $credential -or [string]::IsNullOrWhiteSpace($database)) {
        throw 'Indica la base de datos y las credenciales de SQL Server.'
    }
    $bridgeSecret = Read-Host 'Secreto del puente' -AsSecureString
    $secretCredential = New-Object System.Management.Automation.PSCredential('puente', $bridgeSecret)
} elseif ($Programado) {
    $config = Import-Clixml -LiteralPath $taskConfig
    $database = $config.Database
    $credential = $config.SqlCredential
    $secretCredential = $config.BridgeCredential
}
if ($Interactivo -or $Programar -or $Programado) {
    $secret = $secretCredential.GetNetworkCredential().Password.Trim()
    $builder = New-Object System.Data.SqlClient.SqlConnectionStringBuilder
    $builder.set_DataSource('192.168.10.38,65424')
    $builder.set_InitialCatalog([string]$database)
    $builder.set_UserID([string]$credential.UserName)
    $builder.set_Password([string]$credential.GetNetworkCredential().Password)
    $connectionString = $builder.ConnectionString
}
if ([string]::IsNullOrWhiteSpace($connectionString) -or $secret.Length -lt 32) {
    throw 'Configura SQLSERVER_BRIDGE_CONNECTION_STRING y SQLSERVER_BRIDGE_SECRET para esta cuenta de Windows.'
}

if ($Programar) {
    $windowsUser = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
    $windowsPassword = Read-Host "Contraseña de Windows para $windowsUser" -AsSecureString
    if ($windowsPassword.Length -eq 0) {
        throw 'Indica la contraseña de Windows de la cuenta que ejecutara la tarea.'
    }
    $windowsCredential = New-Object System.Management.Automation.PSCredential($windowsUser, $windowsPassword)
    New-Item -ItemType Directory -Path $taskDirectory -Force | Out-Null
    $taskScript = Join-Path $taskDirectory 'enviar-usuarios-sqlserver.ps1'
    if ($PSCommandPath -ne $taskScript) {
        Copy-Item -LiteralPath $PSCommandPath -Destination $taskScript -Force
    }
    @{
        Database = $database
        SqlCredential = $credential
        BridgeCredential = $secretCredential
    } | Export-Clixml -LiteralPath $taskConfig -Depth 4

    $powerShell = Join-Path $PSHOME 'powershell.exe'
    $arguments = '-NoProfile -NonInteractive -File "{0}" -Programado' -f $taskScript
    $action = New-ScheduledTaskAction -Execute $powerShell -Argument $arguments
    $triggers = @(
        New-ScheduledTaskTrigger -Daily -At ([datetime]::Today.AddHours(7))
        New-ScheduledTaskTrigger -Daily -At ([datetime]::Today.AddHours(19))
    )
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
    Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $triggers -Settings $settings `
        -User $windowsUser -Password $windowsCredential.GetNetworkCredential().Password -Force | Out-Null
    Start-ScheduledTask -TaskName $taskName
    Write-Output 'Tarea registrada para las 07:00 y las 19:00 (hora del servidor). Se inicio un primer envio.'
    return
}

$connection = New-Object System.Data.SqlClient.SqlConnection
$connection.ConnectionString = $connectionString
$command = $connection.CreateCommand()
$command.CommandText = 'SELECT id_usuario, nombre, status, email FROM dbo.Usuarios'
$rows = New-Object 'System.Collections.Generic.List[object]'
try {
    $connection.Open()
    $reader = $command.ExecuteReader()
    try {
        while ($reader.Read()) {
            $rows.Add(@{
                id_usuario = [string]$reader['id_usuario']
                nombre = [string]$reader['nombre']
                status = [string]$reader['status']
                email = [string]$reader['email']
            })
        }
    }
    finally {
        $reader.Dispose()
    }
}
finally {
    $command.Dispose()
    $connection.Dispose()
}

$epoch = [datetime]::Parse('1970-01-01T00:00:00Z').ToUniversalTime()
$timestamp = [string][long][Math]::Floor(([datetime]::UtcNow - $epoch).TotalSeconds)
$json = ConvertTo-Json -InputObject $rows.ToArray() -Compress -Depth 3
$utf8 = [System.Text.Encoding]::UTF8
$hmac = New-Object System.Security.Cryptography.HMACSHA256
try {
    $hmac.Key = $utf8.GetBytes($secret)
    $signature = [BitConverter]::ToString($hmac.ComputeHash($utf8.GetBytes("$timestamp`n$json"))).Replace('-', '').ToLowerInvariant()
}
finally {
    $hmac.Dispose()
}

[System.Net.ServicePointManager]::SecurityProtocol = [System.Net.SecurityProtocolType]::Tls12
$response = Invoke-RestMethod -Method Post `
    -Uri 'https://ticket.transportesvaladez.com/api/sqlserver_usuarios.php' `
    -Headers @{ 'X-Sqlserver-Timestamp' = $timestamp; 'X-Sqlserver-Signature' = $signature } `
    -ContentType 'application/json; charset=utf-8' -Body $utf8.GetBytes($json) -MaximumRedirection 0 -TimeoutSec 30
Write-Output $response.mensaje
