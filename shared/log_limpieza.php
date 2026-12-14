<?php

function registrarLimpieza(string $evento, array $datos = []): void
{
    static $ejecucion;
    $ejecucion ??= bin2hex(random_bytes(8));
    $fecha = gmdate('c');
    $linea = json_encode([
        'fecha' => $fecha,
        'ejecucion' => $ejecucion,
        'usuario_id' => $_SESSION['id'] ?? null,
        'evento' => $evento,
    ] + $datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $archivo = __DIR__ . '/../logs/limpieza-' . substr($fecha, 0, 7) . '.log';
    if ($linea === false || @file_put_contents($archivo, $linea . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        error_log('No se pudo escribir el log de limpieza. ' . $linea);
    }
}
