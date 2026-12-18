<?php
declare(strict_types=1);

function consultaBuzon(mysqli $db, string $sql, array $parametros = []): mysqli_stmt
{
    $stmt = $db->prepare($sql);
    if (!$stmt || !$stmt->execute($parametros)) {
        throw new RuntimeException('No se pudo actualizar el registro interno.');
    }
    return $stmt;
}

function auditarCambioBuzon(mysqli $db, string $accion, string $objetivo): void
{
    try {
        consultaBuzon($db, "INSERT INTO hostinger_auditoria (usuario_id,accion,objetivo,resultado) VALUES (?,?,?,'Completado')",
            [$_SESSION['id'], $accion, mb_substr($objetivo, 0, 512)]);
    } catch (RuntimeException $e) {
        error_log('No se pudo auditar el cambio de buzón: ' . $accion);
    }
}

function nombreLocalCorreo(string $nombre): string
{
    $nombre = strtolower(trim($nombre));
    if (strlen($nombre) > 50 || !preg_match('/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/D', $nombre)) {
        throw new RuntimeException('Usa hasta 50 letras sin acentos o números, separados por punto, guion o guion bajo.');
    }
    return $nombre;
}

function validarClaveCorreo(string $clave): void
{
    if (!preg_match('/^(?=.*[A-Z])(?=.*[a-z])(?=.*[0-9])(?=.*[^a-zA-Z0-9\s])[!-~]{8,50}$/D', $clave)) {
        throw new RuntimeException('La contraseña requiere de 8 a 50 caracteres ASCII sin espacios, mayúscula, minúscula, número y símbolo.');
    }
}

function buscarBuzonExacto(string $token, string $plan, string $correo): ?array
{
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL) || !str_ends_with($correo, '@' . HOSTINGER_DOMINIO_BUZONES)) {
        throw new RuntimeException('Dirección fuera del dominio.');
    }
    $pagina = 1;
    do {
        $r = consultarBuzonesHostinger($token, $plan, $correo, $pagina);
        foreach ($r['data'] as $fila) {
            if (strcasecmp($fila['address'], $correo) === 0) {
                return $fila;
            }
        }
    } while ($pagina++ * $r['meta']['perPage'] < $r['meta']['total']);
    return null;
}

function guardarPerfilBuzon(mysqli $db, string $id, string $area, int $alertas): void
{
    consultaBuzon($db, 'INSERT INTO hostinger_perfiles (buzon_id, departamento, alertas) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE departamento = VALUES(departamento), alertas = VALUES(alertas)', [$id, $area, $alertas]);
}

