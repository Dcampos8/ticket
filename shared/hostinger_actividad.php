<?php
declare(strict_types=1);

const REGISTROS_CORREO = [
    'access' => 'Accesos', 'inbound' => 'Entrantes', 'outbound' => 'Salientes',
    'action' => 'Cambios en Hostinger', 'mailbox-actions' => 'Eventos del buzón',
];

function registrosCorreo(string $token, string $plan, string $tipo, array $filtros): array
{
    if (!isset(REGISTROS_CORREO[$tipo])) {
        throw new RuntimeException('Registro desconocido.');
    }
    return normalizarPaginacionCorreoHostinger(consultarCorreoHostinger($token,
        'orders/' . rawurlencode($plan) . '/logs/' . $tipo, $filtros));
}

function recorrerRegistrosCorreo(string $token, string $plan, string $tipo, array $filtros): Generator
{
    $pagina = 1;
    do {
        $r = registrosCorreo($token, $plan, $tipo, ['page' => $pagina, 'per_page' => 100] + $filtros);
        yield from $r['data'];
    } while ($pagina++ * $r['meta']['perPage'] < $r['meta']['total']);
}

function cuentasCorreo(string $token, string $plan): Generator
{
    $pagina = 1;
    do {
        $r = consultarBuzonesHostinger($token, $plan, '', $pagina);
        yield from $r['data'];
    } while ($pagina++ * $r['meta']['perPage'] < $r['meta']['total']);
}

function campoCorreo(array $fila, string $nombre): string
{
    $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $nombre))));
    $dato = $fila[$nombre] ?? $fila[$camel] ?? null;
    if (is_bool($dato)) {
        return $dato ? 'Sí' : 'No';
    }
    return is_scalar($dato) ? (string) $dato : '';
}

function detalleEntrega(array $fila): string
{
    $texto = [];
    foreach ($fila['relay_events'] ?? $fila['relayEvents'] ?? [] as $evento) {
        if (is_array($evento)) {
            $texto[] = implode(' ', array_filter(array_map(fn($k) => campoCorreo($evento, $k), ['address_to','status','dsn','response'])));
        }
    }
    return implode("\n", $texto);
}

function detectarIntentosCorreo(iterable $fallos): array
{
    $conteo = [];
    foreach ($fallos as $fila) {
        $cuenta = strtolower(campoCorreo($fila, 'account'));
        $ip = campoCorreo($fila, 'remote_ip');
        if (filter_var($cuenta, FILTER_VALIDATE_EMAIL) && filter_var($ip, FILTER_VALIDATE_IP)) {
            $clave = $cuenta . ' · ' . $ip;
            $conteo[$clave] = ($conteo[$clave] ?? 0) + 1;
        }
    }
    return array_filter($conteo, fn($n) => $n >= 5);
}

function resumenCuentasCorreo(mysqli $db, iterable $cuentas): array
{
    $personas = array_flip(array_column($db->query('SELECT id FROM usuarios WHERE activo=1')->fetch_all(MYSQLI_ASSOC), 'id'));
    $responsables = array_column($db->query('SELECT * FROM hostinger_buzones_responsables')->fetch_all(MYSQLI_ASSOC), 'usuarios_json', 'buzon_id');
    $areas = array_column($db->query('SELECT * FROM hostinger_perfiles')->fetch_all(MYSQLI_ASSOC), 'departamento', 'buzon_id');
    $anterior = array_column($db->query('SELECT buzon_id,uso FROM hostinger_uso_diario WHERE dia=UTC_DATE()-INTERVAL 7 DAY')->fetch_all(MYSQLI_ASSOC), 'uso', 'buzon_id');
    $filas = [];
    foreach ($cuentas as $cuenta) {
        $id = $cuenta['id'];
        $espacio = espacioBuzonHostinger($cuenta);
        $asignados = json_decode($responsables[$id] ?? '[]', true) ?: [];
        $activo = array_filter($asignados, fn($persona) => isset($personas[$persona]));
        $filas[] = [
            'Correo' => $cuenta['address'], 'Departamento' => $areas[$id] ?? '',
            'Responsable activo' => $activo ? 'Sí' : 'Sin asignar',
            'Uso' => $espacio ? describirEspacioBuzonHostinger($espacio) : '',
            'Cambio en 7 días' => $espacio && isset($anterior[$id]) ? sprintf('%+.1f MB', ($espacio['uso'] - $anterior[$id]) / 1024) : '',
        ];
    }
    return $filas;
}
