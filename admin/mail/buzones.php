<?php
require_once __DIR__ . '/../../config.php';
require_once ROOT_PATH . 'shared/permisos.php';
require_once ROOT_PATH . 'shared/integration_settings.php';
require_once ROOT_PATH . 'shared/hostinger_mail.php';

if (!esSuperAdmin()) {
    http_response_code(403);
    exit('Acceso denegado.');
}

header('Cache-Control: private, no-store');
$dominio = 'transportesvaladez.com';
$busqueda = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$exportar = ($_GET['exportar'] ?? '') === 'csv';
$pagina = $exportar ? 1 : (filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1);
$token = trim(obtenerConfiguracionIntegracion('HOSTINGER_API_TOKEN'));
$error = '';
$buzones = [];
$total = 0;
$ultimaPagina = 1;

try {
    if ($token === '') {
        throw new RuntimeException('Configura el token de Hostinger en Conexiones e integraciones.');
    }
    $plan = buscarPlanCorreoHostinger($token, $dominio);
    $respuesta = consultarBuzonesHostinger($token, $plan, $busqueda, $pagina);
    $buzones = $respuesta['data'];
    $total = $respuesta['meta']['total'];
    $ultimaPagina = max(1, (int) ceil($total / $respuesta['meta']['perPage']));

    if ($exportar) {
        $csv = fopen('php://temp', 'w+b');
        if ($csv === false) {
            throw new RuntimeException('No se pudo preparar el archivo CSV.');
        }
        try {
            fwrite($csv, "\xEF\xBB\xBF");
            fputcsv($csv, ['Dirección', 'Estado'], ',', '"', '', "\r\n");
            for ($numero = 1; $numero <= $ultimaPagina; $numero++) {
                if ($numero > 1) {
                    $respuesta = consultarBuzonesHostinger($token, $plan, $busqueda, $numero);
                }
                foreach ($respuesta['data'] as $buzon) {
                    fputcsv($csv, [
                        celdaCsvHostinger($buzon['address']),
                        celdaCsvHostinger($buzon['status']),
                    ], ',', '"', '', "\r\n");
                }
            }
            rewind($csv);
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="buzones-transportesvaladez.com.csv"');
            fpassthru($csv);
            exit;
        } finally {
            fclose($csv);
        }
    }
} catch (RuntimeException $e) {
    if ($exportar) {
        http_response_code($token === '' ? 400 : 502);
    }
    $error = $e->getMessage();
}

$escapar = static fn(string $valor): string => htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
$url = static fn(array $opciones): string => $escapar('?' . http_build_query(['q' => $busqueda] + $opciones));
include ROOT_PATH . 'admin/menu.php';
?>
<main class="container-fluid px-4 py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
        <div>
            <h1 class="h3 mb-1">Buzones de Hostinger</h1>
            <p class="text-muted mb-0"><?= $escapar($dominio) ?></p>
        </div>
        <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>admin/integraciones/?tab=servicios#HOSTINGER_API_TOKEN">Configurar conexión</a>
    </div>
    <?php if ($error !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= $escapar($error) ?></div>
    <?php endif; ?>

    <form method="get" class="d-flex flex-wrap align-items-end gap-2 mb-3">
        <div>
            <label for="buzon-busqueda" class="form-label">Dirección de correo</label>
            <input id="buzon-busqueda" name="q" type="search" class="form-control" value="<?= $escapar($busqueda) ?>">
        </div>
        <button class="btn btn-primary" type="submit">Buscar</button>
        <?php if ($error === '' && $total > 0): ?>
            <a class="btn btn-outline-primary" href="<?= $url(['exportar' => 'csv']) ?>">Exportar CSV</a>
        <?php endif; ?>
    </form>

    <?php if ($error === '' && $buzones === []): ?>
        <p class="text-muted">Esta página no tiene buzones para mostrar.</p>
    <?php elseif ($error === ''): ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead><tr><th scope="col">Dirección</th><th scope="col">Estado</th></tr></thead>
                <tbody>
                <?php foreach ($buzones as $buzon): ?>
                    <tr><td><?= $escapar($buzon['address']) ?></td><td><?= $escapar($buzon['status']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($error === '' && $ultimaPagina > 1): ?>
        <nav class="d-flex align-items-center gap-3" aria-label="Páginas de buzones">
            <?php if ($pagina > 1): ?>
                <a class="btn btn-outline-secondary" href="<?= $url(['pagina' => min($pagina - 1, $ultimaPagina)]) ?>">Anterior</a>
            <?php endif; ?>
            <span>Página <?= $pagina ?> de <?= $ultimaPagina ?></span>
            <?php if ($pagina < $ultimaPagina): ?>
                <a class="btn btn-outline-secondary" href="<?= $url(['pagina' => $pagina + 1]) ?>">Siguiente</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</main>
