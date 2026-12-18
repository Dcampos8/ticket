<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/../shared/hostinger_admin.php';
require_once __DIR__ . '/../shared/hostinger_actividad.php';
require_once __DIR__ . '/../shared/hostinger_limpieza.php';

const HOSTINGER_DOMINIO_BUZONES = 'example.com';

function comprobarCorreo(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Falló una comprobación de buzones.');
    }
}

function consultarBuzonesHostinger($token, $plan, $busqueda, $pagina): array
{
    return ['data'=>[], 'meta'=>['total'=>0,'perPage'=>25]];
}

function consultarCorreoHostinger($token, $ruta, $parametros, $metodo, $datos = []): array
{
    $GLOBALS['solicitudes'][] = [$ruta, $metodo];
    if (($datos['local_part'] ?? '') === 'ocupado') {
        throw new RuntimeException('Conflicto',409);
    }
    return ['id'=>'test1','address'=>'ana@example.com'];
}

comprobarCorreo(fechaCorreoMexico('2026-12-18T19:44:11Z') === '18/12/2026 13:44:11');
comprobarCorreo(fechaCorreoMexico('2026-01-01T01:10:00.000Z') === '31/12/2025 19:10:00');
comprobarCorreo(fechaCorreoMexico('2026-12-18T13:44:11-06:00') === '18/12/2026 13:44:11');
comprobarCorreo(fechaCorreoMexico('') === '');
comprobarCorreo(rangoDiaCorreoMexico('2026-12-18') === [
    'from_date'=>'2026-12-18T06:00:00+00:00', 'to_date'=>'2026-12-19T05:59:59+00:00',
]);
comprobarCorreo(nombreLocalCorreo('ANA.Lopez') === 'ana.lopez');
foreach (['a..b', '../x', 'abc@otro.com', 'abc-', str_repeat('a',51)] as $invalido) {
    try {
        nombreLocalCorreo($invalido);
        throw new LogicException('Se aceptó un nombre inválido.');
    } catch (RuntimeException $e) {}
}
validarClaveCorreo('Abcd2345!');
try {
    validarClaveCorreo('debil');
    throw new LogicException('Se aceptó una contraseña inválida.');
} catch (RuntimeException $e) {}
$intentos = array_fill(0,5,['account'=>'ana@example.com','remoteIp'=>'192.0.2.1']);
comprobarCorreo(count(detectarIntentosCorreo($intentos)) === 1);
comprobarCorreo(detectarIntentosCorreo(array_slice($intentos,0,4)) === []);
comprobarCorreo(detalleEntrega(['relay_events'=>[['status'=>'failed','response'=>'rechazado']]]) === 'failed rechazado');
echo "Validaciones OK\n";

// Prueba opcional sobre una instancia temporal de MariaDB y tablas de sesión.
if (!getenv('TEST_MAIL_DB_PASSWORD')) {
    exit;
}
$db = new mysqli('127.0.0.1','root',getenv('TEST_MAIL_DB_PASSWORD'),'qa',43892);
foreach (['20261219_hostinger_administracion','20261207_hostinger_buzones_responsables','20261208_hostinger_buzones_alertas','20261208_hostinger_limpieza_automatica'] as $nombre) {
    $sql = file_get_contents(__DIR__ . '/../sql/migrations/' . $nombre . '.sql');
    foreach (explode(';',$sql) as $stmt) {
        if (trim($stmt)) {
            $db->query(str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$stmt));
        }
    }
}
$_SESSION['id'] = 3;
$datos = ['accion'=>'crear','local'=>'ana','clave'=>'Abcd2345!','responsable'=>'4','alias'=>'ventas','departamento'=>'QA','alertas'=>'1'];
gestionarCorreo($db,'','p',null,[],[4=>true],$datos);
comprobarCorreo($solicitudes === [['orders/p/mailboxes','POST'],['mailboxes/test1/aliases','POST']]);
comprobarCorreo($db->query('SELECT usuarios_json FROM hostinger_buzones_responsables')->fetch_row()[0] === '[4]');
$cuenta = ['id'=>'test1','address'=>'ana@example.com'];
$aliases = ['test1'=>['ventas@example.com'=>'a1']];
foreach ([['accion'=>'eliminar','confirmar'=>'otra@example.com'],['accion'=>'quitar_alias','alias'=>'ajeno@example.com']] as $fallo) {
    try {
        gestionarCorreo($db,'','p',$cuenta,$aliases,[],$fallo+['id'=>'test1']);
        throw new LogicException('Se aceptó un cambio inválido.');
    } catch (RuntimeException $e) {}
}
comprobarCorreo(count($solicitudes) === 2);
foreach ([['accion'=>'clave','clave'=>'Abcd2345!'],['accion'=>'quitar_alias','alias'=>'ventas@example.com'],['accion'=>'eliminar','confirmar'=>'ana@example.com']] as $orden) {
    gestionarCorreo($db,'','p',$cuenta,$aliases,[],$orden+['id'=>'test1']);
}
comprobarCorreo(array_slice($solicitudes,2) === [['mailboxes/test1/password','PATCH'],['aliases/a1','DELETE'],['mailboxes/test1','DELETE']]);
try {
    gestionarCorreo($db,'','p',null,[],[4=>true],['alias'=>'ocupado']+$datos);
    throw new LogicException('No se detectó la creación parcial.');
} catch (RuntimeException $e) {
    comprobarCorreo(str_contains($e->getMessage(),'Cuenta creada'));
}
$eventos = $db->query('SELECT * FROM hostinger_auditoria')->fetch_all(MYSQLI_ASSOC);
comprobarCorreo(count($eventos) === 5 && !str_contains(json_encode($eventos), $datos['clave']));
echo "Administración y migración OK\n";
