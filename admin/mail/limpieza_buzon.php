<?php
require_once __DIR__ . '/../../config.php';
require_once ROOT_PATH . 'shared/permisos.php';
require_once ROOT_PATH . 'shared/security.php';
require_once ROOT_PATH . 'shared/integration_settings.php';
require_once ROOT_PATH . 'shared/hostinger_mail.php';
require_once ROOT_PATH . 'shared/hostinger_limpieza.php';

if (!esSuperAdmin()) {
    http_response_code(403);
    exit('Acceso denegado.');
}

header('Cache-Control: private, no-store');
$csrf = asegurarTokenCsrf();
$confirmar = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
$error = '';
$direccion = '';
$plan = [];
$carpetasConError = [];
$total = 0;
$eliminados = 0;
$espacioFinal = null;
$iniciado = false;
$bloqueo = false;
$nonce = '';
$corte = fechaCorteLimpiezaBuzon();
$escapar = static fn(string $valor): string => htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

try {
    if (!preg_match('/^[A-Za-z0-9]+$/D', $id)) {
        throw new RuntimeException('Selecciona un buzón del listado.');
    }
    if ($confirmar) {
        $prueba = $_SESSION['limpieza_buzon'] ?? [];
        $recibido = $_POST['confirmacion'] ?? null;
        if (!validarTokenCsrf() || !is_string($recibido)
            || ($prueba['id'] ?? null) !== $id
            || ($prueba['vence'] ?? 0) < time()
            || !hash_equals($prueba['nonce'], $recibido)) {
            http_response_code(403);
            throw new RuntimeException('La confirmación ya no está vigente. Abre una nueva vista previa.');
        }
        unset($_SESSION['limpieza_buzon']);
        $corte = $prueba['corte'];
    }

    $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_AGENTIC_MAIL_TOKEN'));
    $direccion = buzonesAgenticDelDominio($token, HOSTINGER_DOMINIO_BUZONES)[$id] ?? '';
    if ($direccion === '') {
        throw new RuntimeException('El token de Agentic Mail no tiene acceso al buzón seleccionado.');
    }
    if ($confirmar && !($bloqueo = bloquearLimpiezaBuzon($conexion, $id, true))) {
        throw new RuntimeException('Hay otra operación de limpieza en curso para este buzón. Intenta de nuevo.');
    }

    $rutaBuzon = 'mailboxes/' . $id;
    if (!$confirmar) {
        unset($_SESSION['limpieza_buzon']);
    }
    $plan = $confirmar
        ? planLimpiezaBuzon($token, $rutaBuzon, $corte->format('Y-m-d'))
        : planLimpiezaBuzon($token, $rutaBuzon, $corte->format('Y-m-d'), $carpetasConError);
    foreach ($plan as $carpeta) {
        $total += count($carpeta['uids']);
    }
    $huella = hash('sha256', serialize([$direccion, $plan]));
    if ($confirmar) {
        if (!hash_equals($prueba['huella'], $huella)) {
            throw new RuntimeException('El buzón cambió desde la vista previa. Revisa los totales antes de confirmar de nuevo.');
        }
        $iniciado = true;
        eliminarPlanLimpiezaBuzon($token, $plan, $eliminados, [
            'origen' => 'manual', 'id' => $id, 'direccion' => $direccion, 'corte' => $corte->format('Y-m-d'),
        ]);
        try {
            $cuota = consultarAgenticMail($token, $rutaBuzon . '/quota');
            $espacioFinal = espacioCuotaAgenticMail($cuota['data'] ?? []);
        } catch (RuntimeException $e) {
            registrarLimpieza('error_cuota', ['id' => $id, 'detalle' => $e->getMessage()]);
        }
    } elseif ($total > 0 && $carpetasConError === []) {
        $nonce = bin2hex(random_bytes(32));
        $_SESSION['limpieza_buzon'] = [
            'id' => $id, 'nonce' => $nonce, 'corte' => $corte, 'huella' => $huella, 'vence' => time() + 900,
        ];
    }
} catch (RuntimeException $e) {
    $error = $e instanceof mysqli_sql_exception ? 'Error de base de datos durante la limpieza.' : $e->getMessage();
} finally {
    registrarLimpieza($confirmar ? 'manual' : 'vista_previa', [
        'id' => substr($id, 0, 191), 'direccion' => $direccion, 'corte' => $corte->format('Y-m-d'),
        'previstos' => $total, 'eliminados' => $eliminados, 'cuota_final' => $espacioFinal,
        'errores_carpetas' => $carpetasConError,
        'error' => $error,
    ]);
    if ($bloqueo) {
        bloquearLimpiezaBuzon($conexion, $id, false);
    }
}

