<?php
// 1. Cargar la configuración global
require_once(__DIR__ . '/../../config.php');

// 2. Control de Sesión
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 3. Verificar seguridad y módulo
require_once(ROOT_PATH . 'shared/permisos.php');
requerirModulo('mantenimiento');

// 4. Conexión a la base de datos
require_once(ROOT_PATH . 'backend/conexion.php');
$conexion->set_charset("utf8mb4");

$exportarExcel = ($_GET['exportar'] ?? '') === 'xlsx';
/* ================= CONSULTA BASE ================= */
$query = "
SELECT 
    mr.id_programacion,
    mr.fecha_real,
    mr.tecnico,
    mr.actividades,
    mr.refacciones,
    mr.observaciones,
    mr.ticket_generado,
    pm.area AS area_plan,
    u.nombre_completo AS nombre_responsable,
    eq.marca,
    eq.modelo,
    eq.no_serie
FROM mantenimientos_realizados mr
LEFT JOIN programacion_mantenimiento p ON mr.id_programacion = p.id
LEFT JOIN plan_mantenimiento pm ON p.id_plan = pm.id
LEFT JOIN usuarios u ON pm.responsable = u.id
LEFT JOIN inventario_equipos eq ON pm.id_equipo = eq.id
ORDER BY mr.fecha_real DESC
";

$result = $conexion->query($query, $exportarExcel ? MYSQLI_USE_RESULT : MYSQLI_STORE_RESULT);

if ($exportarExcel) {
    require_once(ROOT_PATH . 'admin/inventario/xlsxwriter/xlsxwriter.class.php');

    $writer = new XLSXWriter();
    $writer->setFormulaDetection(false);
    $hoja = 'Mantenimientos';
    $columnas = [
        'id_programacion' => 'ID de programación',
        'fecha_real' => 'Fecha de realización',
        'area_plan' => 'Área',
        'marca' => 'Marca',
        'modelo' => 'Modelo',
        'no_serie' => 'Número de serie',
        'nombre_responsable' => 'Responsable',
        'tecnico' => 'Técnico',
        'actividades' => 'Actividades',
        'refacciones' => 'Refacciones',
        'observaciones' => 'Observaciones',
        'ticket_generado' => 'Ticket generado',
    ];
    $writer->writeSheetHeader($hoja, array_fill_keys(array_values($columnas), 'string'), [
        'widths' => [21, 23, 23, 18, 22, 24, 28, 24, 48, 36, 48, 18],
        'freeze_rows' => 1,
        'font-style' => 'bold',
    ]);

    $campos = array_keys($columnas);
    while ($row = $result->fetch_assoc()) {
        $valores = [];
        foreach ($campos as $campo) {
            $valores[] = $row[$campo];
        }
        $writer->writeSheetRow($hoja, $valores);
    }
    $result->free();
    $conexion->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="historial_mantenimientos_' . date('Y-m-d') . '.xlsx"');
    header('Cache-Control: no-store');
    $writer->writeToStdOut();
    exit;
}

include(ROOT_PATH . 'admin/menu.php');

// Obtener el total de registros para el badge superior
$totalHistorial = $result->num_rows;
?>

