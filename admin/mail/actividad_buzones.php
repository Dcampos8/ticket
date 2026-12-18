<?php
require_once __DIR__ . '/../../config.php';
require_once ROOT_PATH . 'shared/permisos.php';
require_once ROOT_PATH . 'shared/security.php';
require_once ROOT_PATH . 'shared/integration_settings.php';
require_once ROOT_PATH . 'shared/hostinger_mail.php';
require_once ROOT_PATH . 'shared/hostinger_admin.php';
require_once ROOT_PATH . 'shared/hostinger_actividad.php';
require_once ROOT_PATH . 'shared/hostinger_lista_blanca.php';
require_once ROOT_PATH . 'shared/hostinger_limpieza.php';
if (!esSuperAdmin()) {
    http_response_code(403);
    exit;
}
header('Cache-Control: private, no-store');
require_once ROOT_PATH . 'backend/conexion.php';
$esc = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$leer = static fn($k) => is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
$tipos = REGISTROS_CORREO + ['spam'=>'Revisar Spam', 'auditoria'=>'Historial interno', 'resumen'=>'Estadísticas', 'uso'=>'Almacenamiento',
    'movimientos'=>'Movimientos de Spam', 'inactivos'=>'Sin accesos', 'riesgo'=>'Intentos fallidos', 'negra'=>'Lista negra'];
