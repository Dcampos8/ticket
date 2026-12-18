<?php
declare(strict_types=1);

function ordenarTurnoListaBlanca(array $ids, string $siguiente): array
{
    sort($ids, SORT_STRING);
    foreach ($ids as $pos => $id) {
        if (strcmp((string) $id, $siguiente) >= 0) {
            return array_merge(array_slice($ids, $pos), array_slice($ids, 0, $pos));
        }
    }
    return $ids;
}

// El cron mantiene el bloqueo global de MySQL durante todo el turno.
function ejecutarTurnoListaBlanca(string $archivo, callable $revisar): int
{
    $avance = is_file($archivo) ? json_decode((string) file_get_contents($archivo), true) : [];
    if (!is_array($avance) || !is_writable(dirname($archivo))) {
        throw new RuntimeException('Verifica el archivo de avance y los permisos de logs/.');
    }
    if (($avance['hasta'] ?? 0) > time()) {
        echo "Revisión en pausa por límite de Hostinger.\n";
        return 0;
    }
    try {
        $resultado = $revisar($avance);
        unset($avance['hasta'], $avance['pausa']);
    } catch (RuntimeException $e) {
        if ($e->getCode() !== 429) {
            throw $e;
        }
        $causa = $e->getPrevious() ?? $e;
        $espera = $causa instanceof LimiteAgenticMail ? $causa->espera : 0;
        $avance['pausa'] = min(900, 2 * ($avance['pausa'] ?? 30));
        $segundos = max($espera, $avance['pausa']);
        $avance['hasta'] = time() + $segundos;
        echo "HTTP 429. Pausa de al menos {$segundos} segundos. Se retomará la revisión pendiente.\n";
        $resultado = 1;
    } finally {
        if (file_put_contents($archivo . '.tmp', json_encode($avance, JSON_THROW_ON_ERROR)) === false
            || !rename($archivo . '.tmp', $archivo)) {
            throw new RuntimeException('No se pudo guardar el avance de la lista blanca en logs/.');
        }
    }
    return $resultado;
}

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

function leerPaginasListaBlanca(string $token, string $ruta, array $opciones = [], ?array $filtros = null): Generator
{
    try {
        yield from recorrerPaginasAgenticMail($token, $ruta, $filtros, $opciones, true);
    } catch (RuntimeException $e) {
        $paso = str_ends_with($ruta, '/folders') ? 'listar carpetas' : ($filtros ? 'leer Entrada' : 'leer Spam');
        throw new RuntimeException("Error al {$paso}. " . $e->getMessage(), $e->getCode(), $e);
    }
}

function carpetasSpamHostinger(string $token, string $id): array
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
            $especiales[$ruta] = ($carpeta['messageCount'] ?? null) !== 0;
        } elseif ($uso === '' && preg_match('~^(?:INBOX[./])?(?:Spam|Junk|Correo no deseado)$~iD', $ruta)) {
            $alternativas[$ruta] = ($carpeta['messageCount'] ?? null) !== 0;
        }
    }

    return $especiales ?: $alternativas;
}

function estadoRemitenteSpam(string $correo, array $blanca, array $negra): string
{
    $correo = strtolower(trim($correo));
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        return 'Sin dirección válida';
    }
    $dominio = substr($correo, strrpos($correo, '@') + 1);
    if (isset($blanca[$correo]) || isset($blanca[$dominio])) {
        return 'En lista blanca';
    }
    if (isset($negra[$correo]) || isset($negra[$dominio])) {
        return 'En lista negra';
    }
    return '';
}

function recuperarSpamPermitido(string $token, string $id, array $lista, array $negra = [], ?callable $registrar = null): int
{
    $base = 'mailboxes/' . $id . '/folders';
    $movidos = 0;
    $spam = carpetasSpamHostinger($token, $id);
    $tareas = [];
    if ($lista) {
        foreach (array_keys(array_filter($spam)) as $origen) {
            $tareas[] = [$origen, 'INBOX', null];
        }
    }
    if ($negra) {
        if (count($spam) !== 1) {
            throw new RuntimeException('No se identificó una carpeta única de Spam.');
        }
        $tareas[] = ['INBOX', array_key_first($spam), ['since' => gmdate('Y-m-d', time() - 86400)]];
    }
    foreach ($tareas as [$ruta, $destino, $filtros]) {
        $mensajes = $base . '/' . rawurlencode((string) $ruta) . '/messages';
        // Terminar la paginación antes de cambiar el contenido de la carpeta.
        $uids = [];
        foreach (leerPaginasListaBlanca($token, $mensajes . ($filtros ? '/search' : ''), ['sort' => 'uid'], $filtros) as $mensaje) {
            $uid = $mensaje['uid'] ?? null;
            $correo = $mensaje['from']['address'] ?? null;
            if (!is_int($uid) || $uid < 1 || !is_string($correo) || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $correo = strtolower($correo);
            $dominio = substr($correo, strrpos($correo, '@') + 1);
            $permitido = isset($lista[$correo]) || isset($lista[$dominio]);
            $bloqueado = isset($negra[$correo]) || isset($negra[$dominio]);
            if ($filtros ? ($bloqueado && !$permitido) : $permitido) {
                $uids[$uid] = true;
            }
        }
        foreach (array_chunk(array_keys($uids), 100) as $lote) {
            try {
                consultarAgenticMail($token, $mensajes . '/move', [], ['uids' => $lote, 'targetFolder' => $destino]);
            } catch (RuntimeException $e) {
                throw new RuntimeException('No se confirmó el traslado a ' . $destino . '. ' . $e->getMessage(), $e->getCode(), $e);
            }
            if (!$filtros) {
                $movidos += count($lote);
            }
            registrarLimpieza($filtros ? 'lista_negra' : 'lista_blanca', ['id' => $id, 'carpeta' => $ruta, 'cantidad' => count($lote)]);
            if ($registrar) {
                $registrar($filtros ? 'Spam' : 'Entrada', count($lote));
            }
        }
    }
    return $movidos;
}
