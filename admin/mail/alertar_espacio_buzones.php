<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../shared/integration_settings.php';
require_once __DIR__ . '/../../shared/hostinger_mail.php';

function enviarAlertaEspacioTelegram(string $token, string $chat, string $mensaje): bool
{
    $curl = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $chat, 'text' => $mensaje]),
    ]);
    $contenido = curl_exec($curl);
    $estado = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $respuesta = is_string($contenido) ? json_decode($contenido, true) : null;
    return $estado === 200 && ($respuesta['ok'] ?? false) === true;
}

$token = trim(obtenerConfiguracionIntegracion('HOSTINGER_API_TOKEN'));
$bot = trim(obtenerConfiguracionIntegracion('BUZONES_TELEGRAM_BOT_TOKEN'));
$chat = trim(obtenerConfiguracionIntegracion('BUZONES_TELEGRAM_CHAT_ID'));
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

    $alertados = array_fill_keys(
        array_column($conexion->query('SELECT buzon_id FROM hostinger_buzones_alertas')->fetch_all(MYSQLI_ASSOC), 'buzon_id'),
        true
    );
    $registrar = $conexion->prepare('INSERT INTO hostinger_buzones_alertas (buzon_id) VALUES (?)');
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
            if ($espacio['porcentaje'] < HOSTINGER_UMBRAL_ESPACIO) {
                if (isset($alertados[$id])) {
                    $restablecer->execute([$id]);
                    unset($alertados[$id]);
                }
                continue;
            }
            if (isset($alertados[$id])) {
                continue;
            }
            $mensaje = "Alerta de espacio del buzón\n" . $buzon['address']
                . "\n" . describirEspacioBuzonHostinger($espacio)
                . "\nUmbral de aviso " . HOSTINGER_UMBRAL_ESPACIO . ' %';
            if (!enviarAlertaEspacioTelegram($bot, $chat, $mensaje)) {
                fwrite(STDERR, "Telegram no confirmó la alerta para {$buzon['address']}.\n");
                $fallo = true;
                // Se reintentará en la siguiente revisión, también si Telegram limita los envíos.
                break 2;
            }
            $registrar->execute([$id]);
            $alertados[$id] = true;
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
