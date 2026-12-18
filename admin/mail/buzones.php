<?php
require_once __DIR__ . '/../../config.php';
require_once ROOT_PATH . 'shared/permisos.php';
require_once ROOT_PATH . 'shared/integration_settings.php';
require_once ROOT_PATH . 'shared/hostinger_mail.php';
require_once ROOT_PATH . 'shared/hostinger_admin.php';
require_once ROOT_PATH . 'shared/hostinger_limpieza.php';
require_once ROOT_PATH . 'shared/hostinger_lista_blanca.php';
require_once ROOT_PATH . 'shared/security.php';

if (!esSuperAdmin()) {
    http_response_code(403);
    exit('Acceso denegado.');
}

header('Cache-Control: private, no-store');
$dominio = HOSTINGER_DOMINIO_BUZONES;
$busqueda = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$ordenEspacio = $_GET['espacio'] ?? '';
$ordenEspacio = in_array($ordenEspacio, ['asc', 'desc'], true) ? $ordenEspacio : '';
$parametrosListado = ['q' => $busqueda] + ($ordenEspacio === '' ? [] : ['espacio' => $ordenEspacio]);
$exportar = ($_GET['exportar'] ?? '') === 'csv';
$pagina = $exportar ? 1 : (filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1);
$token = trim(obtenerConfiguracionIntegracion('HOSTINGER_API_TOKEN'));
$umbral = porcentajeConfiguracionBuzones(obtenerConfiguracionIntegracion('BUZONES_ALERTA_UMBRAL_PCT')) ?? HOSTINGER_UMBRAL_ESPACIO;
$error = '';
$buzones = [];
$total = 0;
$ultimaPagina = 1;
$editar = is_string($_GET['editar'] ?? null) ? $_GET['editar'] : '';
$guardado = ($_GET['guardado'] ?? '') === '1';
$csrf = asegurarTokenCsrf();
$usuarios = [];
$asignaciones = [];
$listaBlanca = [];
$errorLista = '';
$accionLista = isset($_POST['accion_lista']);
if ($accionLista && (!validarTokenCsrf() || $exportar)) {
    http_response_code(403);
    exit('La sesión expiró. Recarga la página.');
}
if (!$exportar) {
    require_once ROOT_PATH . 'backend/conexion.php';
    try {
        $listaBlanca = listaBlancaHostinger($conexion);
        if ($accionLista) {
            $remitente = normalizarRemitentePermitido(is_string($_POST['remitente'] ?? null) ? $_POST['remitente'] : '');
            if ($remitente === null || !in_array($_POST['accion_lista'], ['agregar', 'quitar'], true)) {
                $errorLista = 'Escribe un dominio o correo válido.';
            } else {
                $sql = $_POST['accion_lista'] === 'quitar'
                    ? 'DELETE FROM hostinger_lista_blanca WHERE remitente = ?'
                    : 'INSERT INTO hostinger_lista_blanca (remitente) VALUES (?) ON DUPLICATE KEY UPDATE remitente = remitente';
                $stmt = $conexion->prepare($sql);
                if (!$stmt || !$stmt->execute([$remitente])) {
                    throw new RuntimeException();
                }
                auditarCambioBuzon($conexion, $_POST['accion_lista'] . '_lista_blanca', $remitente);
                header('Location: buzones.php?lista=1#lista-blanca', true, 303);
                exit;
            }
        }
    } catch (RuntimeException $e) {
        $errorLista = 'Lista blanca no disponible. Verifica la migración 20261218 y la conexión.';
    }
}

