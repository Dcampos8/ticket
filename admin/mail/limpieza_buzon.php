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
$total = 0;
$eliminados = 0;
$iniciado = false;
$nonce = '';
$corte = new DateTimeImmutable('today -2 days', new DateTimeZone('America/Mexico_City'));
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
    if ($token === '') {
        throw new RuntimeException('Configura el token de Agentic Mail para limpieza manual en Conexiones e integraciones.');
    }
    $cuenta = consultarAgenticMail($token, 'me');
    foreach ($cuenta['data']['mailboxes'] ?? [] as $buzon) {
        if (($buzon['resourceId'] ?? null) === $id && is_string($buzon['address'] ?? null)) {
            $direccion = $buzon['address'] ?? '';
            break;
        }
    }
    if (!str_ends_with(strtolower($direccion), '@' . HOSTINGER_DOMINIO_BUZONES)) {
        throw new RuntimeException('El token de Agentic Mail no tiene acceso al buzón seleccionado.');
    }

    $plan = planLimpiezaBuzon($token, 'mailboxes/' . $id, $corte->format('Y-m-d'));
    foreach ($plan as $carpeta) {
        $total += count($carpeta['uids']);
    }
    $huella = hash('sha256', serialize([$direccion, $plan]));
    if ($confirmar) {
        if (!hash_equals($prueba['huella'], $huella)) {
            throw new RuntimeException('El buzón cambió desde la vista previa. Revisa los totales antes de confirmar de nuevo.');
        }
        foreach ($plan as $carpeta) {
            foreach (array_chunk(array_keys($carpeta['uids']), 100) as $lote) {
                $iniciado = true;
                consultarAgenticMail($token, $carpeta['mensajes'] . '/delete', [], ['uids' => $lote]);
                $eliminados += count($lote);
            }
        }
    } elseif ($total > 0) {
        $nonce = bin2hex(random_bytes(32));
        $_SESSION['limpieza_buzon'] = [
            'id' => $id, 'nonce' => $nonce, 'corte' => $corte, 'huella' => $huella, 'vence' => time() + 900,
        ];
    }
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}

include ROOT_PATH . 'admin/menu.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>css/buzones-hostinger.css?v=<?= filemtime(ROOT_PATH . 'css/buzones-hostinger.css') ?>">
<main class="buzones-page">
    <header class="buzones-hero">
        <div>
            <h1>Limpiar espacio del buzón</h1>
            <?php if ($direccion !== ''): ?><p><?= $escapar($direccion) ?></p><?php endif; ?>
        </div>
        <a class="btn btn-outline-secondary buzones-config" href="buzones.php">Volver a buzones</a>
    </header>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert">
            <?= $escapar($error) ?>
            <?php if ($iniciado): ?>
                Se confirmó la eliminación de <?= $eliminados ?> mensajes antes del error. Abre una nueva vista previa para revisar qué queda.
            <?php endif; ?>
        </div>
        <?php if ($confirmar): ?><a class="btn btn-outline-secondary" href="?id=<?= $escapar(rawurlencode($id)) ?>">Nueva vista previa</a><?php endif; ?>
    <?php elseif ($confirmar): ?>
        <p class="alert alert-success" role="status">Se eliminaron <?= $eliminados ?> mensajes. Hostinger puede tardar en actualizar el espacio utilizado.</p>
    <?php else: ?>
        <section class="buzones-panel p-3 p-md-4">
            <h2 class="h5">Vista previa de todas las carpetas</h2>
            <p>Se conservarán los mensajes desde el <?= $escapar($corte->format('d/m/Y')) ?>, incluidos hoy y los dos días anteriores.</p>
            <?php if ($total === 0): ?>
                <p class="mb-0">No hay mensajes anteriores a esa fecha.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th scope="col">Carpeta</th><th scope="col" class="text-end">Mensajes a eliminar</th></tr></thead>
                        <tbody>
                        <?php foreach ($plan as $nombre => $carpeta): ?>
                            <tr><td><?= $escapar($nombre) ?></td><td class="text-end"><?= count($carpeta['uids']) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><th scope="row">Total</th><td class="text-end fw-bold"><?= $total ?></td></tr></tfoot>
                    </table>
                </div>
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
