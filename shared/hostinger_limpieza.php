<?php
require_once __DIR__ . '/log_limpieza.php';

class LimiteAgenticMail extends RuntimeException
{
    public function __construct(public readonly int $espera)
    {
        parent::__construct('Hostinger limitó las consultas temporalmente. Intenta de nuevo más tarde.', 429);
    }
}

function buzonesAgenticDelDominio(string $token, string $dominio): array
{
    if ($token === '') {
        throw new RuntimeException('Configura el token de Agentic Mail en Conexiones e integraciones.');
    }
    $cuenta = consultarAgenticMail($token, 'me');
    $buzones = [];
    foreach ($cuenta['data']['mailboxes'] ?? [] as $buzon) {
        $id = $buzon['resourceId'] ?? null;
        $direccion = $buzon['address'] ?? null;
        if (is_string($id) && preg_match('/^[A-Za-z0-9]{1,191}$/D', $id)
            && is_string($direccion) && str_ends_with(strtolower($direccion), '@' . $dominio)) {
            $buzones[$id] = $direccion;
        }
    }
    return $buzones;
}

const MAX_DIAS_CONSERVACION_BUZON = 3650;

function validarDiasConservacionBuzon(mixed $entrada): int
{
    $dias = is_string($entrada) || is_int($entrada)
        ? filter_var($entrada, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => MAX_DIAS_CONSERVACION_BUZON]])
        : false;
    if ($dias === false) {
        throw new RuntimeException('Indica de 1 a ' . MAX_DIAS_CONSERVACION_BUZON . ' días de conservación.');
    }
    return $dias;
}

function fechaCorteLimpiezaBuzon(int $dias = 3, ?DateTimeImmutable $ahora = null): DateTimeImmutable
{
    $zona = new DateTimeZone('America/Mexico_City');
    $hoy = ($ahora ?? new DateTimeImmutable())->setTimezone($zona)->setTime(0, 0);
    $anteriores = validarDiasConservacionBuzon($dias) - 1;
    return $hoy->sub(new DateInterval("P{$anteriores}D"));
}

function bloquearLimpiezaBuzon(mysqli $conexion, string $id, bool $adquirir): bool
{
    $nombre = 'ticket_buzon_' . substr(hash('sha256', $id), 0, 48);
    $stmt = $conexion->prepare($adquirir ? 'SELECT GET_LOCK(?, 0)' : 'SELECT RELEASE_LOCK(?)');
    $stmt->execute([$nombre]);
    return (int) ($stmt->get_result()->fetch_row()[0] ?? 0) === 1;
}

function eliminarPlanLimpiezaBuzon(string $token, array $plan, int &$eliminados, array $contexto): void
{
    registrarLimpieza('inicio_borrado', $contexto + [
        'previstos' => array_map(static fn($carpeta) => count($carpeta['uids']), $plan),
    ]);
    foreach ($plan as $nombre => $carpeta) {
        foreach (array_chunk(array_keys($carpeta['uids']), 100) as $lote) {
            consultarAgenticMail($token, $carpeta['mensajes'] . '/delete', [], ['uids' => $lote]);
            $eliminados += count($lote);
            registrarLimpieza('lote_confirmado', $contexto + [
                'carpeta' => $nombre, 'cantidad' => count($lote), 'acumulado' => $eliminados,
            ]);
        }
    }
}

function configuracionLimpiezaBuzon(mysqli $conexion, string $id): ?array
{
    $consulta = $conexion->prepare('SELECT * FROM hostinger_limpieza_automatica WHERE buzon_id = ?');
    $consulta->execute([$id]);
    return $consulta->get_result()->fetch_assoc();
}

function limpiezaAutomaticaPendiente(array $regla, int $ahora, ?float $ocupacion = null): bool
{
    if (!(int) $regla['activa']) {
        return false;
    }
    $ultima = $regla['ultima_revision'];
    if ($regla['modo'] === 'intervalo') {
        return $ahora - (int) ($ultima ?? $regla['configurada_en']) >= (int) $regla['valor'] * 3600;
    }
    return $ocupacion !== null && $ocupacion >= (int) $regla['valor']
        && ($ultima === null || $ahora - (int) $ultima >= 86400);
}

