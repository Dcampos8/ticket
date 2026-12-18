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

$fallo = false;
try {
    $reglas = $conexion->query('SELECT buzon_id FROM hostinger_limpieza_automatica WHERE activa = 1')->fetch_all(MYSQLI_ASSOC);
    registrarLimpieza('revision_automatica', ['reglas' => count($reglas)]);
    $lista = [];
    try {
        $lista = listaBlancaHostinger($conexion);
    } catch (RuntimeException $e) {
        fwrite(STDERR, "No se pudo leer la lista blanca. Verifica la migración 20261218.\n");
        $fallo = true;
    }
    if ($reglas === [] && !$lista) {
        exit($fallo ? 1 : 0);
    }

    $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_AGENTIC_MAIL_TOKEN'));
    $buzones = buzonesAgenticDelDominio($token, HOSTINGER_DOMINIO_BUZONES);
    if ($lista) {
        if (!$buzones) {
            throw new RuntimeException('Agentic Mail no tiene buzones accesibles del dominio.');
        }
        foreach ($buzones as $id => $direccion) {
            $id = (string) $id;
            if (!bloquearLimpiezaBuzon($conexion, $id, true)) {
                registrarLimpieza('buzon_bloqueado', ['id' => $id]);
                continue;
            }
            try {
                $movidos = recuperarSpamPermitido($token, $id, $lista);
                fwrite(STDOUT, "{$direccion}: {$movidos} mensajes recuperados de Spam.\n");
            } catch (RuntimeException $e) {
                fwrite(STDERR, "{$direccion}: no se completó la revisión de Spam. {$e->getMessage()}\n");
                $fallo = true;
            } finally {
                bloquearLimpiezaBuzon($conexion, $id, false);
            }
        }
    }
    $actualizar = $conexion->prepare('UPDATE hostinger_limpieza_automatica SET ultima_revision = ? WHERE buzon_id = ?');
    foreach ($reglas as ['buzon_id' => $id]) {
        $direccion = $buzones[$id] ?? null;
        $contexto = ['origen' => 'automatica', 'id' => $id, 'direccion' => $direccion];
        if ($direccion === null) {
            registrarLimpieza('sin_acceso', $contexto);
            fwrite(STDERR, "La regla del buzón {$id} no tiene acceso mediante Agentic Mail.\n");
            $fallo = true;
            continue;
        }
        if (!bloquearLimpiezaBuzon($conexion, $id, true)) {
            registrarLimpieza('buzon_bloqueado', $contexto);
            continue;
        }
        $eliminados = 0;
        try {
            $regla = configuracionLimpiezaBuzon($conexion, $id);
            if (empty($regla['activa'])) {
                registrarLimpieza('regla_inactiva', $contexto);
                continue;
            }
            $contexto += ['modo' => $regla['modo'], 'valor' => $regla['valor']];

            $ruta = 'mailboxes/' . $id;
            $ocupacion = null;
            if ($regla['modo'] === 'ocupacion') {
                $cuota = consultarAgenticMail($token, $ruta . '/quota');
                $espacio = espacioCuotaAgenticMail($cuota['data'] ?? []);
                if ($espacio === null) {
                    throw new RuntimeException('No hay una cuota de almacenamiento disponible.');
                }
                $ocupacion = $espacio['porcentaje'];
                $contexto['ocupacion'] = $ocupacion;
                if ($ocupacion < (int) $regla['valor'] && $regla['ultima_revision'] !== null) {
                    $actualizar->execute([null, $id]);
                }
            }
            if (!limpiezaAutomaticaPendiente($regla, time(), $ocupacion)) {
                registrarLimpieza('sin_limpieza_pendiente', $contexto);
                continue;
            }

            $contexto['corte'] = fechaCorteLimpiezaBuzon()->format('Y-m-d');
            $plan = planLimpiezaBuzon($token, $ruta, $contexto['corte']);
            eliminarPlanLimpiezaBuzon($token, $plan, $eliminados, $contexto);
            $actualizar->execute([time(), $id]);
            registrarLimpieza('completada', $contexto + compact('eliminados'));
            fwrite(STDOUT, "{$direccion}: {$eliminados} mensajes eliminados.\n");
        } catch (RuntimeException $e) {
            $detalle = $e instanceof mysqli_sql_exception ? 'No se pudo actualizar el estado de la regla.' : $e->getMessage();
            registrarLimpieza('error_automatico', $contexto + compact('detalle', 'eliminados'));
            fwrite(STDERR, "{$direccion}: {$detalle} Eliminaciones confirmadas: {$eliminados}.\n");
            $fallo = true;
        } finally {
            bloquearLimpiezaBuzon($conexion, $id, false);
        }
    }
} catch (mysqli_sql_exception $e) {
    registrarLimpieza('error_bd_automatica');
    fwrite(STDERR, "No se pudo consultar la configuración de limpieza. Verifica la migración y la conexión.\n");
    $fallo = true;
} catch (RuntimeException $e) {
    registrarLimpieza('error_revision', ['detalle' => $e->getMessage()]);
    fwrite(STDERR, $e->getMessage() . "\n");
    $fallo = true;
}

exit($fallo ? 1 : 0);
