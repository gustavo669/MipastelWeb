param(
    [string]$ConnectionUrl = $env:MIPASTEL_MYSQL_PUBLIC_URL,
    [string]$OutputDirectory = ".\backups",
    [string]$DestinationDirectory
)

$ErrorActionPreference = "Stop"

if ([string]::IsNullOrWhiteSpace($ConnectionUrl)) {
    throw "Define MIPASTEL_MYSQL_PUBLIC_URL con la URL pública de conexión MySQL de Railway."
}

$mysqldump = Get-Command mysqldump -ErrorAction SilentlyContinue
if (-not $mysqldump) {
    throw "No se encontró mysqldump. Instala el cliente de MySQL/MariaDB y agrégalo al PATH."
}

$uri = [Uri]$ConnectionUrl
$credenciales = $uri.UserInfo -split ":", 2
if ($credenciales.Count -ne 2 -or -not $uri.Host -or -not $uri.AbsolutePath.Trim("/")) {
    throw "La URL debe tener el formato mysql://usuario:contraseña@host:puerto/base_de_datos."
}

$usuario = [Uri]::UnescapeDataString($credenciales[0])
$contrasena = [Uri]::UnescapeDataString($credenciales[1])
$baseDatos = [Uri]::UnescapeDataString($uri.AbsolutePath.Trim("/"))
$puerto = if ($uri.Port -gt 0) { $uri.Port } else { 3306 }

New-Item -ItemType Directory -Force -Path $OutputDirectory | Out-Null
$archivo = Join-Path $OutputDirectory ("mipastel_{0}.sql" -f (Get-Date -Format "yyyyMMdd_HHmmss"))
$temporalPassword = $env:MYSQL_PWD
$env:MYSQL_PWD = $contrasena

try {
    $inicio = New-Object System.Diagnostics.ProcessStartInfo
    $inicio.FileName = $mysqldump.Source
    $inicio.Arguments = "--single-transaction --routines --triggers --default-character-set=utf8mb4 --host=$($uri.Host) --port=$puerto --user=`"$usuario`" `"$baseDatos`""
    $inicio.UseShellExecute = $false
    $inicio.CreateNoWindow = $true
    $inicio.RedirectStandardOutput = $true
    $inicio.RedirectStandardError = $true

    $proceso = New-Object System.Diagnostics.Process
    $proceso.StartInfo = $inicio
    [void]$proceso.Start()
    $errorTask = $proceso.StandardError.ReadToEndAsync()
    $archivoSalida = [System.IO.File]::Create((Resolve-Path $OutputDirectory).Path + "\" + [System.IO.Path]::GetFileName($archivo))
    try {
        $proceso.StandardOutput.BaseStream.CopyTo($archivoSalida)
    } finally {
        $archivoSalida.Dispose()
    }
    $proceso.WaitForExit()
    $errorSalida = $errorTask.Result

    if ($proceso.ExitCode -ne 0) {
        Remove-Item -LiteralPath $archivo -ErrorAction SilentlyContinue
        throw "mysqldump terminó con error: $errorSalida"
    }

    $archivoCompleto = (Resolve-Path $archivo).Path
    Write-Output "Respaldo creado: $archivoCompleto"

    if (-not [string]::IsNullOrWhiteSpace($DestinationDirectory)) {
        New-Item -ItemType Directory -Force -Path $DestinationDirectory | Out-Null
        $destinoCompleto = (Resolve-Path $DestinationDirectory).Path
        if ([string]::Equals($destinoCompleto, (Split-Path -Parent $archivoCompleto), [StringComparison]::OrdinalIgnoreCase)) {
            throw "El destino externo debe ser distinto de la carpeta local del respaldo."
        }

        Copy-Item -LiteralPath $archivoCompleto -Destination $destinoCompleto
        Write-Output "Copia externa creada: $(Join-Path $destinoCompleto ([System.IO.Path]::GetFileName($archivoCompleto)))"
    }
} finally {
    $env:MYSQL_PWD = $temporalPassword
}
