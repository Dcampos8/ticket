# Ejecutar en el servidor web de la red privada con una cuenta SQL de solo lectura.
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$connectionString = $env:SQLSERVER_BRIDGE_CONNECTION_STRING
$secret = ([string]$env:SQLSERVER_BRIDGE_SECRET).Trim()
if ([string]::IsNullOrWhiteSpace($connectionString) -or $secret.Length -lt 32) {
    throw 'Configura SQLSERVER_BRIDGE_CONNECTION_STRING y SQLSERVER_BRIDGE_SECRET para esta cuenta de Windows.'
}

$connection = [System.Data.SqlClient.SqlConnection]::new($connectionString)
$command = $connection.CreateCommand()
$command.CommandText = 'SELECT id_usuario, nombre, status, email FROM dbo.Usuarios'
$rows = [System.Collections.Generic.List[object]]::new()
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

$timestamp = [string][DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
$json = ConvertTo-Json -InputObject $rows.ToArray() -Compress -Depth 3
$utf8 = [System.Text.Encoding]::UTF8
$hmac = [System.Security.Cryptography.HMACSHA256]::new($utf8.GetBytes($secret))
try {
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
