<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../shared/integration_settings.php';
require_once __DIR__ . '/../../backend/conexion.php';
require_once __DIR__ . '/../../shared/hostinger_mail.php';

$token = trim(obtenerConfiguracionIntegracion('HOSTINGER_API_TOKEN'));
$bot = trim(obtenerConfiguracionIntegracion('BUZONES_TELEGRAM_BOT_TOKEN'));
$chat = trim(obtenerConfiguracionIntegracion('BUZONES_TELEGRAM_CHAT_ID'));
$umbral = porcentajeConfiguracionBuzones(obtenerConfiguracionIntegracion('BUZONES_ALERTA_UMBRAL_PCT')) ?? HOSTINGER_UMBRAL_ESPACIO;
$incremento = porcentajeConfiguracionBuzones(obtenerConfiguracionIntegracion('BUZONES_ALERTA_INCREMENTO_PCT')) ?? HOSTINGER_INCREMENTO_ESPACIO;
if ($token === '' || !preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $bot) || $chat === '') {
    fwrite(STDERR, "Configura Hostinger y el bot de alertas en Conexiones e integraciones.\n");
    exit(2);
}

$bloqueo = false;
$fallo = false;
try {
    $resultado = $conexion->query("SELECT GET_LOCK('ticket_hostinger_buzones_alertas', 0)");
    $bloqueo = (int) ($resultado->fetch_row()[0] ?? 0) === 1;
    if (!$bloqueo) {
        exit(0);
    }

    $silenciados = [];
    try {
        $silenciados = array_flip(array_column(
            $conexion->query('SELECT buzon_id FROM hostinger_perfiles WHERE alertas=0')->fetch_all(MYSQLI_ASSOC),
            'buzon_id'
        ));
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() !== 1146) {
            throw $e;
        }
    }
    $alertados = array_column(
        $conexion->query('SELECT buzon_id, nivel_notificado FROM hostinger_buzones_alertas')->fetch_all(MYSQLI_ASSOC),
        'nivel_notificado',
        'buzon_id'
    );
    $registrar = $conexion->prepare(
        'INSERT INTO hostinger_buzones_alertas (buzon_id, nivel_notificado) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE nivel_notificado = ?'
    );
    $restablecer = $conexion->prepare('DELETE FROM hostinger_buzones_alertas WHERE buzon_id = ?');
    $plan = buscarPlanCorreoHostinger($token, HOSTINGER_DOMINIO_BUZONES);
    $pagina = 1;
    do {
        $respuesta = consultarBuzonesHostinger($token, $plan, '', $pagina);
        $ultimaPagina = (int) ceil($respuesta['meta']['total'] / $respuesta['meta']['perPage']);
        foreach ($respuesta['data'] as $buzon) {
            $espacio = espacioBuzonHostinger($buzon);
            if ($espacio === null) {
                continue;
            }
            $id = $buzon['id'];
            if (isset($silenciados[$id])) {
                continue;
            }
            $nivel = nivelAlertaEspacioBuzon($espacio['porcentaje'], $umbral, $incremento);
            if ($nivel === null) {
                if (isset($alertados[$id])) {
                    $restablecer->execute([$id]);
                    unset($alertados[$id]);
                }
                continue;
            }
            if ($nivel <= ($alertados[$id] ?? 0)) {
                continue;
            }
            $mensaje = "Alerta de espacio del buzón\n" . $buzon['address']
                . "\n" . describirEspacioBuzonHostinger($espacio)
                . "\nNivel de aviso alcanzado " . $nivel . ' %';
            if (!enviarAlertaEspacioTelegram($bot, $chat, $mensaje)) {
                fwrite(STDERR, "Telegram no confirmó la alerta para {$buzon['address']}.\n");
                $fallo = true;
                // Se reintentará en la siguiente revisión, también si Telegram limita los envíos.
                break 2;
            }
            $registrar->execute([$id, $nivel, $nivel]);
            $alertados[$id] = $nivel;
        }
        $pagina++;
    } while ($pagina <= $ultimaPagina);
} catch (mysqli_sql_exception $e) {
    fwrite(STDERR, "No se pudo guardar o consultar el estado de alertas. Verifica la migración y la conexión.\n");
    $fallo = true;
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $fallo = true;
} finally {
    if ($bloqueo) {
        $conexion->query("SELECT RELEASE_LOCK('ticket_hostinger_buzones_alertas')");
    }
}

exit($fallo ? 1 : 0);
