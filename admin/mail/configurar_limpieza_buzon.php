<?php
require_once __DIR__ . '/../../config.php';
require_once ROOT_PATH . 'shared/permisos.php';
require_once ROOT_PATH . 'shared/security.php';
require_once ROOT_PATH . 'shared/integration_settings.php';
require_once ROOT_PATH . 'shared/hostinger_mail.php';
require_once ROOT_PATH . 'shared/hostinger_admin.php';
require_once ROOT_PATH . 'shared/hostinger_limpieza.php';

if (!esSuperAdmin()) {
    http_response_code(403);
    exit('Acceso denegado.');
}

header('Cache-Control: private, no-store');
$id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
if (!preg_match('/^[A-Za-z0-9]{1,191}$/D', $id)) {
    http_response_code(400);
    exit('Selecciona un buzón del listado.');
}

$csrf = asegurarTokenCsrf();
$error = '';
$direccion = '';
$regla = null;
$disponible = false;
$bloqueo = false;
$escapar = static fn(string $valor): string => htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = '?' . http_build_query(['id' => $id]);

try {
    require_once ROOT_PATH . 'backend/conexion.php';
    $regla = configuracionLimpiezaBuzon($conexion, $id);
    $disponible = true;
    $guardar = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $activa = ($_POST['activa'] ?? '') === '1';
    if ($guardar && !validarTokenCsrf()) {
        http_response_code(403);
        throw new RuntimeException('La sesión expiró. Recarga y vuelve a intentar.');
    }

    if (!$guardar || $activa) {
        $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_AGENTIC_MAIL_TOKEN'));
        $direccion = buzonesAgenticDelDominio($token, HOSTINGER_DOMINIO_BUZONES)[$id] ?? '';
        if ($direccion === '') {
            throw new RuntimeException('El token de Agentic Mail no tiene acceso al buzón seleccionado.');
        }
    }

    if ($guardar) {
        $modo = $_POST['modo'] ?? '';
        if (!in_array($modo, ['intervalo', 'ocupacion'], true)) {
            throw new RuntimeException('Elige cómo se activa la limpieza.');
        }
        $limite = $modo === 'intervalo' ? 720 : 100;
        $entrada = $_POST[$modo] ?? '';
        $valor = is_string($entrada)
            ? filter_var($entrada, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $limite]])
            : false;
        if ($valor === false) {
            throw new RuntimeException($modo === 'intervalo' ? 'Indica un intervalo de 1 a 720 horas.' : 'Indica un porcentaje del 1 al 100.');
        }
        if (!($bloqueo = bloquearLimpiezaBuzon($conexion, $id, true))) {
            throw new RuntimeException('Hay una limpieza en curso. Vuelve a guardar cuando termine.');
        }
        $regla = configuracionLimpiezaBuzon($conexion, $id);
        if ($regla === null || (bool) $regla['activa'] !== $activa || $regla['modo'] !== $modo || (int) $regla['valor'] !== $valor) {
            $ahora = time();
            $stmt = $conexion->prepare(
                'INSERT INTO hostinger_limpieza_automatica (buzon_id, activa, modo, valor, configurada_en)
                 VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE activa = ?, modo = ?, valor = ?, configurada_en = ?, ultima_revision = NULL'
            );
            $stmt->execute([$id, (int) $activa, $modo, $valor, $ahora, (int) $activa, $modo, $valor, $ahora]);
            auditarCambioBuzon($conexion, 'limpieza', ($direccion ?: $id) . ($activa ? " · $modo $valor" : ' · desactivada'));
        }
        registrarLimpieza('regla_guardada', compact('id', 'activa', 'modo', 'valor'));
        header('Location: ' . $url . '&guardado=1', true, 303);
    }
} catch (mysqli_sql_exception $e) {
    $error = 'No se pudo leer o guardar la regla. Verifica que la migración de limpieza automática esté aplicada.';
} catch (RuntimeException $e) {
    $error = $e->getMessage();
} finally {
    if (!empty($guardar) && $error !== '') {
        registrarLimpieza('error_regla', ['id' => $id, 'detalle' => $error]);
    }
    if ($bloqueo) {
        bloquearLimpiezaBuzon($conexion, $id, false);
    }
}
if (isset($guardar) && $guardar && $error === '') {
    exit;
}

$modo = $regla['modo'] ?? 'intervalo';
include ROOT_PATH . 'admin/menu.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>css/buzones-hostinger.css?v=<?= filemtime(ROOT_PATH . 'css/buzones-hostinger.css') ?>">
<main class="container buzones-page">
    <header class="buzones-hero">
        <div>
            <h1>Limpieza automática</h1>
            <?php if ($direccion !== ''): ?><p><?= $escapar($direccion) ?></p><?php endif; ?>
        </div>
        <a class="btn btn-outline-secondary buzones-config" href="buzones.php">Volver a buzones</a>
    </header>
    <?php if ($error !== ''): ?>
        <p class="alert alert-danger" role="alert"><?= $escapar($error) ?></p>
    <?php elseif (($_GET['guardado'] ?? '') === '1'): ?>
        <p class="alert alert-success" role="status">Configuración guardada.</p>
    <?php endif; ?>
    <?php if ($disponible && ($direccion !== '' || !empty($regla['activa']))): ?>
        <form method="post" action="<?= $escapar($url) ?>" class="buzones-panel p-3 p-md-4">
            <input type="hidden" name="csrf_token" value="<?= $escapar($csrf) ?>">
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" name="activa" id="limpieza-activa" value="1" <?= !empty($regla['activa']) && $direccion !== '' ? 'checked' : '' ?>>
                <label class="form-check-label" for="limpieza-activa">Activar la limpieza automática de este buzón</label>
            </div>
            <p>Al activarla, se eliminan permanentemente los mensajes anteriores a hoy y los dos días previos en todas las carpetas.</p>
            <fieldset class="row g-3 mb-3">
                <legend class="h6">Cuándo limpiar</legend>
                <div class="col-sm-6">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="modo" id="por-intervalo" value="intervalo" <?= $modo === 'intervalo' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="por-intervalo">Por tiempo transcurrido</label>
                    </div>
                    <label class="form-label" for="intervalo-horas">Intervalo en horas</label>
                    <input class="form-control" type="number" id="intervalo-horas" name="intervalo" min="1" max="720" value="<?= $modo === 'intervalo' ? (int) ($regla['valor'] ?? 24) : 24 ?>">
                </div>
                <div class="col-sm-6">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="modo" id="por-ocupacion" value="ocupacion" <?= $modo === 'ocupacion' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="por-ocupacion">Por ocupación del buzón</label>
                    </div>
                    <label class="form-label" for="umbral-ocupacion">Ocupación para limpiar (%)</label>
                    <input class="form-control" type="number" id="umbral-ocupacion" name="ocupacion" min="1" max="100" value="<?= $modo === 'ocupacion' ? (int) $regla['valor'] : 80 ?>">
                </div>
            </fieldset>
            <button class="btn btn-primary" type="submit">Guardar configuración</button>
        </form>
    <?php endif; ?>
</main>
