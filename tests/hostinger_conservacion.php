<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/../shared/hostinger_limpieza.php';

$ahora = new DateTimeImmutable('2024-03-02T04:30:00Z'); // 1 de marzo en Ciudad de México.
foreach ([1 => '2024-03-01', 2 => '2024-02-29', 3 => '2024-02-28', 31 => '2024-01-31'] as $dias => $fecha) {
    if (fechaCorteLimpiezaBuzon($dias, $ahora)->format('Y-m-d H:i:s') !== $fecha . ' 00:00:00') {
        throw new LogicException('Corte incorrecto para ' . $dias);
    }
}
foreach ([null, '', 0, -1, '2.5', '3651', [], true] as $invalido) {
    try {
        validarDiasConservacionBuzon($invalido);
        throw new LogicException('Se aceptó un periodo inválido.');
    } catch (RuntimeException $e) {}
}
if (validarDiasConservacionBuzon('3650') !== 3650 ||
    fechaCorteLimpiezaBuzon(ahora: $ahora) != fechaCorteLimpiezaBuzon(3, $ahora)) {
    throw new LogicException('Error en el límite o el periodo predeterminado.');
}
echo "Cortes y validación OK\n";