function gestionarCorreo(mysqli $db, string $token, string $plan, ?array $buzon, array $aliasIds, array $usuarios, array $datos): string
{
    $accion = $datos['accion'] ?? '';
    $id = $buzon['id'] ?? '';
    $correo = $buzon['address'] ?? '';
    $area = trim($datos['departamento'] ?? '');
    $alertas = isset($datos['alertas']) ? 1 : 0;
    $clave = $datos['clave'] ?? '';
    $alias = trim($datos['alias'] ?? '');
    $responsable = $datos['responsable'] ?? '';
    if (($accion === 'crear' && $buzon !== null)
        || !in_array($accion, ['crear','perfil','clave','agregar_alias','quitar_alias','eliminar'], true)
        || ($accion !== 'crear' && (!$id || $id !== ($datos['id'] ?? '')))) {
        throw new RuntimeException('El buzón cambió. Recarga la página.');
    }
    if (mb_strlen($area) > 100 || ($responsable !== '' && (!ctype_digit($responsable) || !isset($usuarios[$responsable])))) {
        throw new RuntimeException('Revisa el departamento y el responsable.');
    }
    if (in_array($accion, ['crear', 'clave'], true)) {
        validarClaveCorreo($clave);
    }
    if ($accion === 'crear') {
        $local = nombreLocalCorreo($datos['local'] ?? '');
        $correo = $local . '@' . HOSTINGER_DOMINIO_BUZONES;
        if (buscarBuzonExacto($token, $plan, $correo)) {
            throw new RuntimeException('Esta cuenta ya existe.');
        }
    }
    if ($accion === 'agregar_alias' || ($accion === 'crear' && $alias !== '')) {
        $alias = nombreLocalCorreo($alias);
        $destino = $alias . '@' . HOSTINGER_DOMINIO_BUZONES;
        if ($destino === $correo || buscarBuzonExacto($token, $plan, $destino)) {
            throw new RuntimeException('El alias coincide con una cuenta.');
        }
    }
    if ($accion === 'crear' || $accion === 'agregar_alias') {
        foreach ($aliasIds as $grupo) {
            if (($accion === 'crear' && isset($grupo[$correo])) || isset($grupo[$destino ?? ''])) {
                throw new RuntimeException('La dirección ya se utiliza como alias.');
            }
        }
    }
    if ($accion === 'quitar_alias' && empty($aliasIds[$id][$alias])) {
        throw new RuntimeException('Ese alias ya no pertenece al buzón.');
    }
    if ($accion === 'eliminar' && ($datos['confirmar'] ?? '') !== $correo) {
        throw new RuntimeException('Escribe exactamente el correo que deseas eliminar.');
    }

    $objetivo = $correo;
    if (in_array($accion, ['crear','agregar_alias','quitar_alias'], true) && $alias !== '') {
        $objetivo .= ' · ' . ($destino ?? $alias);
    }
    $evento = consultaBuzon($db, "INSERT INTO hostinger_auditoria (usuario_id,accion,objetivo,resultado)
        VALUES (?,?,?,'Pendiente')", [$_SESSION['id'], $accion, $objetivo])->insert_id;
    $ruta = 'mailboxes/' . rawurlencode($id);
    $resultado = 'Sin confirmar';
    $creado = false;
    try {
        switch ($accion) {
            case 'crear':
                $nuevo = consultarCorreoHostinger($token, 'orders/' . rawurlencode($plan) . '/mailboxes', [], 'POST',
                    ['local_part' => $local, 'password' => $clave]);
                $creado = true;
                if (empty($nuevo['id']) || strcasecmp($nuevo['address'] ?? '', $correo) !== 0) {
                    $nuevo = buscarBuzonExacto($token, $plan, $correo);
                }
                if (empty($nuevo['id'])) {
                    throw new RuntimeException('La cuenta aún no aparece en el listado.');
                }
                $id = $nuevo['id'];
                guardarPerfilBuzon($db, $id, $area, $alertas);
                if ($responsable !== '') {
                    consultaBuzon($db, 'INSERT INTO hostinger_buzones_responsables (buzon_id,usuarios_json) VALUES (?,?)',
                        [$id, json_encode([(int) $responsable])]);
                }
                if ($alias !== '') {
                    consultarCorreoHostinger($token, 'mailboxes/' . rawurlencode($id) . '/aliases', [], 'POST', ['local_part' => $alias]);
                }
                break;
            case 'perfil':
                guardarPerfilBuzon($db, $id, $area, $alertas);
                break;
            case 'clave':
                consultarCorreoHostinger($token, $ruta . '/password', [], 'PATCH', ['password' => $clave]);
                break;
            case 'agregar_alias':
                consultarCorreoHostinger($token, $ruta . '/aliases', [], 'POST', ['local_part' => $alias]);
                break;
            case 'quitar_alias':
                consultarCorreoHostinger($token, 'aliases/' . rawurlencode($aliasIds[$id][$alias]), [], 'DELETE');
                break;
            case 'eliminar':
                if (!bloquearLimpiezaBuzon($db, $id, true)) {
                    throw new RuntimeException('El buzón está ocupado. Vuelve a intentarlo.');
                }
                try {
                    consultarCorreoHostinger($token, $ruta, [], 'DELETE');
                    $resultado = 'Eliminado, limpieza local pendiente';
                    foreach (['hostinger_limpieza_automatica','hostinger_buzones_responsables','hostinger_perfiles','hostinger_buzones_alertas'] as $tabla) {
                        consultaBuzon($db, "DELETE FROM $tabla WHERE buzon_id = ?", [$id]);
                    }
                } finally {
                    bloquearLimpiezaBuzon($db, $id, false);
                }
                break;
        }
        $resultado = 'Completado';
        return $correo;
    } catch (RuntimeException $e) {
        if ($creado) {
            $resultado = 'Creado con configuración incompleta';
            throw new RuntimeException('Cuenta creada. Revisa el perfil, responsable y alias antes de continuar.');
        }
        if ($resultado === 'Eliminado, limpieza local pendiente') {
            throw new RuntimeException('Hostinger eliminó el buzón. Revisa los registros locales pendientes.');
        }
        throw $e;
    } finally {
        consultaBuzon($db, 'UPDATE hostinger_auditoria SET resultado=? WHERE id=?', [$resultado, $evento]);
    }
}
