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
    verificar($ruta === 'mailboxes/abc/folders/INBOX.Junk/messages/move');
    verificar($datos['targetFolder'] === 'INBOX');
    $GLOBALS['lotes'][] = $datos['uids'];
}

function registrarLimpieza($evento, $datos): void {}

verificar(normalizarRemitentePermitido(' @Example.com ') === 'example.com');
verificar(normalizarRemitentePermitido('Uno@Test.com') === 'uno@test.com');
foreach (['', '*', '*.example.com', 'https://example.com', 'a@@example.com'] as $invalido) {
    verificar(normalizarRemitentePermitido($invalido) === null);
}
verificar(recuperarSpamPermitido('token', 'abc', ['example.com' => true, 'uno@test.com' => true]) === 101);
verificar($lotes === [range(1, 100), [101]]);
echo "OK\n";