try {
    $guardar = !$accionLista && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($guardar && ($exportar || !validarTokenCsrf())) {
        http_response_code(403);
        throw new RuntimeException('La sesión expiró. Recarga la página y vuelve a intentar.');
    }
    if ($token === '') {
        throw new RuntimeException('Configura el token de Hostinger en Conexiones e integraciones.');
    }
    $plan = buscarPlanCorreoHostinger($token, $dominio);
    $respuesta = consultarBuzonesHostinger($token, $plan, $busqueda, $ordenEspacio === '' ? $pagina : 1);
    $buzones = $respuesta['data'];
    $total = $respuesta['meta']['total'];
    $ultimaPagina = max(1, (int) ceil($total / $respuesta['meta']['perPage']));

    if ($ordenEspacio !== '') {
        $buzonesOrdenados = $buzones;
        for ($numero = 2; $numero <= $ultimaPagina; $numero++) {
            $lote = consultarBuzonesHostinger($token, $plan, $busqueda, $numero);
            array_push($buzonesOrdenados, ...$lote['data']);
        }
        usort($buzonesOrdenados, static function (array $a, array $b) use ($ordenEspacio): int {
            $ocupacionA = espacioBuzonHostinger($a)['porcentaje'] ?? null;
            $ocupacionB = espacioBuzonHostinger($b)['porcentaje'] ?? null;
            $sinDatos = ($ocupacionA === null) <=> ($ocupacionB === null);
            $comparacion = $ordenEspacio === 'asc' ? $ocupacionA <=> $ocupacionB : $ocupacionB <=> $ocupacionA;
            return $sinDatos ?: ($comparacion ?: strcasecmp($a['address'], $b['address']));
        });
        $pagina = min($pagina, $ultimaPagina);
        $buzones = array_slice($buzonesOrdenados, ($pagina - 1) * $respuesta['meta']['perPage'], $respuesta['meta']['perPage']);
    }

    require_once ROOT_PATH . 'backend/conexion.php';
    try {
        $catalogo = $conexion->query('SELECT id, usuario, nombre_completo FROM usuarios WHERE activo = 1 ORDER BY nombre_completo, usuario');
        $registros = $conexion->query('SELECT buzon_id, usuarios_json FROM hostinger_buzones_responsables');
        if (!$catalogo || !$registros) {
            throw new RuntimeException();
        }
        foreach ($catalogo as $usuario) {
            $usuarios[(int) $usuario['id']] = $usuario;
        }
        foreach ($registros as $registro) {
            $asignaciones[$registro['buzon_id']] = json_decode($registro['usuarios_json'], true) ?? [];
        }
    } catch (RuntimeException $e) {
        throw new RuntimeException('No se pudieron cargar las asignaciones internas. Verifica que la migración de buzones esté aplicada.');
    }

    if ($guardar) {
        $buzonId = $_POST['buzon_id'] ?? '';
        if (!is_string($buzonId) || $buzonId === '' || !in_array($buzonId, array_column($buzones, 'id'), true)) {
            throw new RuntimeException('El buzón ya no está en esta página. Vuelve a buscarlo.');
        }
        $seleccion = $_POST['personas'] ?? [];
        if (!is_array($seleccion)) {
            throw new RuntimeException('La selección de personas es inválida.');
        }
        $ids = [];
        foreach ($seleccion as $id) {
            if (!is_string($id) || !ctype_digit($id) || !isset($usuarios[(int) $id])) {
                throw new RuntimeException('Solo puedes asignar usuarios activos. Recarga la lista y vuelve a intentar.');
            }
            $ids[(int) $id] = (int) $id;
        }
        try {
            $json = json_encode(array_values($ids));
            $stmt = $conexion->prepare(
                'INSERT INTO hostinger_buzones_responsables (buzon_id, usuarios_json) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE usuarios_json = ?'
            );
            if (!$stmt || !$stmt->bind_param('sss', $buzonId, $json, $json) || !$stmt->execute()) {
                throw new RuntimeException();
            }
        } catch (RuntimeException $e) {
            throw new RuntimeException('No se pudo guardar la asignación. Vuelve a intentar.');
        }
        auditarCambioBuzon($conexion, 'responsables', array_column($buzones, 'address', 'id')[$buzonId] . ' · ' . $json);
        header('Location: ?' . http_build_query($parametrosListado + ['pagina' => $pagina, 'guardado' => 1]), true, 303);
        exit;
    }

    $personasDelBuzon = static function (string $id) use ($usuarios, $asignaciones): string {
        $nombres = [];
        foreach ($asignaciones[$id] ?? [] as $usuarioId) {
            if (isset($usuarios[$usuarioId])) {
                $usuario = $usuarios[$usuarioId];
                $nombres[] = trim($usuario['nombre_completo'] ?? '') ?: $usuario['usuario'];
            }
        }
        return $nombres ? implode(' / ', $nombres) : 'Sin asignar';
    };

    if ($exportar) {
        $csv = fopen('php://temp', 'w+b');
        if ($csv === false) {
            throw new RuntimeException('No se pudo preparar el archivo CSV.');
        }
        try {
            fwrite($csv, "\xEF\xBB\xBF");
            fputcsv($csv, ['Dirección', 'Estado', 'Personas asignadas', 'Espacio utilizado'], ',', '"', '', "\r\n");
            $paginasCsv = $ordenEspacio === '' ? $ultimaPagina : 1;
            for ($numero = 1; $numero <= $paginasCsv; $numero++) {
                if ($numero > 1) {
                    $respuesta = consultarBuzonesHostinger($token, $plan, $busqueda, $numero);
                }
                foreach ($buzonesOrdenados ?? $respuesta['data'] as $buzon) {
                    $espacio = espacioBuzonHostinger($buzon);
                    fputcsv($csv, [
                        celdaCsvHostinger($buzon['address']),
                        celdaCsvHostinger($buzon['status']),
                        celdaCsvHostinger($personasDelBuzon($buzon['id'])),
                        $espacio === null ? 'Sin datos' : describirEspacioBuzonHostinger($espacio),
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

$aliasPorBuzon = [];
$errorAlias = '';
if ($error === '' && !$exportar && $buzones !== []) {
    try {
        $aliasPorBuzon = consultarAliasPorBuzonHostinger($token, $plan);
    } catch (RuntimeException $e) {
        $errorAlias = 'No se pudieron cargar los alias. ' . $e->getMessage();
    }
}

$reglasLimpieza = [];
$direccionesLimpieza = array_column($buzones, 'address', 'id');
$errorLimpieza = '';
if (!$exportar) {
    try {
        require_once ROOT_PATH . 'backend/conexion.php';
        $resultado = $conexion->query('SELECT buzon_id, activa, modo, valor, dias_conservacion FROM hostinger_limpieza_automatica');
        if ($resultado === false) {
            throw new RuntimeException();
        }
        $reglasLimpieza = $resultado->fetch_all(MYSQLI_ASSOC);
    } catch (RuntimeException $e) {
        $errorLimpieza = 'No se pudieron cargar las reglas. Verifica la migración de días de conservación.';
    }

    if (array_diff(array_column($reglasLimpieza, 'buzon_id'), array_keys($direccionesLimpieza))) {
        try {
            $tokenAgentic = trim(obtenerConfiguracionIntegracion('HOSTINGER_AGENTIC_MAIL_TOKEN'));
            $direccionesLimpieza += buzonesAgenticDelDominio($tokenAgentic, $dominio);
        } catch (RuntimeException $e) {
            $errorLimpieza = 'No se pudieron consultar algunas direcciones.';
        }
    }

    usort($reglasLimpieza, static fn(array $a, array $b): int => strcasecmp(
        $direccionesLimpieza[$a['buzon_id']] ?? $a['buzon_id'],
        $direccionesLimpieza[$b['buzon_id']] ?? $b['buzon_id']
    ));
}

$escapar = static fn(string $valor): string => htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
$url = static fn(array $opciones): string => $escapar('?' . http_build_query($opciones + $parametrosListado));
include ROOT_PATH . 'admin/menu.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>css/buzones-hostinger.css?v=<?= filemtime(ROOT_PATH . 'css/buzones-hostinger.css') ?>">
<main class="container buzones-page buzones-resumen">
    <header class="buzones-hero">
        <div>
            <h1>Buzones de Hostinger</h1>
            <p><?= $escapar($dominio) ?></p>
        </div>
        <a class="btn btn-outline-secondary buzones-config" href="<?= BASE_URL ?>admin/integraciones/?tab=servicios#HOSTINGER_API_TOKEN"><i class="fas fa-cog me-2" aria-hidden="true"></i>Configurar conexión</a>
    </header>
    <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Administración del correo">
        <a class="btn btn-primary" href="administrar_buzon.php">+ Crear buzón</a>
        <a class="btn btn-outline-primary" href="actividad_buzones.php">Actividad y rastreo</a>
        <a class="btn btn-outline-secondary" href="actividad_buzones.php?tipo=resumen">Estadísticas y responsables</a>
        <a class="btn btn-outline-secondary" href="actividad_buzones.php?tipo=negra">Lista negra</a>
    </nav>
    <details id="lista-blanca" class="border rounded bg-white p-3 mb-3" <?= isset($_GET['lista']) || $errorLista !== '' ? 'open' : '' ?>>
        <summary class="fw-bold">Lista blanca global (<?= count($listaBlanca) ?>)</summary>
        <p class="mt-2 mb-1">En cada revisión automática, los mensajes de Spam que coincidan pasarán a Entrada en todos los buzones conectados. Los dominios no incluyen subdominios.</p>
        <p class="small text-muted">Se compara la dirección del remitente, que puede falsificarse. Agrega solo remitentes de confianza.</p>
        <?php if ($errorLista !== ''): ?>
            <div class="alert alert-warning" role="alert"><?= $escapar($errorLista) ?></div>
        <?php endif; ?>
        <form method="post" action="#lista-blanca" class="d-flex gap-2">
            <input type="hidden" name="csrf_token" value="<?= $escapar($csrf) ?>">
            <input class="form-control" name="remitente" aria-label="Dominio o correo" placeholder="empresa.com o ventas@empresa.com" required maxlength="254">
            <button class="btn btn-primary" name="accion_lista" value="agregar">Agregar</button>
        </form>
        <?php foreach ($listaBlanca as $remitente => $_): ?>
            <form method="post" action="#lista-blanca" class="d-flex align-items-center justify-content-between border-top mt-2 pt-2">
                <input type="hidden" name="csrf_token" value="<?= $escapar($csrf) ?>">
                <input type="hidden" name="remitente" value="<?= $escapar($remitente) ?>">
                <span class="text-break"><?= $escapar($remitente) ?></span>
                <button class="btn btn-sm btn-outline-danger" name="accion_lista" value="quitar">Quitar</button>
            </form>
        <?php endforeach; ?>
    </details>
    <?php if ($error !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= $escapar($error) ?></div>
    <?php elseif ($guardado): ?>
        <div class="alert alert-success" role="status">Asignación guardada.</div>
    <?php endif; ?>
    <?php if ($errorAlias !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= $escapar($errorAlias) ?></div>
    <?php endif; ?>

    <section class="buzones-panel" aria-label="Listado de buzones">
        <div class="buzones-toolbar">
            <form method="get" role="search" aria-label="Buscar buzones">
                <?php if ($ordenEspacio !== ''): ?>
                    <input type="hidden" name="espacio" value="<?= $escapar($ordenEspacio) ?>">
                <?php endif; ?>
                <label for="buzon-busqueda" class="visually-hidden">Dirección de correo</label>
                <div class="buzones-search">
                    <i class="fas fa-search" aria-hidden="true"></i>
                    <input id="buzon-busqueda" name="q" type="search" class="form-control" placeholder="Buscar por correo…" value="<?= $escapar($busqueda) ?>">
                </div>
                <button class="btn btn-danger" type="submit">Buscar</button>
                <?php if ($busqueda !== ''): ?>
                    <a class="btn btn-link" href="<?= $url(['q' => '']) ?>">Limpiar</a>
                <?php endif; ?>
            </form>
            <?php if ($error === '' && $total > 0): ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?= $url(['exportar' => 'csv']) ?>">Exportar CSV</a>
            <?php endif; ?>
        </div>

    <?php if ($error === '' && $buzones === []): ?>
        <p class="buzones-empty"><?= $busqueda === '' ? 'No hay buzones para mostrar.' : 'No encontramos buzones con esa dirección.' ?></p>
    <?php elseif ($error === ''): ?>
        <div class="buzones-columnas">
            <span class="buzones-columna-escritorio">Buzón, alias y responsables</span>
            <a class="buzones-orden" href="<?= $url(['espacio' => $ordenEspacio === 'desc' ? 'asc' : 'desc']) ?>">
                Espacio utilizado
                <span aria-hidden="true"><?= match ($ordenEspacio) { 'desc' => '↓', 'asc' => '↑', default => '↕' } ?></span>
                <span class="visually-hidden"><?= match ($ordenEspacio) {
                    'desc' => 'ordenado de mayor a menor ocupación. Cambiar a menor a mayor.',
                    'asc' => 'ordenado de menor a mayor ocupación. Cambiar a mayor a menor.',
                    default => 'ordenar de mayor a menor ocupación.',
                } ?></span>
            </a>
            <span class="buzones-columna-escritorio">Limpieza</span>
        </div>
        <ul class="buzones-list">
                <?php foreach ($buzones as $buzon):
                    $espacio = espacioBuzonHostinger($buzon);
                    $enAlerta = $espacio !== null && $espacio['porcentaje'] >= $umbral;
                    $estado = strtolower($buzon['status']);
                    $etiquetaEstado = match ($estado) {
                        'active' => 'Activo', 'inactive' => 'Inactivo', 'suspended' => 'Suspendido',
                        default => $buzon['status'],
                    };
                ?>
                    <li class="buzones-row">
                        <div class="buzones-identidad">
                            <div class="buzones-address">
                                <strong><?= $escapar($buzon['address']) ?></strong>
                                <a href="administrar_buzon.php?correo=<?= rawurlencode($buzon['address']) ?>">Administrar</a>
                                <span class="buzones-status <?= $estado === 'active' ? 'is-active' : '' ?>"><?= $escapar($etiquetaEstado) ?></span>
                            </div>
                            <?php if (isset($aliasPorBuzon[$buzon['id']])): ?>
                                <div class="buzones-people">
                                    <small>Alias</small>
                                    <span><?= $escapar(implode(', ', $aliasPorBuzon[$buzon['id']])) ?></span>
                                </div>
                            <?php endif; ?>
                            <div class="buzones-people">
                                <small>Personas asignadas</small>
                                <span><?= $escapar($personasDelBuzon($buzon['id'])) ?></span>
                                <?php if ($editar !== $buzon['id']): ?>
                                    <a href="<?= $url(['pagina' => $pagina, 'editar' => $buzon['id']]) ?>#editar-asignacion">Editar asignación</a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="buzones-controles">
                            <div class="buzones-storage <?= $enAlerta ? 'is-warning' : '' ?>">
                                <small>Espacio utilizado</small>
                                <?php if ($espacio === null): ?>
                                    <span>Sin datos</span>
                                <?php else: ?>
                                    <span><?= $escapar(describirEspacioBuzonHostinger($espacio)) ?></span>
                                    <meter min="0" max="100" value="<?= min(100, $espacio['porcentaje']) ?>" aria-label="Porcentaje de espacio utilizado"></meter>
                                <?php endif; ?>
                            </div>
                            <div class="buzones-action">
                                <a class="btn btn-sm btn-light" href="<?= $escapar('limpieza_buzon.php?' . http_build_query(['id' => $buzon['id']])) ?>">Limpieza manual</a>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= $escapar('configurar_limpieza_buzon.php?' . http_build_query(['id' => $buzon['id']])) ?>">Programar limpieza</a>
                            </div>
                        </div>
                            <?php if ($editar === $buzon['id']): ?>
                                <form id="editar-asignacion" method="post" action="<?= $url(['pagina' => $pagina, 'editar' => $editar]) ?>#editar-asignacion" class="buzones-editor">
                                    <input type="hidden" name="csrf_token" value="<?= $escapar($csrf) ?>">
                                    <input type="hidden" name="buzon_id" value="<?= $escapar($buzon['id']) ?>">
                                    <fieldset class="mb-2">
                                        <legend class="fs-6">Marca una o varias personas activas</legend>
                                        <?php if (!$usuarios): ?>
                                            <p class="text-muted mb-2">No hay usuarios activos disponibles.</p>
                                        <?php endif; ?>
                                        <div class="buzones-picker">
                                            <?php foreach ($usuarios as $id => $usuario): ?>
                                                <label class="buzones-person">
                                                    <input class="form-check-input" type="checkbox" name="personas[]" value="<?= $id ?>" <?= in_array($id, $asignaciones[$editar] ?? [], true) ? 'checked' : '' ?>>
                                                    <span><strong><?= $escapar(trim($usuario['nombre_completo'] ?? '') ?: $usuario['usuario']) ?></strong><small><?= $escapar($usuario['usuario']) ?></small></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                    <button class="btn btn-sm btn-danger" type="submit">Guardar asignación</button>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= $url(['pagina' => $pagina]) ?>">Cancelar</a>
                                </form>
                            <?php endif; ?>
                    </li>
                <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($error === '' && $total > 0): ?>
        <footer class="buzones-footer">
            <span><?= $total ?> <?= $total === 1 ? 'buzón' : 'buzones' ?></span>
        <?php if ($ultimaPagina > 1): ?>
        <nav class="d-flex flex-wrap align-items-center gap-3" aria-label="Páginas de buzones">
            <?php if ($pagina > 1): ?>
                <a class="btn btn-outline-secondary" href="<?= $url(['pagina' => min($pagina - 1, $ultimaPagina)]) ?>">Anterior</a>
            <?php endif; ?>
            <span>Página <?= $pagina ?> de <?= $ultimaPagina ?></span>
            <?php if ($pagina < $ultimaPagina): ?>
                <a class="btn btn-outline-secondary" href="<?= $url(['pagina' => $pagina + 1]) ?>">Siguiente</a>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
        </footer>
    <?php endif; ?>
    </section>
    <?php if (!$exportar): ?>
        <aside class="buzones-panel buzones-limpieza" aria-labelledby="buzones-limpieza-titulo">
            <div class="buzones-toolbar">
                <h2 id="buzones-limpieza-titulo" class="fs-6 fw-bold mb-0">Limpieza automática</h2>
            </div>
            <?php if ($errorLimpieza !== ''): ?>
                <p class="buzones-empty"><?= $escapar($errorLimpieza) ?></p>
            <?php elseif ($reglasLimpieza === []): ?>
                <p class="buzones-empty">No hay buzones con limpieza automática configurada.</p>
            <?php endif; ?>
            <?php if ($reglasLimpieza !== []): ?>
                <table class="unstyled-table buzones-limpieza-tabla" aria-labelledby="buzones-limpieza-titulo">
                    <thead>
                        <tr>
                            <th scope="col">Correo</th>
                            <th scope="col">Regla</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reglasLimpieza as $regla):
                            $buzonId = $regla['buzon_id'];
                            $direccion = $direccionesLimpieza[$buzonId] ?? null;
                            $partesDireccion = $direccion === null ? [] : explode('@', $direccion, 2);
                            $valor = (int) $regla['valor'];
                            $dias = (int) $regla['dias_conservacion'];
                        ?>
                            <tr>
                                <td>
                                    <?php if ($direccion !== null): ?>
                                        <a href="<?= $escapar('configurar_limpieza_buzon.php?' . http_build_query(['id' => $buzonId])) ?>"><?= $escapar($partesDireccion[0]) ?><?php if (isset($partesDireccion[1])): ?><wbr>@<?= $escapar($partesDireccion[1]) ?><?php endif; ?></a>
                                    <?php else: ?>
                                        Dirección no disponible
                                        <small class="d-block text-muted"><?= $escapar($buzonId) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= $regla['modo'] === 'ocupacion' ? 'Al llegar al ' . $valor . '&nbsp;%' : 'Cada ' . $valor . '&nbsp;h' ?>
                                    <small class="d-block">Conserva <?= $dias === 1 ? 'solo hoy' : $dias . ' días' ?></small>
                                    <small class="d-block text-muted"><?= $regla['activa'] ? 'Activa' : 'Desactivada' ?></small>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </aside>
    <?php endif; ?>
</main>
