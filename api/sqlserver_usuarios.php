<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/sqlserver_bridge.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responderPuenteSql(int $codigo, string $mensaje): never
{
    http_response_code($codigo);
    echo json_encode(['mensaje' => $mensaje], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responderPuenteSql(405, 'Método no permitido.');
}
if (empty($_SERVER['HTTPS']) || strtolower((string) $_SERVER['HTTPS']) === 'off') {
    responderPuenteSql(400, 'Se requiere HTTPS.');
}

$fecha = $_SERVER['HTTP_X_SQLSERVER_TIMESTAMP'] ?? '';
$firma = $_SERVER['HTTP_X_SQLSERVER_SIGNATURE'] ?? '';
if (!preg_match('/^\d{10}$/D', $fecha) || abs(time() - (int) $fecha) > 120 || !preg_match('/^[a-f0-9]{64}$/D', $firma)) {
    responderPuenteSql(401, 'Firma inválida o vencida.');
}
$cuerpo = file_get_contents('php://input', false, null, 0, 2097153);
if (!$cuerpo || strlen($cuerpo) > 2097152) {
    responderPuenteSql(413, 'Tamaño de solicitud inválido.');
}

try {
    $secreto = secretoPuenteSqlServer();
    if (strlen($secreto) < 32) {
        responderPuenteSql(503, 'Configura el secreto del puente SQL Server.');
    }
    if (!hash_equals(hash_hmac('sha256', $fecha . "\n" . $cuerpo, $secreto), $firma)) {
        responderPuenteSql(401, 'Firma inválida o vencida.');
    }
    $filas = validarFilasPuenteSqlServer(json_decode($cuerpo, true, 32, JSON_THROW_ON_ERROR));
    $json = json_encode($filas, JSON_THROW_ON_ERROR);
    global $conexion;
    require_once __DIR__ . '/../backend/conexion.php';
    $stmt = $conexion->prepare(
        'INSERT INTO sqlserver_puente_usuarios (id, enviado_en, usuarios_json) VALUES (1, ?, ?)
         ON DUPLICATE KEY UPDATE usuarios_json = IF(VALUES(enviado_en) > enviado_en, VALUES(usuarios_json), usuarios_json),
         enviado_en = GREATEST(enviado_en, VALUES(enviado_en))'
    );
    $segundos = (int) $fecha;
    $stmt->bind_param('is', $segundos, $json);
    $stmt->execute();
    if ($stmt->affected_rows === 0) {
        responderPuenteSql(409, 'Ya existe un envío con esta fecha o posterior.');
    }
    responderPuenteSql(200, 'Lista recibida. Revisa la vista previa en el sistema de tickets.');
} catch (InvalidArgumentException | JsonException $e) {
    responderPuenteSql(422, 'La lista de usuarios tiene un formato inválido.');
} catch (Throwable $e) {
    error_log('Puente SQL Server: ' . get_class($e));
    responderPuenteSql(500, 'No se pudo guardar la lista. Verifica la migración del puente.');
}
