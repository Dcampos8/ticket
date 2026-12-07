<?php
require_once __DIR__ . '/integration_settings.php';

function secretoPuenteSqlServer(): string
{
    return trim((string) obtenerConfiguracionIntegracion('SQLSERVER_BRIDGE_SECRET'));
}

function leerPuenteSqlServer(mysqli $db): array
{
    $result = $db->query('SELECT enviado_en, usuarios_json FROM sqlserver_puente_usuarios WHERE id = 1');
    $snapshot = $result->fetch_assoc();
    if (!$snapshot || (int) $snapshot['enviado_en'] < time() - 86400) {
        throw new RuntimeException('Envía una lista de usuarios desde el servidor local. La lista vence a las 24 horas.');
    }
    return [
        'version' => (string) $snapshot['enviado_en'],
        'filas' => json_decode($snapshot['usuarios_json'], true, 32, JSON_THROW_ON_ERROR),
    ];
}

function validarFilasPuenteSqlServer(mixed $datos): array
{
    if (!is_array($datos) || !array_is_list($datos) || count($datos) > 10000) {
        throw new InvalidArgumentException('Lista de usuarios inválida.');
    }
    $filas = [];
    foreach ($datos as $fila) {
        if (!is_array($fila) || count($fila) !== 4
            || !is_string($fila['id_usuario'] ?? null) || !is_string($fila['nombre'] ?? null)
            || !is_string($fila['status'] ?? null) || !is_string($fila['email'] ?? null)) {
            throw new InvalidArgumentException('Campos de usuario inválidos.');
        }
        $usuario = trim($fila['id_usuario']);
        $nombre = trim($fila['nombre']);
        $correo = trim($fila['email']);
        $estado = strtoupper(trim($fila['status']));
        $clave = mb_strtolower($usuario, 'UTF-8');
        if ($usuario === '' || mb_strlen($usuario) > 100 || mb_strlen($nombre) > 255
            || mb_strlen($correo) > 125 || strlen($estado) > 16 || isset($filas[$clave])) {
            throw new InvalidArgumentException('Usuario duplicado o datos fuera de rango.');
        }
        $filas[$clave] = ['id_usuario' => $usuario, 'nombre' => $nombre, 'email' => $correo, 'status' => $estado];
    }
    return array_values($filas);
}
