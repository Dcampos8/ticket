<?php
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/passwords.php';

/** Conecta a la base de usuarios de SQL Server sin exponer los errores al usuario. */
function conectarSqlServerUsuarios(): PDO
{
    if (!extension_loaded('odbc') || !in_array('odbc', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('El servidor PHP requiere las extensiones odbc y pdo_odbc habilitadas.');
    }

    $username = (string) env('DB2_USER', '');
    $password = (string) env('DB2_PASS', '');
    if ($username === '') {
        throw new RuntimeException('Falta configurar DB2_USER en .env.');
    }

    return new PDO('odbc:mssql_odbc', $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

/** Lee la fuente una vez y devuelve filas en memoria; nunca persiste contraseñas en texto. */
function obtenerUsuariosSqlServer(): array
{
    $sqlsrv = conectarSqlServerUsuarios();
    $source = $sqlsrv->query('SELECT id_usuario, nombre, elpassword, status, email FROM dbo.Usuarios');
    return $source->fetchAll(PDO::FETCH_ASSOC);
}

/** Construye una vista previa segura que no incluye contraseña ni hash. */
function previsualizarUsuariosSqlServer(mysqli $mysql, string $mode = 'full', ?array $filasPuente = null): array
{
    if (!in_array($mode, ['full', 'insert_only'], true)) {
        throw new InvalidArgumentException('Modo de vista previa no válido.');
    }
    $rows = $filasPuente ?? obtenerUsuariosSqlServer();
    $existing = $mysql->prepare('SELECT id, rol FROM usuarios WHERE usuario = ? LIMIT 1');
    if (!$existing) {
        throw new RuntimeException('No se pudo preparar la consulta de vista previa en MySQL.');
    }

    $preview = [];
    $stats = ['total' => 0, 'agregar' => 0, 'actualizar' => 0, 'omitir_existentes' => 0, 'omitir_inactivos' => 0, 'omitir_sin_contrasena' => 0, 'inactivos' => 0];
    try {
        foreach ($rows as $row) {
            $user = trim((string) ($row['id_usuario'] ?? ''));
            if ($user === '') continue;
            $existing->bind_param('s', $user);
            $existing->execute();
            $cuenta = $existing->get_result()->fetch_assoc();
            $found = (bool) $cuenta;
            $hasPassword = (string) ($row['elpassword'] ?? '') !== '';
            $status = strtoupper(trim((string) ($row['status'] ?? '')));
            $active = $status === 'A';
            $name = trim((string) ($row['nombre'] ?? ''));
            $email = trim((string) ($row['email'] ?? ''));

            if (!$active) $stats['inactivos']++;
            if ($mode === 'insert_only' && $found) {
                $action = 'Omitir: ya existe en MySQL';
                $stats['omitir_existentes']++;
            } elseif (!$found && !$active) {
                $action = 'Omitir: cuenta inactiva';
                $stats['omitir_inactivos']++;
            } elseif ($filasPuente !== null && $found && $cuenta['rol'] !== 'usuario') {
                $action = 'Omitir: cuenta administrativa';
            } elseif ($filasPuente === null && !$hasPassword && !$found) {
                $action = 'Omitir: falta contraseña';
                $stats['omitir_sin_contrasena']++;
            } elseif ($found) {
                if ($mode === 'insert_only') {
                    $action = 'Omitir: ya existe en MySQL';
                    $stats['omitir_existentes']++;
                } else {
                    $action = $hasPassword ? 'Actualizar datos sincronizados' : 'Actualizar datos; conservar contraseña';
                    $stats['actualizar']++;
                }
            } else {
                $action = 'Agregar';
                $stats['agregar']++;
            }

            $preview[] = [
                'usuario' => $user,
                'nombre' => $name,
                'email' => $email,
                'estado' => $active ? 'Activo' : ($status === 'B' ? 'Inactivo' : 'Inactivo (estado no reconocido)'),
                'contrasena' => $filasPuente !== null
                    ? ($found ? 'Se conserva' : ($active ? 'Asignar al usuario después del alta' : 'No aplica'))
                    : ($hasPassword ? 'Disponible; se guardará como hash' : 'Vacía'),
                'accion' => $action,
            ];
        }
    } finally {
        $existing->close();
    }

    $stats['total'] = count($preview);
    return ['estadisticas' => $stats, 'usuarios' => $preview];
}

/**
 * Importa Usuarios de SQL Server a MySQL.
 * full actualiza las columnas sincronizadas de cuentas existentes y solo agrega nuevas activas;
 * insert_only agrega nuevas activas y omite existentes e inactivas.
 */
function sincronizarUsuariosSqlServer(mysqli $mysql, string $mode, ?array $filasPuente = null): array
{
    if (!in_array($mode, ['full', 'insert_only'], true)) {
        throw new InvalidArgumentException('Modo de sincronización no válido.');
    }

    $sourceRows = $filasPuente ?? obtenerUsuariosSqlServer();
    $existing = $mysql->prepare('SELECT id, rol FROM usuarios WHERE usuario = ? LIMIT 1');
    $upsert = $mysql->prepare(
        'INSERT INTO usuarios (usuario, contrasena, nombre_completo, email, area, rol, activo)
         VALUES (?, ?, ?, ?, ?, \'usuario\', ?)
         ON DUPLICATE KEY UPDATE contrasena = VALUES(contrasena), nombre_completo = VALUES(nombre_completo),
             email = VALUES(email), activo = VALUES(activo)'
    );
    $insert = $mysql->prepare(
        'INSERT INTO usuarios (usuario, contrasena, nombre_completo, email, area, rol, activo)
         VALUES (?, ?, ?, ?, ?, \'usuario\', ?)'
    );
    $updateWithoutPassword = $mysql->prepare(
        'UPDATE usuarios SET nombre_completo = ?, email = ?, activo = ? WHERE usuario = ?'
        . ($filasPuente !== null ? " AND rol = 'usuario'" : '')
    );
    if (!$existing || !$upsert || !$insert || !$updateWithoutPassword) {
        throw new RuntimeException('No se pudieron preparar las consultas de sincronización en MySQL.');
    }

    $stats = ['insertados' => 0, 'actualizados' => 0, 'omitidos' => 0, 'inactivos_omitidos' => 0, 'sin_contrasena' => 0];
    $mysql->begin_transaction();
    try {
        foreach ($sourceRows as $row) {
            $user = trim((string) ($row['id_usuario'] ?? ''));
            $plainPassword = (string) ($row['elpassword'] ?? '');
            if ($user === '') {
                $stats['sin_contrasena']++;
                continue;
            }

            $existing->bind_param('s', $user);
            $existing->execute();
            $found = $existing->get_result()->fetch_assoc();
            if ($filasPuente !== null && $found && $found['rol'] !== 'usuario') {
                $stats['omitidos']++;
                continue;
            }
            $active = strtoupper(trim((string) ($row['status'] ?? ''))) === 'A' ? 1 : 0;
            if ($mode === 'insert_only' && ($found || !$active)) {
                $stats['omitidos']++;
                if (!$found && !$active) $stats['inactivos_omitidos']++;
                continue;
            }
            if ($mode === 'full' && !$found && !$active) {
                $stats['inactivos_omitidos']++;
                continue;
            }

            if ($filasPuente !== null && !$found) {
                $plainPassword = bin2hex(random_bytes(32));
            }
            if ($plainPassword === '') {
                if ($filasPuente === null) $stats['sin_contrasena']++;
                if ($mode === 'full' && $found) {
                    $name = trim((string) ($row['nombre'] ?? ''));
                    $email = trim((string) ($row['email'] ?? ''));
                    $email = $email === '' ? null : $email;
                    $updateWithoutPassword->bind_param('ssis', $name, $email, $active, $user);
                    if (!$updateWithoutPassword->execute()) {
                        throw new RuntimeException('Falló una escritura de sincronización en MySQL.');
                    }
                    $stats['actualizados']++;
                }
                continue;
            }

            $password = normalizarContrasena($plainPassword);
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($hash)) {
                throw new RuntimeException('No se pudo generar un hash para una cuenta de origen.');
            }
            $name = trim((string) ($row['nombre'] ?? ''));
            $email = trim((string) ($row['email'] ?? ''));
            $email = $email === '' ? null : $email;
            $area = 'Sin asignar';
            if ($mode === 'full' && $filasPuente === null) {
                $upsert->bind_param('sssssi', $user, $hash, $name, $email, $area, $active);
                if (!$upsert->execute()) {
                    throw new RuntimeException('Falló una escritura de sincronización en MySQL.');
                }
                if ($found) $stats['actualizados']++;
                else $stats['insertados']++;
            } else {
                $insert->bind_param('sssssi', $user, $hash, $name, $email, $area, $active);
                if (!$insert->execute()) {
                    throw new RuntimeException('Falló una escritura de sincronización en MySQL.');
                }
                $stats['insertados']++;
            }
        }
        $mysql->commit();
    } catch (Throwable $e) {
        $mysql->rollback();
        throw $e;
    } finally {
        $existing->close();
        $upsert->close();
        $insert->close();
        $updateWithoutPassword->close();
    }
    return $stats;
}