$tipo = isset($tipos[$leer('tipo')]) ? $leer('tipo') : 'access';
$cuenta = $leer('account');
$fecha = $leer('date');
$estado = $leer('status');
$pagina = min(100000, max(1, (int) $leer('pagina')));
$limite = 50;
$offset = ($pagina - 1) * $limite;
$filas = [];
$error = '';
$mas = false;
$nota = '';
$csrf = asegurarTokenCsrf();
$remotos = isset(REGISTROS_CORREO[$tipo]);
$entregas = in_array($tipo, ['inbound','outbound'], true);
$desdeSpam = in_array($tipo, ['inbound','spam'], true);
$buzonesSpam = [];
$avisoSpam = $_SESSION['aviso_spam'] ?? '';
unset($_SESSION['aviso_spam']);
try {
    if ($desdeSpam) {
        $blanca = listaBlancaHostinger($conexion);
        $negra = array_flip(array_column($conexion->query('SELECT remitente FROM hostinger_lista_negra')->fetch_all(MYSQLI_ASSOC), 'remitente'));
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ((!$desdeSpam && $tipo !== 'negra') || !validarTokenCsrf()) {
            http_response_code(403);
            exit('Solicitud inválida.');
        }
        $valor = normalizarRemitentePermitido(is_string($_POST['remitente'] ?? null) ? $_POST['remitente'] : '');
        $accion = $_POST['accion'] ?? '';
        if ($desdeSpam && ($accion !== 'agregar' || !$valor || estadoRemitenteSpam($valor, $blanca, $negra) !== '')) {
            throw new RuntimeException('Selecciona una dirección válida que no esté incluida en las listas.');
        }
        if (!$valor || !in_array($accion, ['agregar','quitar'], true)) {
            throw new RuntimeException('Escribe un correo o dominio válido.');
        }
        $conexion->begin_transaction();
        try {
            consultaBuzon($conexion, $accion === 'agregar'
                ? 'INSERT INTO hostinger_lista_negra (remitente) VALUES (?) ON DUPLICATE KEY UPDATE remitente=VALUES(remitente)'
                : 'DELETE FROM hostinger_lista_negra WHERE remitente=?', [$valor]);
            consultaBuzon($conexion, "INSERT INTO hostinger_auditoria (usuario_id,accion,objetivo,resultado) VALUES (?,?,?,'Completado')",
                [$_SESSION['id'], $accion . '_lista_negra', $valor]);
            $conexion->commit();
        } catch (Throwable $e) {
            $conexion->rollback();
            throw $e;
        }
        if ($desdeSpam) {
            $_SESSION['aviso_spam'] = $valor . ' se agregó a la lista negra global.';
        }
        header('Location: actividad_buzones.php?' . http_build_query(['tipo'=>$tipo] + $_GET), true, 303);
        exit;
    }
    if ($remotos || in_array($tipo, ['resumen','inactivos','riesgo'], true)) {
        $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_API_TOKEN'));
        $plan = buscarPlanCorreoHostinger($token, HOSTINGER_DOMINIO_BUZONES);
    }
    if ($remotos) {
        $filtros = ['page'=>$pagina, 'per_page'=>$limite];
        if ($tipo === 'mailbox-actions' && !$cuenta) {
            throw new RuntimeException('Selecciona un buzón escribiendo su correo.');
        }
        if ($cuenta !== '') {
            if (!filter_var($cuenta, FILTER_VALIDATE_EMAIL) || !str_ends_with(strtolower($cuenta), '@' . HOSTINGER_DOMINIO_BUZONES)) {
                throw new RuntimeException('Usa una dirección del dominio.');
            }
            $filtros[$tipo === 'mailbox-actions' ? 'email' : 'account'] = $cuenta;
        }
        if ($fecha !== '') {
            $dia = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $fecha) ? DateTimeImmutable::createFromFormat('!Y-m-d', $fecha) : false;
            if (!$dia || $dia->format('Y-m-d') !== $fecha) {
                throw new RuntimeException('Fecha inválida.');
            }
            $filtros['date'] = $fecha;
        }
        if ($tipo !== 'mailbox-actions' && in_array($estado, ['Failed','Successful'], true)) {
            $filtros['status'] = $estado;
        }
        if ($entregas) {
            foreach (['sender','recipient'] as $campo) {
                if ($leer($campo) !== '') {
                    $filtros[$campo] = $leer($campo);
                }
            }
        }
        $r = registrosCorreo($token, $plan, $tipo, $filtros);
        $mas = $pagina * $r['meta']['perPage'] < $r['meta']['total'];
        $columnas = match ($tipo) {
            'access' => ['Hora'=>'login_time','Cuenta'=>'account','IP'=>'remote_ip','Protocolo'=>'protocol','Aplicación'=>'app_name','Resultado'=>'result','Estado'=>'status','Eliminaciones'=>'has_deletions'],
            'action' => ['Fecha'=>'created_at','Acción'=>'action','IP'=>'ip_address','Rol'=>'role','Respuesta'=>'response_status'],
            'mailbox-actions' => ['Fecha'=>'timestamp','Correo'=>'mailbox','Evento'=>'event','Carpeta'=>'folder','Servidor'=>'hostname'],
            default => ['Fecha'=>'timestamp','Cuenta'=>'account','Remitente'=>'from','Destinatario'=>'rcpt','Estado'=>'status','Spam'=>'is_spam'],
        };
        foreach ($r['data'] as $registro) {
            $fila = array_map(fn($campo) => campoCorreo($registro, $campo), $columnas);
            if ($entregas) {
                $fila['Destinatario'] = $fila['Destinatario'] ?: campoCorreo($registro, 'rcpts');
                if (!$fila['Destinatario'] && is_array($registro['rcpts'] ?? null)) {
                    $fila['Destinatario'] = implode(', ', array_filter($registro['rcpts'], 'is_string'));
                }
                $fila['Respuesta del servidor'] = detalleEntrega($registro);
            }
            $filas[] = $fila;
        }
        $nota = $r['meta']['total'] . ' registros según Hostinger. Las fechas se muestran como las entrega el proveedor.';
    } elseif ($tipo === 'spam') {
        $token = trim(obtenerConfiguracionIntegracion('HOSTINGER_AGENTIC_MAIL_TOKEN'));
        $buzonesSpam = buzonesAgenticDelDominio($token, HOSTINGER_DOMINIO_BUZONES);
        natcasesort($buzonesSpam);
        $nota = 'Elige un buzón para revisar su carpeta de Spam. Solo se agregarán a la lista negra global las direcciones que confirmes.';
        if ($cuenta !== '') {
            $idSpam = array_search($cuenta, $buzonesSpam, true);
            if ($idSpam === false) {
                throw new RuntimeException('El token no tiene acceso a este buzón.');
            }
            $carpetas = carpetasSpamHostinger($token, (string) $idSpam);
            if (count($carpetas) !== 1) {
                throw new RuntimeException('No se identificó una carpeta única de Spam en este buzón.');
            }
            $ruta = 'mailboxes/' . $idSpam . '/folders/' . rawurlencode(array_key_first($carpetas)) . '/messages';
            $r = consultarAgenticMail($token, $ruta, ['page'=>$pagina, 'perPage'=>$limite, 'sort'=>'-uid']);
            $mas = $pagina < ($r['pagination']['totalPages'] ?? 1);
            foreach ($r['data'] as $mensaje) {
                $filas[] = ['Fecha'=>$mensaje['date'] ?? '', 'Remitente'=>$mensaje['from']['address'] ?? '',
                    'Asunto'=>$mensaje['subject'] ?? ''];
            }
        }
    } elseif ($tipo === 'resumen') {
        $filas = resumenCuentasCorreo($conexion, cuentasCorreo($token, $plan));
        $sin = count(array_filter($filas, fn($fila) => $fila['Responsable activo'] === 'Sin asignar'));
        $nota = count($filas) . " buzones · $sin sin responsable activo. El cambio semanal requiere una captura de hace siete días.";
        if ($leer('sin') === '1') {
            $filas = array_filter($filas, fn($fila) => $fila['Responsable activo'] === 'Sin asignar');
        }
    } elseif ($tipo === 'inactivos' || $tipo === 'riesgo') {
        $riesgo = $tipo === 'riesgo';
        $nota = $riesgo ? 'Cinco o más accesos fallidos a la misma cuenta desde una IP durante la última hora. Revisa antes de tomar medidas.'
            : 'Se muestran cuentas sin accesos exitosos registrados en los últimos 7 días. La cobertura depende de Hostinger.';
        if ($leer('analizar') === '1') {
            $filtros = ['from_date'=>gmdate(DATE_RFC3339, time()-($riesgo ? 3600 : 604800)),
                'to_date'=>gmdate(DATE_RFC3339), 'status'=>$riesgo ? 'Failed' : 'Successful'];
            $registros = recorrerRegistrosCorreo($token, $plan, 'access', $filtros);
            if ($riesgo) {
                foreach (detectarIntentosCorreo($registros) as $origen => $n) {
                    $filas[] = ['Cuenta e IP'=>$origen, 'Intentos fallidos'=>$n];
                }
            } else {
                $vistos = [];
                foreach ($registros as $fila) {
                    $vistos[strtolower($fila['account'])] = true;
                }
                foreach (cuentasCorreo($token, $plan) as $b) {
                    if (!isset($vistos[strtolower($b['address'])])) {
                        $filas[] = ['Correo'=>$b['address'],'Estado'=>$b['status'],'Alta'=>campoCorreo($b,'created_at')];
                    }
                }
            }
        }
    } elseif ($tipo === 'negra') {
        $filas = $conexion->query('SELECT remitente FROM hostinger_lista_negra ORDER BY remitente')->fetch_all(MYSQLI_ASSOC);
    } else {
        $sql = match ($tipo) {
            'auditoria' => "SELECT a.fecha Fecha, COALESCE(u.usuario,a.usuario_id) Usuario,a.accion Acción,a.objetivo Objetivo,a.resultado Resultado
                FROM hostinger_auditoria a LEFT JOIN usuarios u ON u.id=a.usuario_id ORDER BY a.id DESC",
            'movimientos' => "SELECT dia Fecha, correo Correo, destino Destino, cantidad Mensajes FROM hostinger_movimientos
                WHERE (?='' OR correo=?) ORDER BY dia DESC,correo,destino",
            'uso' => "SELECT dia Fecha, correo Correo, ROUND(uso/1024,1) AS 'Uso MB', ROUND(cuota/1024,1) AS 'Cuota MB',
                ROUND(100*uso/NULLIF(cuota,0),1) AS 'Uso %' FROM hostinger_uso_diario WHERE (?='' OR correo=?) ORDER BY dia DESC,correo",
        };
        $filas = consultaBuzon($conexion, $sql . " LIMIT 51 OFFSET $offset", $tipo === 'auditoria' ? [] : [$cuenta,$cuenta])->get_result()->fetch_all(MYSQLI_ASSOC);
        $mas = count($filas) > $limite;
        if ($mas) {
            array_pop($filas);
        }
        if ($tipo === 'movimientos') {
            $suma = consultaBuzon($conexion, "SELECT COALESCE(SUM(cantidad),0) FROM hostinger_movimientos
                WHERE destino='Entrada' AND dia>=UTC_DATE()-INTERVAL 6 DAY AND (?='' OR correo=?)", [$cuenta,$cuenta])->get_result()->fetch_row()[0];
            $nota = "$suma mensajes recuperados en los últimos siete días, incluido hoy (UTC).";
        }
    }
} catch (mysqli_sql_exception $e) {
    $error = 'Revisa la conexión y la migración de administración de buzones.';
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}
$url = static fn($cambios) => $esc('?' . http_build_query($cambios + $_GET));
include ROOT_PATH . 'admin/menu.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>css/buzones-hostinger.css?v=<?= filemtime(ROOT_PATH . 'css/buzones-hostinger.css') ?>">
<main class="container buzones-page">
    <header class="buzones-hero">
        <div><h1><?= $esc($tipos[$tipo]) ?></h1><p><?= HOSTINGER_DOMINIO_BUZONES ?></p></div>
        <a class="btn btn-outline-secondary" href="buzones.php">Volver a buzones</a>
    </header>
    <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Actividad de correo">
        <?php foreach ($tipos as $k => $texto): ?>
            <a class="btn btn-sm <?= $tipo === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?tipo=<?= $k ?>"><?= $esc($texto) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($remotos || in_array($tipo, ['uso','movimientos'], true)): ?>
    <form class="row g-2 mb-3 align-items-end">
        <input type="hidden" name="tipo" value="<?= $tipo ?>">
        <label class="col-md-3">Buzón<input class="form-control" type="email" name="account" value="<?= $esc($cuenta) ?>" <?= $tipo === 'mailbox-actions' ? 'required' : '' ?>></label>
        <?php if ($remotos): ?>
        <label class="col-md-2">Fecha<input class="form-control" type="date" name="date" value="<?= $esc($fecha) ?>"></label>
        <?php if ($tipo !== 'mailbox-actions'): ?>
        <label class="col-md-2">Estado<select name="status" class="form-select"><option value="">Todos</option><option value="Failed" <?= $estado==='Failed'?'selected':'' ?>>Fallidos</option><option value="Successful" <?= $estado==='Successful'?'selected':'' ?>>Exitosos</option></select></label>
        <?php endif; endif; ?>
        <?php if ($entregas): ?>
        <label class="col-md-2">Remitente<input class="form-control" name="sender" value="<?= $esc($leer('sender')) ?>"></label>
        <label class="col-md-2">Destinatario<input class="form-control" name="recipient" value="<?= $esc($leer('recipient')) ?>"></label>
        <?php endif; ?>
        <div class="col-auto"><button class="btn btn-primary">Buscar</button></div>
    </form>
    <?php endif; ?>
    <?php if ($avisoSpam): ?><p class="alert alert-success" role="status"><?= $esc($avisoSpam) ?></p><?php endif; ?>
    <?php if ($tipo === 'spam' && $buzonesSpam): ?>
        <form class="d-flex flex-wrap gap-2 mb-3 align-items-end">
            <input type="hidden" name="tipo" value="spam">
            <label class="mw-100">Buzón
                <select class="form-select" name="account" required>
                    <option value="">Selecciona un buzón</option>
                    <?php foreach ($buzonesSpam as $direccion): ?>
                        <option <?= $direccion === $cuenta ? 'selected' : '' ?>><?= $esc($direccion) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn btn-primary">Revisar Spam</button>
        </form>
    <?php endif; ?>
    <?php if ($nota): ?><p><?= $esc($nota) ?></p><?php endif; ?>
    <?php if ($tipo === 'resumen'): ?>
        <a class="btn btn-outline-primary mb-3" href="?tipo=resumen&amp;sin=<?= $leer('sin')==='1'?'0':'1' ?>"><?= $leer('sin')==='1'?'Ver todos':'Ver sin responsable' ?></a>
    <?php endif; ?>
    <?php if (in_array($tipo,['riesgo','inactivos'],true)): ?>
        <a class="btn btn-primary mb-3" href="?tipo=<?= $tipo ?>&amp;analizar=1">Analizar registros</a>
    <?php endif; ?>
    <?php if ($error): ?><p class="alert alert-warning" role="alert"><?= $esc($error) ?></p>
    <?php elseif ($tipo === 'negra'): ?>
        <section class="buzones-panel p-4">
            <h2 class="h5">Remitentes bloqueados en todos los buzones</h2>
            <p>El cron mueve de Entrada a Spam las coincidencias exactas de hoy y ayer (UTC). La lista blanca tiene prioridad. Quitar una regla no devuelve mensajes ya movidos.</p>
            <form method="post" class="input-group mb-3">
                <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
                <input class="form-control" name="remitente" aria-label="Correo o dominio" required maxlength="254" placeholder="empresa.com o ventas@empresa.com">
                <button class="btn btn-primary" name="accion" value="agregar">Agregar</button>
            </form>
            <?php foreach ($filas as $fila): ?>
            <form method="post" class="d-flex justify-content-between border-top py-2">
                <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
                <input type="hidden" name="remitente" value="<?= $esc($fila['remitente']) ?>">
                <span class="text-break"><?= $esc($fila['remitente']) ?></span>
                <button class="btn btn-outline-danger btn-sm" name="accion" value="quitar">Quitar</button>
            </form>
            <?php endforeach; ?>
        </section>
    <?php elseif ($filas): ?>
        <div class="table-responsive border rounded bg-white">
            <table class="table table-hover align-middle mb-0<?= $entregas || $tipo === 'spam' ? ' buzones-entregas' : '' ?>">
                <?php if ($entregas): ?>
                <colgroup>
                    <col style="width:13rem">
                    <col span="3">
                    <col style="width:8rem">
                    <col style="width:5rem">
                    <col style="width:10rem">
                </colgroup>
                <?php endif; ?>
                <thead class="table-light"><tr><?php foreach (array_keys(reset($filas)) as $col): ?><th scope="col"><?= $esc($col) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($filas as $fila): ?><tr>
                    <?php foreach ($fila as $col => $valor): ?>
                        <td data-columna="<?= $esc($col) ?>" style="max-width:32rem;overflow-wrap:anywhere">
                            <?php if ($col === 'Remitente' && ($tipo === 'spam' || ($tipo === 'inbound' && $fila['Spam'] === 'Sí'))): ?>
                                <span><?= $esc($valor ?: '—') ?></span>
                                <?php $situacion = estadoRemitenteSpam($valor, $blanca, $negra); ?>
                                <?php if ($situacion): ?>
                                    <small class="d-block text-muted"><?= $esc($situacion) ?></small>
                                <?php else: ?>
                                    <form method="post" class="mt-1" onsubmit="return confirm('¿Agregar ' + this.elements.remitente.value + ' a la lista negra de todos los buzones?')">
                                        <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
                                        <input type="hidden" name="remitente" value="<?= $esc($valor) ?>">
                                        <button class="btn btn-sm btn-outline-danger" name="accion" value="agregar">Agregar a lista negra</button>
                                    </form>
                                <?php endif; ?>
                            <?php elseif ($col === 'Respuesta del servidor' && trim($valor) !== ''): ?>
                                <button type="button" class="btn btn-sm btn-outline-primary text-nowrap"
                                    data-bs-toggle="modal" data-bs-target="#respuestaServidor"
                                    data-estado="<?= $esc($fila['Estado']) ?>" data-fecha="<?= $esc($fila['Fecha']) ?>"
                                    data-remitente="<?= $esc($fila['Remitente']) ?>" data-destinatario="<?= $esc($fila['Destinatario']) ?>"
                                    data-respuesta="<?= $esc($valor) ?>">Ver respuesta</button>
                            <?php elseif ($col === 'Correo'): ?>
                                <a href="buzones.php?q=<?= rawurlencode($valor) ?>"><?= $esc($valor) ?></a>
                            <?php else: ?>
                                <span style="white-space:pre-line"><?= trim((string) $valor) === '' ? '—' : $esc($valor) ?></span>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                </tr><?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($entregas): ?>
        <div class="modal fade" id="respuestaServidor" tabindex="-1" aria-labelledby="tituloRespuestaServidor" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <span class="respuesta-icono" aria-hidden="true"><i class="fas fa-server"></i></span>
                        <div>
                            <h2 class="modal-title fs-5 fw-bold" id="tituloRespuestaServidor">Respuesta del servidor</h2>
                            <div class="d-flex align-items-center flex-wrap gap-2 mt-1">
                                <span class="respuesta-estado" data-campo="estado"></span>
                                <small class="text-muted" data-campo="fecha"></small>
                            </div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                    </div>
                    <div class="modal-body">
                        <dl class="respuesta-ruta">
                            <div><dt>Remitente</dt><dd data-campo="remitente"></dd></div>
                            <div><dt>Destinatario</dt><dd data-campo="destinatario"></dd></div>
                        </dl>
                        <div class="respuesta-detalle">
                            <div class="d-flex align-items-center justify-content-between gap-2">
                                <strong>Detalle SMTP</strong>
                                <button type="button" class="btn btn-sm btn-light" id="copiarRespuesta">
                                    <i class="far fa-copy me-1" aria-hidden="true"></i><span aria-live="polite">Copiar</span>
                                </button>
                            </div>
                            <pre data-campo="respuesta"></pre>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                    </div>
                </div>
            </div>
        </div>
        <script>
        (() => {
            const modal = document.getElementById('respuestaServidor');
            const copiar = modal.querySelector('#copiarRespuesta');
            const etiqueta = copiar.querySelector('span');
            modal.addEventListener('show.bs.modal', event => {
                const datos = event.relatedTarget.dataset;
                modal.querySelectorAll('[data-campo]').forEach(el => {
                    el.textContent = datos[el.dataset.campo] || '—';
                });
                const estado = datos.estado.toLowerCase();
                modal.dataset.tono = ['delivered','sent','successful'].includes(estado) ? 'exito'
                    : ['failed','rejected','bounced','blocked'].includes(estado) ? 'error' : 'neutral';
                etiqueta.textContent = 'Copiar';
            });
            copiar.addEventListener('click', async () => {
                const detalle = modal.querySelector('pre');
                try {
                    await navigator.clipboard.writeText(detalle.textContent);
                    etiqueta.textContent = 'Copiado';
                } catch {
                    const rango = document.createRange();
                    rango.selectNodeContents(detalle);
                    const seleccion = window.getSelection();
                    seleccion.removeAllRanges();
                    seleccion.addRange(rango);
                    etiqueta.textContent = 'Copia el texto seleccionado';
                }
            });
        })();
        </script>
        <?php endif; ?>
    <?php elseif (($tipo !== 'spam' || $cuenta !== '') && (!in_array($tipo,['riesgo','inactivos'],true) || $leer('analizar') === '1')): ?>
        <p class="alert alert-light">No hay registros para esta consulta.</p>
    <?php endif; ?>
    <?php if (!$error && ($pagina > 1 || $mas)): ?>
    <nav class="d-flex gap-3 mt-3">
        <?php if ($pagina>1): ?><a href="<?= $url(['pagina'=>$pagina-1]) ?>">Anterior</a><?php endif; ?>
        Página <?= $pagina ?>
        <?php if ($mas): ?><a href="<?= $url(['pagina'=>$pagina+1]) ?>">Siguiente</a><?php endif; ?>
    </nav>
    <?php endif; ?>
</main>
