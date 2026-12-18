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
    exit;
}
header('Cache-Control: private, no-store');
require_once ROOT_PATH . 'backend/conexion.php';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && (!validarTokenCsrf() || array_filter($_POST, 'is_array'))) {
    http_response_code(403);
    exit('Solicitud inválida. Recarga la página.');
}
$csrf = asegurarTokenCsrf();
$esc = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$correo = is_string($_GET['correo'] ?? null) ? $_GET['correo'] : '';
$error = '';
$disponible = false;
$id = '';
$aviso = $_SESSION['correo_guardado'] ?? '';
unset($_SESSION['correo_guardado']);
try {
    $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_API_TOKEN'));
    $plan = buscarPlanCorreoHostinger($token, HOSTINGER_DOMINIO_BUZONES);
    $buzon = $correo === '' ? null : buscarBuzonExacto($token, $plan, $correo);
    if ($correo !== '' && !$buzon) {
        throw new RuntimeException('No se encontró el buzón. Si acaba de crearse, actualiza el listado.');
    }
    $id = $buzon['id'] ?? '';
    $perfil = consultaBuzon($conexion, 'SELECT * FROM hostinger_perfiles WHERE buzon_id=?', [$id])->get_result()->fetch_assoc();
    $usuarios = array_column($conexion->query('SELECT id, usuario, nombre_completo FROM usuarios WHERE activo=1 ORDER BY nombre_completo,usuario')->fetch_all(MYSQLI_ASSOC), null, 'id');
    $aliasIds = [];
    if ($buzon || $post) {
        consultarAliasPorBuzonHostinger($token, $plan, $aliasIds);
    }
    $disponible = true;
    if ($post) {
        $guardado = gestionarCorreo($conexion, $token, $plan, $buzon, $aliasIds, $usuarios, $_POST);
        $_SESSION['correo_guardado'] = 'Cambio guardado para ' . $guardado . '.';
        header('Location: ' . ($_POST['accion'] === 'eliminar' ? 'administrar_buzon.php' : 'administrar_buzon.php?correo=' . rawurlencode($guardado)), true, 303);
        exit;
    }
} catch (mysqli_sql_exception $e) {
    $error = 'Revisa la migración de administración y el estado de la cuenta antes de repetir la operación.';
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}
$campos = static function () use ($esc, $csrf, $id) {
    echo '<input type="hidden" name="csrf_token" value="'.$esc($csrf).'"><input type="hidden" name="id" value="'.$esc($id).'">';
};
include ROOT_PATH . 'admin/menu.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>css/buzones-hostinger.css">
<main class="container buzones-page">
    <header class="buzones-hero">
        <div><h1><?= $correo ? 'Administrar buzón' : 'Crear buzón' ?></h1><p><?= $esc($correo ?: HOSTINGER_DOMINIO_BUZONES) ?></p></div>
        <a class="btn btn-outline-secondary" href="buzones.php">Volver a buzones</a>
    </header>
    <?php if ($aviso): ?><p class="alert alert-success"><?= $esc($aviso) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="alert alert-danger" role="alert"><?= $esc($error) ?></p><?php endif; ?>
    <?php if ($disponible): ?>
    <div class="row g-3">
        <div class="col-lg-7">
            <form method="post" class="buzones-panel p-4" autocomplete="off">
                <?php $campos(); ?>
                <h2 class="h5">Datos del buzón</h2>
                <?php if (!$buzon): ?>
                    <label for="local">Dirección de correo</label>
                    <div class="input-group mb-3"><input class="form-control" id="local" name="local" maxlength="50" required placeholder="nombre.apellido"><span class="input-group-text">@<?= HOSTINGER_DOMINIO_BUZONES ?></span></div>
                    <label for="responsable">Responsable</label>
                    <select class="form-select mb-3" name="responsable" id="responsable">
                        <option value="">Sin asignar</option>
                        <?php foreach ($usuarios as $u): ?><option value="<?= (int) $u['id'] ?>"><?= $esc($u['nombre_completo'] ?: $u['usuario']) ?></option><?php endforeach; ?>
                    </select>
                    <label for="alias">Alias opcional, sin dominio</label>
                    <input class="form-control mb-3" name="alias" id="alias" maxlength="50">
                <?php endif; ?>
                <label for="area">Departamento</label>
                <input class="form-control mb-3" name="departamento" id="area" maxlength="100" value="<?= $esc($perfil['departamento'] ?? '') ?>">
                <label class="mb-3"><input type="checkbox" name="alertas" <?= ($perfil['alertas'] ?? 1) ? 'checked' : '' ?>> Alertas de almacenamiento</label>
                <?php if ($buzon): ?>
                    <div><button name="accion" value="perfil" class="btn btn-primary">Guardar perfil</button></div>
                </form>
                <form method="post" class="buzones-panel p-4 mt-3" autocomplete="off">
                    <?php $campos(); ?>
                    <h2 class="h5">Cambiar contraseña</h2>
                <?php else: ?>
                    <p class="text-muted">La limpieza automática inicia desactivada. Puedes programarla después del alta.</p>
                <?php endif; ?>
                <label for="clave">Nueva contraseña</label>
                <div class="input-group">
                    <input type="password" class="form-control" autocomplete="new-password" name="clave" id="clave" required minlength="8" maxlength="50">
                    <button type="button" class="btn btn-outline-secondary" id="mostrar">Mostrar</button>
                    <button type="button" class="btn btn-outline-secondary" id="generar">Generar</button>
                </div>
                <p class="small text-muted mt-2">8 a 50 caracteres sin espacios, con mayúscula, minúscula, número y símbolo. Guárdala antes de enviar. No podrás consultarla después.</p>
                <button class="btn btn-primary" name="accion" value="<?= $buzon ? 'clave' : 'crear' ?>"><?= $buzon ? 'Cambiar contraseña' : 'Crear buzón' ?></button>
            </form>
        </div>
        <?php if ($buzon): ?>
        <div class="col-lg-5">
            <section class="buzones-panel p-4">
                <h2 class="h5">Alias del buzón</h2>
                <?php foreach ($aliasIds[$id] ?? [] as $alias => $aliasId): ?>
                <form method="post" class="d-flex align-items-center gap-2 justify-content-between mb-2">
                    <?php $campos(); ?><input type="hidden" name="alias" value="<?= $esc($alias) ?>">
                    <span class="text-break"><?= $esc($alias) ?></span>
                    <button class="btn btn-outline-danger btn-sm" name="accion" value="quitar_alias">Quitar</button>
                </form>
                <?php endforeach; ?>
                <form method="post">
                    <?php $campos(); ?>
                    <label for="alias">Nuevo alias sin dominio</label>
                    <div class="input-group"><input class="form-control" id="alias" name="alias" required maxlength="50"><button class="btn btn-outline-primary" name="accion" value="agregar_alias">Agregar</button></div>
                </form>
            </section>
            <a class="btn btn-link my-2" href="actividad_buzones.php?tipo=access&amp;account=<?= rawurlencode($correo) ?>">Ver accesos</a>
            <a class="btn btn-link" href="configurar_limpieza_buzon.php?id=<?= rawurlencode($id) ?>">Programar limpieza</a>
            <details class="border border-danger rounded p-3 bg-white">
                <summary class="text-danger">Eliminar buzón</summary>
                <form method="post">
                    <?php $campos(); ?>
                    <label class="mt-2" for="confirmar">Se eliminará la cuenta con sus mensajes. Para confirmar, escribe <?= $esc($correo) ?>.</label>
                    <input class="form-control my-2" id="confirmar" name="confirmar" type="email" autocomplete="off" required>
                    <button class="btn btn-danger" name="accion" value="eliminar">Eliminar definitivamente</button>
                </form>
            </details>
        </div>
        <?php endif; ?>
    </div>
    <script>
    (() => {
        const input = document.getElementById('clave');
        const toggle = document.getElementById('mostrar');
        toggle.onclick = () => {
            input.type = input.type === 'password' ? 'text' : 'password';
            toggle.textContent = input.type === 'text' ? 'Ocultar' : 'Mostrar';
        };
        document.getElementById('generar').onclick = () => {
            const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%&*?';
            let value;
            do {
                value = Array.from(crypto.getRandomValues(new Uint8Array(20)), n => chars[n % chars.length]).join('');
            } while (!/[A-Z]/.test(value) || !/[a-z]/.test(value) || !/[0-9]/.test(value) || !/[^a-z0-9]/i.test(value));
            input.value = value;
            if (input.type === 'password') toggle.click();
            input.select();
        };
    })();
    </script>
    <?php endif; ?>
</main>
