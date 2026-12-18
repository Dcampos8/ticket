<?php

const HOSTINGER_DOMINIO_BUZONES = 'transportesvaladez.com';
const HOSTINGER_UMBRAL_ESPACIO = 70;
const HOSTINGER_INCREMENTO_ESPACIO = 10;

function porcentajeConfiguracionBuzones(string $valor): ?int
{
    $porcentaje = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    return $porcentaje === false ? null : $porcentaje;
}

function nivelAlertaEspacioBuzon(float $porcentaje, int $umbral, int $incremento): ?int
{
    if ($porcentaje < $umbral) {
        return null;
    }
    return $umbral + (int) floor(($porcentaje - $umbral) / $incremento) * $incremento;
}

function enviarAlertaEspacioTelegram(string $token, string $chat, string $mensaje): bool
{
    if (!function_exists('curl_init') || !preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $token) || $chat === '') {
        return false;
    }

    $curl = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $chat, 'text' => $mensaje]),
    ]);
    $contenido = curl_exec($curl);
    $estado = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $respuesta = is_string($contenido) ? json_decode($contenido, true) : null;
    return $estado === 200 && ($respuesta['ok'] ?? false) === true;
}

function consultarCorreoHostinger(string $token, string $ruta, array $parametros, string $metodo = 'GET', array $datos = []): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('La consulta requiere la extensión cURL de PHP.');
    }
    if (preg_match('/[\r\n]/', $token)) {
        throw new RuntimeException('Revisa el formato del token en Conexiones e integraciones.');
    }

    $url = 'https://developers.hostinger.com/api/mail/v1/' . $ruta . ($parametros ? '?' . http_build_query($parametros) : '');
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $token],
        CURLOPT_CUSTOMREQUEST => $metodo,
    ]);
    if ($datos) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($datos, JSON_THROW_ON_ERROR));
    }
    $contenido = curl_exec($curl);
    $estado = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($estado === 401 || $estado === 403) {
        throw new RuntimeException('Hostinger rechazó el acceso. Revisa el token y los permisos de la cuenta.');
    }
    if ($estado === 429) {
        throw new RuntimeException('Hostinger limitó las consultas. Espera un momento y vuelve a intentar.');
    }
    $respuesta = is_string($contenido) ? json_decode($contenido, true) : null;
    if ($metodo !== 'GET') {
        if ($estado === 204) {
            return [];
        }
        if (in_array($estado, [200, 201], true) && is_array($respuesta) && !isset($respuesta['error'])) {
            return is_array($respuesta['data'] ?? null) ? $respuesta['data'] : $respuesta;
        }
        throw new RuntimeException(match ($estado) {
            409 => 'Conflicto en Hostinger. Revisa la disponibilidad, el plan y los alias.',
            422, 400 => 'Hostinger rechazó los datos. Revisa la dirección y los requisitos de contraseña.',
            404 => 'El recurso ya no existe en Hostinger.',
            default => "Hostinger no confirmó el cambio (HTTP {$estado}). Comprueba el estado antes de repetirlo.",
        }, $estado);
    }
    if ($estado !== 200 || !is_array($respuesta['data'] ?? null)) {
        throw new RuntimeException('No se pudo consultar el listado de Hostinger. Intenta de nuevo.');
    }

    return $respuesta;
}

function buscarPlanCorreoHostinger(string $token, string $dominio): string
{
    $planes = consultarCorreoHostinger($token, 'orders', ['domain' => $dominio]);
    foreach ($planes['data'] as $plan) {
        if (strcasecmp($plan['domain']['name'] ?? '', $dominio) === 0 && !empty($plan['id'])) {
            return $plan['id'];
        }
    }
    throw new RuntimeException('La cuenta de Hostinger no devolvió un plan de correo para este dominio.');
}

function consultarBuzonesHostinger(string $token, string $plan, string $busqueda, int $pagina): array
{
    $parametros = ['page' => $pagina, 'sort' => 'address'];
    if ($busqueda !== '') {
        $parametros['search'] = $busqueda;
    }
    $respuesta = consultarCorreoHostinger($token, 'orders/' . rawurlencode($plan) . '/mailboxes', $parametros);
    return normalizarPaginacionCorreoHostinger($respuesta);
}

function normalizarPaginacionCorreoHostinger(array $respuesta): array
{
    $total = $respuesta['meta']['total'] ?? null;
    $porPagina = $respuesta['meta']['perPage'] ?? $respuesta['meta']['per_page'] ?? null;
    if (!is_int($total) || $total < 0 || !is_int($porPagina) || $porPagina < 1) {
        throw new RuntimeException('Hostinger devolvió una paginación inválida.');
    }
    $respuesta['meta']['perPage'] = $porPagina;
    return $respuesta;
}

function consultarAliasPorBuzonHostinger(string $token, string $plan, ?array &$ids = null): array
{
    $ruta = 'orders/' . rawurlencode($plan) . '/aliases';
    $aliasPorBuzon = [];
    $pagina = 1;
    do {
        $respuesta = normalizarPaginacionCorreoHostinger(consultarCorreoHostinger($token, $ruta, ['page' => $pagina]));
        foreach ($respuesta['data'] as $alias) {
            $buzonId = $alias['mailbox']['id'] ?? null;
            $direccion = $alias['address'] ?? null;
            if (!is_string($buzonId) || $buzonId === '' || !is_string($direccion) || $direccion === '') {
                throw new RuntimeException('Hostinger devolvió un alias sin buzón o dirección.');
            }
            $aliasPorBuzon[$buzonId][$direccion] = $direccion;
            if (isset($alias['id'])) {
                $ids[$buzonId][$direccion] = $alias['id'];
            }
        }
        $pagina++;
    } while (($pagina - 1) * $respuesta['meta']['perPage'] < $respuesta['meta']['total']);

    return $aliasPorBuzon;
}

function celdaCsvHostinger(string $valor): string
{
    // Los programas de hojas de cálculo pueden evaluar fórmulas al abrir un CSV.
    return preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $valor) ? "'" . $valor : $valor;
}

function espacioBuzonHostinger(array $buzon): ?array
{
    $uso = $buzon['usage']['storageUsed'] ?? $buzon['usage']['storage_used'] ?? null;
    $cuota = $buzon['usage']['storageQuota'] ?? $buzon['usage']['storage_quota'] ?? null;
    if ((!is_int($uso) && !(is_string($uso) && ctype_digit($uso)))
        || (!is_int($cuota) && !(is_string($cuota) && ctype_digit($cuota)))) {
        return null;
    }

    $uso = (int) $uso;
    $cuota = (int) $cuota;
    if ($uso < 0 || $cuota <= 0) {
        return null;
    }

    return ['uso' => $uso, 'cuota' => $cuota, 'porcentaje' => $uso * 100 / $cuota];
}

function describirEspacioBuzonHostinger(array $espacio): string
{
    $formato = static function (float $kb): string {
        if ($kb >= 1024 ** 2) {
            return number_format($kb / (1024 ** 2), 2) . ' GB';
        }
        if ($kb >= 1024) {
            return number_format($kb / 1024, 2) . ' MB';
        }
        return number_format($kb) . ' KB';
    };

    $porcentaje = floor($espacio['porcentaje'] * 10) / 10;
    return $formato($espacio['uso']) . ' de ' . $formato($espacio['cuota'])
        . ' (' . number_format($porcentaje, 1) . ' %)';
}