<link rel="stylesheet" href="<?= defined('BASE_URL') ? BASE_URL : '/' ?>css/pages/admin__mantenimiento__historial_mantenimientos.css?v=<?= filemtime(__DIR__ . '/../../css/pages/admin__mantenimiento__historial_mantenimientos.css') ?>">
<link rel="stylesheet" href="<?= defined('BASE_URL') ? BASE_URL : '/' ?>css/brand.css?v=<?= filemtime(__DIR__ . '/../../css/brand.css') ?>">
<div class="historial-content">
    <div class="container-fluid mt-4">
        <div class="d-flex justify-content-between align-items-end mb-4">
            <div>
                <h2 class="fw-bold mb-0">Historial de Mantenimientos Realizados</h2>
                <p class="text-muted">Registro de órdenes completadas e infraestructura IT intervenida</p>
            </div>
            <div class="d-flex flex-wrap gap-2 justify-content-end align-items-center">
                <a href="?exportar=xlsx" class="btn btn-sm btn-outline-success fw-bold">
                    <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Exportar a Excel
                </a>
                <span class="badge bg-dark p-2">Total Registros: <?= $totalHistorial ?></span>
            </div>
        </div>

        <div class="main-card">
            <div class="table-responsive">
                <table class="table table-hover align-middle border shadow-sm">
                    <thead class="table-dark">
                        <tr>
                            <th>ID</th>
                            <th>Fecha</th>
                            <th>Equipo / Área</th>
                            <th>Responsable</th>
                            <th>Técnico</th>
                            <th>Actividades</th>
                            <th class="text-center">Ticket</th>
                            <th class="text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white">
                        <?php while($row = $result->fetch_assoc()): ?>
                        <tr>
                            <td><code><?= $row['id_programacion'] ?></code></td>
                            <td><?= date('d/m/Y', strtotime($row['fecha_real'])) ?></td>
                            <td>
                                <div class="fw-bold text-dark"><?= htmlspecialchars($row['marca'] . " " . $row['modelo']) ?></div>
                                <div class="small text-muted">SN: <?= htmlspecialchars($row['no_serie'] ?? '—') ?> | <?= htmlspecialchars($row['area_plan'] ?? 'N/A') ?></div>
                            </td>
                            <td>
                                <div class="small fw-bold text-danger"><?= htmlspecialchars($row['nombre_responsable'] ?? '—') ?></div>
                            </td>
                            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($row['tecnico'] ?? '—') ?></span></td>
                            <td class="small text-muted"><?= mb_strimwidth(htmlspecialchars($row['actividades']), 0, 50, "...") ?></td>
                            <td class="text-center">
                                <?= $row['ticket_generado'] ? '<span class="text-success">✅</span>' : '<span class="text-muted">—</span>' ?>
                            </td>
                            <td class="text-end">
                                <button class="btn btn-sm btn-primary fw-bold shadow-sm"
                                    onclick="verHojaServicio(
                                        <?= (int)$row['id_programacion'] ?>,
                                        '<?= addslashes(htmlspecialchars($row['tecnico'])) ?>',
                                        '<?= addslashes(htmlspecialchars($row['nombre_responsable'])) ?>'
                                    )">
                                    <i class="bi bi-printer-fill"></i> Ver / Imprimir
                                </button>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- MODAL HOJA DE SERVICIO -->
<div class="modal fade" id="modalHojaServicio" tabindex="-1">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content border-0 shadow-lg" style="border-radius: 12px;">
      <div class="modal-header bg-dark text-white">
        <h5 class="modal-title fw-bold"><i class="bi bi-file-earmark-text-fill me-2"></i> Hoja de Servicio Digital</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body bg-light" id="contenidoHoja">
        <!-- Contenido dinámico via AJAX -->
      </div>
      <div class="modal-footer bg-white">
        <button class="btn btn-outline-dark fw-bold" data-bs-dismiss="modal">Cerrar</button>
        <button class="btn btn-primary fw-bold shadow-sm" onclick="imprimirHoja()">
            <i class="bi bi-printer me-2"></i> Mandar a Impresora
        </button>
      </div>
    </div>
  </div>
</div>

<script>
function verHojaServicio(id_programacion, tecnico, responsable) {
    const modalDiv = document.getElementById('modalHojaServicio');
    const modal = new bootstrap.Modal(modalDiv);
    const contenedor = document.getElementById('contenidoHoja');

    contenedor.innerHTML = `
        <div class="text-center my-5">
            <div class="spinner-border text-danger" role="status"></div>
            <p class="mt-2 text-muted fw-bold">Generando documento...</p>
        </div>
    `;

    fetch('imprimir_hoja_servicio.php?id=' + id_programacion)
        .then(res => res.text())
        .then(html => {
            contenedor.innerHTML = html;

            const spanTecnico = document.getElementById('tecnicoServicio');
            if (spanTecnico) spanTecnico.textContent = tecnico;

            const spanEmpleado = document.getElementById('usuarioFirma');
            if (spanEmpleado) spanEmpleado.textContent = responsable;
        })
        .catch(err => {
            contenedor.innerHTML = '<div class="alert alert-danger m-3 fw-bold">Error crítico al recuperar la información del servidor.</div>';
        });

    modal.show();
}

function imprimirHoja() {
    const contenido = document.getElementById('contenidoHoja').innerHTML;
    const ventana = window.open('', '', 'width=950,height=800');

    ventana.document.write(`
        <html>
        <head>
            <title><?= tituloPaginaEmpresa('Hoja de Servicio - IT') ?></title>
            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
        </head>
        <body>
            ${contenido}
        </body>
        </html>
    `);

    ventana.document.close();
    ventana.focus();

    setTimeout(() => {
        ventana.print();
        ventana.close();
    }, 750);
}
</script>

<?php 
if (isset($conexion)) { 
    $conexion->close(); 
} 
?>