function consultarAgenticMail(string $token, string $ruta, array $query = [], ?array $datos = null): array
{
    if (!function_exists('curl_init') || preg_match('/[\r\n]/', $token)) {
        throw new RuntimeException('Revisa el token de Agentic Mail y la extensión cURL de PHP.');
    }

    $url = 'https://api.mail.hostinger.com/api/v1/' . $ruta;
    if ($query !== []) {
        $url .= '?' . http_build_query($query);
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PATH_AS_IS => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $token],
    ]);
    if ($datos !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($datos, JSON_THROW_ON_ERROR));
    }
    if (defined('HOSTINGER_INTERVALO_LISTA_MS')) {
        static $siguiente = 0;
        $espera = $siguiente - hrtime(true);
        if ($espera > 0) {
            usleep((int) ceil($espera / 1000));
        }
        $siguiente = hrtime(true) + HOSTINGER_INTERVALO_LISTA_MS * 1000000;
    }
    $contenido = curl_exec($curl);
    $estado = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($contenido === false) {
        throw new RuntimeException(curl_errno($curl) === CURLE_OPERATION_TIMEDOUT
            ? 'La consulta a Hostinger agotó el tiempo de espera.'
            : 'No se pudo establecer una conexión con Hostinger.');
    }
    if ($estado === 204 && $contenido !== false) {
        return [];
    }
    if ($estado === 401 || $estado === 403) {
        throw new RuntimeException('Agentic Mail rechazó el acceso. Revisa el token y su acceso al buzón.');
    }
    if ($estado === 429) {
        $segundos = defined('CURLINFO_RETRY_AFTER') ? (int) curl_getinfo($curl, CURLINFO_RETRY_AFTER) : 0;
        throw new LimiteAgenticMail($segundos);
    }
    $respuesta = is_string($contenido) ? json_decode($contenido, true) : null;
    if ($estado !== 200 || !is_array($respuesta['data'] ?? null)) {
        throw new RuntimeException($estado === 200
            ? 'Hostinger devolvió una respuesta con un formato inesperado.'
            : "Hostinger devolvió HTTP {$estado}.", $estado);
    }
    return $respuesta;
}

function espacioCuotaAgenticMail(array $datos): ?array
{
    if (($datos['supported'] ?? false) !== true) {
        return null;
    }
    $uso = $datos['totalUsage'] ?? null;
    $limite = $datos['totalLimit'] ?? null;
    foreach ($datos['quotas'] ?? [] as $recurso) {
        if (strtoupper($recurso['resourceName'] ?? '') === 'STORAGE') {
            $uso = $recurso['usage'] ?? null;
            $limite = $recurso['limit'] ?? null;
            break;
        }
    }
    if (!is_int($uso) || $uso < 0 || !is_int($limite) || $limite <= 0) {
        return null;
    }
    return ['uso' => $uso / 1024, 'cuota' => $limite / 1024, 'porcentaje' => $uso * 100 / $limite];
}

function recorrerPaginasAgenticMail(string $token, string $ruta, ?array $datos = null, array $opciones = [], bool $reintentarLectura = false): Generator
{
    $pagina = 1;
    do {
        $query = ['page' => $pagina, 'perPage' => 100] + $opciones;
        try {
            $respuesta = consultarAgenticMail($token, $ruta, $query, $datos);
        } catch (RuntimeException $e) {
            if (!$reintentarLectura || $datos !== null || $e->getCode() !== 503) {
                throw $e;
            }
            sleep(1);
            $respuesta = consultarAgenticMail($token, $ruta, $query);
        }
        $ultima = $respuesta['pagination']['totalPages'] ?? null;
        if (!is_int($ultima) || $ultima < 0 || !array_is_list($respuesta['data'] ?? [])) {
            throw new RuntimeException('Hostinger devolvió una paginación inválida.');
        }
        yield from $respuesta['data'];
        $pagina++;
    } while ($pagina <= $ultima);
}

function planLimpiezaBuzon(string $token, string $base, string $corte, ?array &$carpetasConError = null): array
{
    $plan = [];
    foreach (recorrerPaginasAgenticMail($token, $base . '/folders') as $carpeta) {
        $ruta = $carpeta['path'] ?? null;
        if (!is_string($ruta) || $ruta === '' || $ruta === '.' || $ruta === '..') {
            throw new RuntimeException('Hostinger devolvió una carpeta sin ruta.');
        }
        $mensajes = $base . '/folders/' . rawurlencode($ruta) . '/messages';
        $uids = [];
        try {
            foreach (recorrerPaginasAgenticMail($token, $mensajes . '/search', ['before' => $corte], ['sort' => 'uid']) as $correo) {
                $uid = $correo['uid'] ?? null;
                if (!is_int($uid) || $uid < 1) {
                    throw new RuntimeException('Hostinger devolvió un mensaje sin un identificador válido.');
                }
                $uids[$uid] = hash('sha256', serialize([$correo['messageId'] ?? null, $correo['date'] ?? null, $correo['size'] ?? null]));
            }
        } catch (RuntimeException $e) {
            if ($carpetasConError === null) {
                throw new RuntimeException("No se pudo consultar la carpeta {$ruta}. " . $e->getMessage(), 0, $e);
            }
            $carpetasConError[$ruta] = $e->getMessage();
            continue;
        }
        ksort($uids, SORT_NUMERIC);
        $plan[$ruta] = ['mensajes' => $mensajes, 'uids' => $uids];
    }
    ksort($plan, SORT_STRING);
    return $plan;
}
