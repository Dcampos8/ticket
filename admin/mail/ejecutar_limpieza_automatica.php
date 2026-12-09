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

$fallo = false;
try {
    $reglas = $conexion->query('SELECT buzon_id FROM hostinger_limpieza_automatica WHERE activa = 1')->fetch_all(MYSQLI_ASSOC);
    if ($reglas === []) {
        exit(0);
    }

    $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_AGENTIC_MAIL_TOKEN'));
    $buzones = buzonesAgenticDelDominio($token, HOSTINGER_DOMINIO_BUZONES);
    $actualizar = $conexion->prepare('UPDATE hostinger_limpieza_automatica SET ultima_revision = ? WHERE buzon_id = ?');
    foreach ($reglas as ['buzon_id' => $id]) {
        $direccion = $buzones[$id] ?? null;
        if ($direccion === null) {
            fwrite(STDERR, "La regla del buzón {$id} no tiene acceso mediante Agentic Mail.\n");
            $fallo = true;
            continue;
        }
        if (!bloquearLimpiezaBuzon($conexion, $id, true)) {
            continue;
        }
        $eliminados = 0;
        try {
            $regla = configuracionLimpiezaBuzon($conexion, $id);
            if (empty($regla['activa'])) {
                continue;
            }

            $ruta = 'mailboxes/' . $id;
            $ocupacion = null;
            if ($regla['modo'] === 'ocupacion') {
                $cuota = consultarAgenticMail($token, $ruta . '/quota');
                $espacio = espacioCuotaAgenticMail($cuota['data'] ?? []);
                if ($espacio === null) {
                    throw new RuntimeException('No hay una cuota de almacenamiento disponible.');
                }
                $ocupacion = $espacio['porcentaje'];
                if ($ocupacion < (int) $regla['valor'] && $regla['ultima_revision'] !== null) {
                    $actualizar->execute([null, $id]);
                }
            }
            if (!limpiezaAutomaticaPendiente($regla, time(), $ocupacion)) {
                continue;
            }

            $plan = planLimpiezaBuzon($token, $ruta, fechaCorteLimpiezaBuzon()->format('Y-m-d'));
            eliminarPlanLimpiezaBuzon($token, $plan, $eliminados);
            $actualizar->execute([time(), $id]);
            fwrite(STDOUT, "{$direccion}: {$eliminados} mensajes eliminados.\n");
        } catch (RuntimeException $e) {
            $detalle = $e instanceof mysqli_sql_exception ? 'No se pudo actualizar el estado de la regla.' : $e->getMessage();
            fwrite(STDERR, "{$direccion}: {$detalle} Eliminaciones confirmadas: {$eliminados}.\n");
            $fallo = true;
        } finally {
            bloquearLimpiezaBuzon($conexion, $id, false);
        }
    }
} catch (mysqli_sql_exception $e) {
    fwrite(STDERR, "No se pudo consultar la configuración de limpieza. Verifica la migración y la conexión.\n");
    $fallo = true;
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $fallo = true;
}

exit($fallo ? 1 : 0);
