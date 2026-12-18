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

const HOSTINGER_INTERVALO_LISTA_MS = 1000;

function revisarListaBlanca(mysqli $conexion, array &$avance): int
{
    $inicio = time();
    $lista = listaBlancaHostinger($conexion);
    $negra = [];
    $estadisticas = null;
    try {
        $negra = array_flip(array_column($conexion->query('SELECT remitente FROM hostinger_lista_negra')->fetch_all(MYSQLI_ASSOC), 'remitente'));
        $estadisticas = $conexion->prepare('INSERT INTO hostinger_movimientos (dia,correo,destino,cantidad)
            VALUES (UTC_DATE(),?,?,?) ON DUPLICATE KEY UPDATE cantidad=cantidad+VALUES(cantidad)');
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() !== 1146) {
            throw $e;
        }
    }
    if (!$lista && !$negra) {
        return 0;
    }
    $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_AGENTIC_MAIL_TOKEN'));
    $buzones = buzonesAgenticDelDominio($token, HOSTINGER_DOMINIO_BUZONES);
    if (!$buzones) {
        throw new RuntimeException('Agentic Mail no tiene buzones accesibles del dominio.');
    }

    $fallos = $movidos = $ocupados = $procesados = 0;
    $ids = ordenarTurnoListaBlanca(array_keys($buzones), $avance['siguiente'] ?? '');
    foreach ($ids as $indice => $id) {
        $avance['siguiente'] = (string) $id;
        if ($procesados && time() - $inicio >= 240) {
            break;
        }
        $direccion = $buzones[$id];
        $id = (string) $id;
        $procesados++;
        if (!bloquearLimpiezaBuzon($conexion, $id, true)) {
            $ocupados++;
            continue;
        }
        try {
            $movidos += recuperarSpamPermitido($token, $id, $lista, $negra,
                static function ($destino, $cantidad) use ($estadisticas, $direccion) {
                    if ($estadisticas) {
                        $estadisticas->execute([$direccion, $destino, $cantidad]);
                    }
                });
        } catch (RuntimeException $e) {
            if ($e->getCode() === 429) {
                echo "Recuperados antes de la pausa: {$movidos}. Pendientes: " . (count($ids) - $indice) . "\n";
                throw $e;
            }
            fwrite(STDERR, "{$direccion}: no se completó la revisión de Spam. {$e->getMessage()}\n");
            $fallos++;
        } finally {
            bloquearLimpiezaBuzon($conexion, $id, false);
        }
    }
    if ($procesados === count($ids)) {
        $avance['siguiente'] = (string) $ids[0];
    }
    $pendientes = count($ids) - $procesados;
    echo "Recuperados: {$movidos}. Buzones ocupados: {$ocupados}. Fallos: {$fallos}. Pendientes: {$pendientes}.\n";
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
        $resultado = ejecutarTurnoListaBlanca(
            __DIR__ . '/../../logs/lista-blanca-estado.json',
            static fn(array &$avance): int => revisarListaBlanca($conexion, $avance)
        );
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
