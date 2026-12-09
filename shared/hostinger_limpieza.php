<?php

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
    $contenido = curl_exec($curl);
    $estado = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    if ($estado === 204 && $contenido !== false) {
        return [];
    }
    if ($estado === 401 || $estado === 403) {
        throw new RuntimeException('Agentic Mail rechazó el acceso. Revisa el token y su acceso al buzón.');
    }
    if ($estado === 429) {
        throw new RuntimeException('Hostinger limitó las consultas temporalmente. Intenta de nuevo más tarde.');
    }
    $respuesta = is_string($contenido) ? json_decode($contenido, true) : null;
    if ($estado !== 200 || !is_array($respuesta['data'] ?? null)) {
        throw new RuntimeException('Hostinger no confirmó la operación. Vuelve a consultar el buzón.');
    }
    return $respuesta;
}

function recorrerPaginasAgenticMail(string $token, string $ruta, ?array $datos = null, array $opciones = []): Generator
{
    $pagina = 1;
    do {
        $respuesta = consultarAgenticMail($token, $ruta, ['page' => $pagina, 'perPage' => 100] + $opciones, $datos);
        $ultima = $respuesta['pagination']['totalPages'] ?? null;
        if (!is_int($ultima) || $ultima < 0 || !array_is_list($respuesta['data'] ?? [])) {
            throw new RuntimeException('Hostinger devolvió una paginación inválida.');
        }
        yield from $respuesta['data'];
        $pagina++;
    } while ($pagina <= $ultima);
}

function planLimpiezaBuzon(string $token, string $base, string $corte): array
{
    $plan = [];
    foreach (recorrerPaginasAgenticMail($token, $base . '/folders') as $carpeta) {
        $ruta = $carpeta['path'] ?? null;
        if (!is_string($ruta) || $ruta === '') {
            throw new RuntimeException('Hostinger devolvió una carpeta sin ruta.');
        }
        $mensajes = $base . '/folders/' . str_replace('.', '%2E', rawurlencode($ruta)) . '/messages';
        $uids = [];
        foreach (recorrerPaginasAgenticMail($token, $mensajes . '/search', ['before' => $corte], ['sort' => 'uid']) as $correo) {
            $uid = $correo['uid'] ?? null;
            if (!is_int($uid) || $uid < 1) {
                throw new RuntimeException('Hostinger devolvió un mensaje sin un identificador válido.');
            }
            $uids[$uid] = hash('sha256', serialize([$correo['messageId'] ?? null, $correo['date'] ?? null, $correo['size'] ?? null]));
        }
        ksort($uids, SORT_NUMERIC);
        $plan[$ruta] = ['mensajes' => $mensajes, 'uids' => $uids];
    }
    ksort($plan, SORT_STRING);
    return $plan;
}
