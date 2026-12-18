<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../backend/conexion.php';
require_once __DIR__ . '/../../shared/integration_settings.php';
require_once __DIR__ . '/../../shared/hostinger_mail.php';
require_once __DIR__ . '/../../shared/hostinger_admin.php';
require_once __DIR__ . '/../../shared/hostinger_actividad.php';

function avisoCorreo(mysqli $db, string $clave, string $texto): void
{
    if (consultaBuzon($db, 'SELECT clave FROM hostinger_avisos WHERE clave=?', [$clave])->get_result()->num_rows) {
        return;
    }
    $bot = trim(obtenerConfiguracionIntegracion('BUZONES_TELEGRAM_BOT_TOKEN'));
    $chat = trim(obtenerConfiguracionIntegracion('BUZONES_TELEGRAM_CHAT_ID'));
    if (!enviarAlertaEspacioTelegram($bot, $chat, $texto)) {
        throw new RuntimeException('Telegram no confirmó el envío. Revisa el bot y el chat de Buzones.');
    }
    consultaBuzon($db, 'INSERT INTO hostinger_avisos (clave) VALUES (?)', [$clave]);
}

try {
    if ((int) $conexion->query("SELECT GET_LOCK('ticket_monitor_correo',0)")->fetch_row()[0] !== 1) {
        exit(0);
    }
    $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_API_TOKEN'));
    $plan = buscarPlanCorreoHostinger($token, HOSTINGER_DOMINIO_BUZONES);
    $telegram = in_array('--telegram', $argv, true);
    $hoy = gmdate('Y-m-d');
    $semana = gmdate('o-W');
    $captura = 'uso-' . $hoy;
    if (!consultaBuzon($conexion, 'SELECT clave FROM hostinger_avisos WHERE clave=?', [$captura])->get_result()->num_rows) {
        $guardar = $conexion->prepare('INSERT INTO hostinger_uso_diario (buzon_id,dia,correo,uso,cuota) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE uso=VALUES(uso), cuota=VALUES(cuota), correo=VALUES(correo)');
        foreach (cuentasCorreo($token, $plan) as $cuenta) {
            $espacio = espacioBuzonHostinger($cuenta);
            if ($espacio) {
                $guardar->execute([$cuenta['id'], $hoy, $cuenta['address'], $espacio['uso'], $espacio['cuota']]);
            }
        }
        consultaBuzon($conexion, 'INSERT INTO hostinger_avisos (clave) VALUES (?)', [$captura]);
    }
    if (!$telegram) {
        exit("Captura diaria lista. Telegram desactivado.\n");
    }
    $hasta = intdiv(time(), 3600) * 3600;
    $filtros = ['status' => 'Failed', 'from_date' => gmdate(DATE_RFC3339, $hasta - 3600), 'to_date' => gmdate(DATE_RFC3339, $hasta - 1)];
    $error = false;
    try {
        $alertas = detectarIntentosCorreo(recorrerRegistrosCorreo($token, $plan, 'access', $filtros));
        foreach ($alertas as $origen => $n) {
            avisoCorreo($conexion, 'acceso-' . $hasta . '-' . hash('sha256', $origen),
                "Buzones · $n accesos fallidos durante la hora anterior\n$origen\nRevisa el historial de accesos.");
        }
    } catch (RuntimeException $e) {
        fwrite(STDERR, "No se completó el monitoreo de accesos.\n");
        $error = true;
    }
    $resumen = $conexion->query('SELECT COUNT(*) AS cuentas, SUM(uso) AS uso, SUM(cuota) AS cuota,
        SUM(uso*100 >= cuota*90) AS criticos FROM hostinger_uso_diario WHERE dia=UTC_DATE()')->fetch_assoc();
    if ($resumen['cuentas']) {
        $movidos = $conexion->query("SELECT COALESCE(SUM(cantidad),0) FROM hostinger_movimientos WHERE destino='Entrada'
            AND dia >= UTC_DATE()-INTERVAL 7 DAY AND dia < UTC_DATE()")->fetch_row()[0];
        avisoCorreo($conexion, 'semanal-' . $semana, "Buzones · Reporte semanal $semana\n"
            . $resumen['cuentas'] . " cuentas con datos de espacio\n"
            . sprintf("%.2f de %.2f GB en uso\n", $resumen['uso'] / 1048576, $resumen['cuota'] / 1048576)
            . $resumen['criticos'] . " al 90 % o más\n$movidos recuperados de Spam en los 7 días anteriores.");
    }
    exit($error ? 1 : 0);
} catch (mysqli_sql_exception $e) {
    fwrite(STDERR, "Verifica la migración de administración de buzones.\n");
    exit(1);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
