<?php
declare(strict_types=1);

function normalizarRemitentePermitido(string $valor): ?string
{
    $valor = strtolower(trim($valor));
    if (str_starts_with($valor, '@')) {
        $valor = substr($valor, 1);
        if (str_contains($valor, '@')) {
            return null;
        }
    }
    if (str_contains($valor, '@')) {
        return filter_var($valor, FILTER_VALIDATE_EMAIL) ? $valor : null;
    }
    return str_contains($valor, '.') && !str_ends_with($valor, '.')
        && !filter_var($valor, FILTER_VALIDATE_IP)
        && filter_var($valor, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? $valor : null;
}

function listaBlancaHostinger(mysqli $conexion): array
{
    $resultado = $conexion->query('SELECT remitente FROM hostinger_lista_blanca ORDER BY remitente');
    if (!$resultado) {
        throw new RuntimeException('No se pudo consultar la lista blanca.');
    }
    return array_fill_keys(array_column($resultado->fetch_all(MYSQLI_ASSOC), 'remitente'), true);
}

function leerPaginasListaBlanca(string $token, string $ruta, array $opciones = []): Generator
{
    try {
        yield from recorrerPaginasAgenticMail($token, $ruta, null, $opciones, true);
    } catch (RuntimeException $e) {
        $paso = str_ends_with($ruta, '/folders') ? 'listar carpetas' : 'leer Spam';
        throw new RuntimeException("Error al {$paso}. " . $e->getMessage(), $e->getCode(), $e);
    }
}

function recuperarSpamPermitido(string $token, string $id, array $lista): int
{
    $base = 'mailboxes/' . $id . '/folders';
    $especiales = $alternativas = [];
    foreach (leerPaginasListaBlanca($token, $base) as $carpeta) {
        $ruta = $carpeta['path'] ?? '';
        $uso = strtolower($carpeta['specialUse'] ?? '');
        if (in_array($ruta, ['', '.', '..'], true) || strtolower($ruta) === 'inbox') {
            continue;
        }
        if (in_array($uso, ['\junk', '\spam'], true)) {
            $especiales[$ruta] = true;
        } elseif ($uso === '' && preg_match('~^(?:INBOX[./])?(?:Spam|Junk|Correo no deseado)$~iD', $ruta)) {
            $alternativas[$ruta] = true;
        }
    }

    $movidos = 0;
    foreach (array_keys($especiales ?: $alternativas) as $ruta) {
        $mensajes = $base . '/' . rawurlencode((string) $ruta) . '/messages';
        // Terminar la paginación antes de cambiar el contenido de la carpeta.
        $uids = [];
        foreach (leerPaginasListaBlanca($token, $mensajes, ['sort' => 'uid']) as $mensaje) {
            $uid = $mensaje['uid'] ?? null;
            $correo = $mensaje['from']['address'] ?? null;
            if (!is_int($uid) || $uid < 1 || !is_string($correo) || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $correo = strtolower($correo);
            $dominio = substr($correo, strrpos($correo, '@') + 1);
            if (isset($lista[$correo]) || isset($lista[$dominio])) {
                $uids[$uid] = true;
            }
        }
        foreach (array_chunk(array_keys($uids), 100) as $lote) {
            try {
                consultarAgenticMail($token, $mensajes . '/move', [], ['uids' => $lote, 'targetFolder' => 'INBOX']);
            } catch (RuntimeException $e) {
                throw new RuntimeException('No se confirmó el traslado a Entrada. ' . $e->getMessage(), $e->getCode(), $e);
            }
            $movidos += count($lote);
            registrarLimpieza('lista_blanca', ['id' => $id, 'carpeta' => $ruta, 'cantidad' => count($lote)]);
        }
    }
    return $movidos;
}