include ROOT_PATH . 'admin/menu.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>css/buzones-hostinger.css?v=<?= filemtime(ROOT_PATH . 'css/buzones-hostinger.css') ?>">
<main class="container buzones-page">
    <header class="buzones-hero">
        <div>
            <h1>Limpiar espacio del buzón</h1>
            <?php if ($direccion !== ''): ?><p><?= $escapar($direccion) ?></p><?php endif; ?>
        </div>
        <div class="buzones-config d-flex flex-wrap gap-2">
            <?php if (preg_match('/^[A-Za-z0-9]{1,191}$/D', $id)): ?>
                <a class="btn btn-outline-secondary" href="configurar_limpieza_buzon.php?id=<?= $escapar($id) ?>">Limpieza automática</a>
            <?php endif; ?>
            <a class="btn btn-outline-secondary" href="buzones.php">Volver a buzones</a>
        </div>
    </header>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert">
            <?= $escapar($error) ?>
            <?php if ($iniciado): ?>
                Se confirmó la eliminación de <?= $eliminados ?> mensajes antes del error. Abre una nueva vista previa para revisar qué queda.
            <?php endif; ?>
        </div>
        <?php if ($direccion !== ''): ?><a class="btn btn-outline-secondary" href="?id=<?= $escapar(rawurlencode($id)) ?>">Reintentar vista previa</a><?php endif; ?>
    <?php elseif ($confirmar): ?>
        <div class="alert alert-success" role="status">
            <p class="mb-1">Se eliminaron <?= $eliminados ?> mensajes.</p>
            <?php if ($espacioFinal !== null): ?>
                <p class="mb-0">Espacio usado después de limpiar <strong><?= $escapar(describirEspacioBuzonHostinger($espacioFinal)) ?></strong>.</p>
            <?php else: ?>
                <p class="mb-0">No se pudo consultar la cuota actual. El listado mostrará el espacio cuando Hostinger lo sincronice.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <section class="buzones-panel p-3 p-md-4">
            <h2 class="h5">Vista previa de todas las carpetas</h2>
            <p>Se conservarán los mensajes desde el <?= $escapar($corte->format('d/m/Y')) ?>, incluidos hoy y los dos días anteriores.</p>
            <?php if ($carpetasConError !== []): ?>
                <div class="alert alert-warning" role="alert">
                    El resumen está incompleto. Vuelve a consultar el buzón para poder confirmar la eliminación.
                </div>
            <?php endif; ?>
            <?php if ($plan !== [] || $carpetasConError !== []): ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th scope="col">Carpeta</th><th scope="col" class="text-end">Mensajes a eliminar</th></tr></thead>
                        <tbody>
                        <?php foreach ($plan as $nombre => $carpeta): ?>
                            <tr><td><?= $escapar($nombre) ?></td><td class="text-end"><?= count($carpeta['uids']) ?></td></tr>
                        <?php endforeach; ?>
                        <?php foreach ($carpetasConError as $nombre => $detalle): ?>
                            <tr><td><?= $escapar($nombre) ?></td><td class="text-end text-danger"><?= $escapar($detalle) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><th scope="row"><?= $carpetasConError === [] ? 'Total' : 'Total de carpetas consultadas' ?></th><td class="text-end fw-bold"><?= $total ?></td></tr></tfoot>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($carpetasConError !== []): ?>
                <a class="btn btn-outline-secondary" href="?id=<?= $escapar(rawurlencode($id)) ?>">Reintentar vista previa</a>
            <?php elseif ($total === 0): ?>
                <p class="mb-0">No hay mensajes anteriores a esa fecha.</p>
            <?php else: ?>
                <p class="text-danger">La eliminación es permanente, incluso en Enviados, Papelera y Spam.</p>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= $escapar($csrf) ?>">
                    <input type="hidden" name="confirmacion" value="<?= $escapar($nonce) ?>">
                    <button class="btn btn-danger" type="submit">Confirmar eliminación de <?= $total ?> mensajes</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
