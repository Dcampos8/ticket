<?php
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/../shared/hostinger_lista_blanca.php';

function verificar(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Falló la prueba de lista blanca.');
    }
}

function recorrerPaginasAgenticMail($token, $ruta): Generator
{
    if ($ruta === 'mailboxes/abc/folders') {
        yield ['path' => 'INBOX'];
        yield ['path' => 'Trash', 'specialUse' => '\\Trash'];
        yield ['path' => 'INBOX.Junk', 'specialUse' => '\\Junk'];
        return;
    }
    if ($ruta === 'mailboxes/abc/folders/INBOX/messages/search') {
        yield ['uid'=>210, 'from'=>['address'=>'bloquear@otro.com']];
        yield ['uid'=>211, 'from'=>['address'=>'permitir@otro.com']];
        yield ['uid'=>212, 'from'=>['address'=>'a@sub.otro.com']];
        return;
    }
    verificar($ruta === 'mailboxes/abc/folders/INBOX.Junk/messages');
    foreach (['a@sub.example.com', 'a@fakeexample.com', 'otro@test.com', null, 'falso'] as $i => $correo) {
        yield ['uid' => 300 + $i, 'from' => ['address' => $correo]];
    }
    foreach (range(1, 100) as $uid) {
        yield ['uid' => $uid, 'from' => ['address' => 'A@EXAMPLE.COM']];
    }
    yield ['uid' => 101, 'from' => ['address' => 'Uno@test.com']];
    $GLOBALS['terminado'] = true;
}

function consultarAgenticMail($token, $ruta, $query, $datos): void
{
    verificar(!empty($GLOBALS['terminado']));
    if ($ruta === 'mailboxes/abc/folders/INBOX/messages/move') {
        verificar($datos['targetFolder'] === 'INBOX.Junk' && $datos['uids'] === [210]);
        return;
    }
    verificar($ruta === 'mailboxes/abc/folders/INBOX.Junk/messages/move');
    verificar($datos['targetFolder'] === 'INBOX');
    $GLOBALS['lotes'][] = $datos['uids'];
}

function registrarLimpieza($evento, $datos): void {}

verificar(normalizarRemitentePermitido(' @Example.com ') === 'example.com');
verificar(estadoRemitenteSpam('A@example.com', [], ['a@example.com'=>true]) === 'En lista negra');
verificar(estadoRemitenteSpam('b@example.com', [], ['a@example.com'=>true]) === '');
verificar(estadoRemitenteSpam('b@example.com', [], ['example.com'=>true]) === 'En lista negra');
verificar(estadoRemitenteSpam('b@example.com', ['example.com'=>true], ['b@example.com'=>true]) === 'En lista blanca');
verificar(estadoRemitenteSpam('example.com', [], []) === 'Sin dirección válida');
verificar(normalizarRemitentePermitido('Uno@Test.com') === 'uno@test.com');
foreach (['', '*', '*.example.com', 'https://example.com', 'a@@example.com'] as $invalido) {
    verificar(normalizarRemitentePermitido($invalido) === null);
}
verificar(recuperarSpamPermitido('token', 'abc', ['example.com' => true, 'uno@test.com' => true]) === 101);
verificar($lotes === [range(1, 100), [101]]);
$registro = [];
recuperarSpamPermitido('token', 'abc', ['permitir@otro.com'=>true], ['otro.com'=>true],
    static function ($destino, $cantidad) use (&$registro) { $registro[$destino] = $cantidad; });
verificar($registro === ['Spam'=>1]);
verificar(ordenarTurnoListaBlanca(['c', 'a', 'b'], 'b') === ['b', 'c', 'a']);
verificar(ordenarTurnoListaBlanca(['c', 'a'], 'b') === ['c', 'a']);
$archivo = tempnam(sys_get_temp_dir(), 'lista-');
file_put_contents($archivo, '{}');
try {
    $limite = static function (array &$avance): int {
        $avance['siguiente'] = 'b';
        throw new RuntimeException('Límite', 429);
    };
    verificar(ejecutarTurnoListaBlanca($archivo, $limite) === 1);
    $estado = json_decode(file_get_contents($archivo), true);
    verificar($estado['siguiente'] === 'b' && $estado['pausa'] === 60);
    verificar(ejecutarTurnoListaBlanca($archivo, $limite) === 0);
    $estado['hasta'] = 0;
    file_put_contents($archivo, json_encode($estado));
    verificar(ejecutarTurnoListaBlanca($archivo, $limite) === 1);
    verificar(json_decode(file_get_contents($archivo), true)['pausa'] === 120);
} finally {
    unlink($archivo);
}
echo "OK\n";
