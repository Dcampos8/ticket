<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../backend/conexion.php';
require_once __DIR__ . '/../../shared/integration_settings.php';
require_once __DIR__ . '/../../shared/hostinger_mail.php';
require_once __DIR__ . '/../../shared/hostinger_limpieza.php';
require_once __DIR__ . '/../../shared/hostinger_lista_blanca.php';

function revisarListaBlanca(mysqli $conexion): int
{
    $lista = listaBlancaHostinger($conexion);
    if (!$lista) {
        return 0;
    }
    $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_AGENTIC_MAIL_TOKEN'));
    $buzones = buzonesAgenticDelDominio($token, HOSTINGER_DOMINIO_BUZONES);
    if (!$buzones) {
        throw new RuntimeException('Agentic Mail no tiene buzones accesibles del dominio.');
    }

    $fallos = $movidos = $ocupados = 0;
    foreach ($buzones as $id => $direccion) {
        $id = (string) $id;
        if (!bloquearLimpiezaBuzon($conexion, $id, true)) {
            $ocupados++;
            continue;
        }
        try {
            $movidos += recuperarSpamPermitido($token, $id, $lista);
        } catch (RuntimeException $e) {
            fwrite(STDERR, "{$direccion}: no se completó la revisión de Spam. {$e->getMessage()}\n");
            $fallos++;
        } finally {
            bloquearLimpiezaBuzon($conexion, $id, false);
        }
    }
    echo "Recuperados: {$movidos}. Buzones ocupados: {$ocupados}. Fallos: {$fallos}.\n";
    return $fallos ? 1 : 0;
}

try {
    // El bloqueo global es independiente del bloqueo compartido con limpieza por buzón.
    $estado = $conexion->query("SELECT GET_LOCK('ticket_hostinger_lista_blanca', 0)")->fetch_row()[0];
    if ($estado === null) {
        throw new RuntimeException('No se pudo bloquear la revisión de Spam.');
    }
    if ((int) $estado === 0) {
        exit("La revisión anterior sigue en curso.\n");
    }
    try {
        $resultado = revisarListaBlanca($conexion);
    } finally {
        $conexion->query("SELECT RELEASE_LOCK('ticket_hostinger_lista_blanca')");
    }
    exit($resultado);
} catch (mysqli_sql_exception $e) {
    fwrite(STDERR, "Verifica la conexión y la migración de lista blanca 20261218.\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
