<?php

declare(strict_types=1);

/**
 * Recalcula el IVA de las facturas de compra guardadas con IVA $0.
 *
 * Hasta el 2026-12-01 ninguna compra traía IVA (CompraService lo dejaba en 0),
 * así que el Libro de Compras y el crédito fiscal del F29 salían en cero. Las
 * compras nuevas ya lo calculan; este script corrige las antiguas con la misma
 * regla (CompraService::aplicarIva): 19 % del neto total de la factura,
 * repartido por línea con el redondeo en la última.
 *
 * Solo toca compras que cumplen TODO esto:
 *   - tipo FACTURA_COMPRA, estado BORRADOR o CONFIRMADA;
 *   - no eliminadas, anuladas ni reversadas;
 *   - neto mayor que 0, IVA 0 y total igual al neto (cabecera y cada línea);
 *   - la suma de los netos de las líneas igual al neto de la cabecera.
 * No cambia el stock, los costos ni el neto: solo el IVA y el total.
 *
 * Por defecto SOLO MUESTRA lo que haría. Para escribir hay que pasar --aplicar.
 * Cada compra se actualiza en su propia transacción y queda en Auditoría
 * (módulo compras, acción recalcular_iva) con los montos anteriores.
 *
 * Uso:
 *   php bin/recalcular-iva-compras.php                      # simulación, todas las empresas
 *   php bin/recalcular-iva-compras.php --empresa=12         # simulación, una empresa
 *   php bin/recalcular-iva-compras.php --desde=2026-01-01 --hasta=2026-11-30
 *   php bin/recalcular-iva-compras.php --empresa=12 --aplicar
 *
 * Ojo: supone que los costos se ingresaron NETOS, como pide el formulario.
 * Si alguien escribió costos con IVA incluido, esa compra quedaría inflada:
 * revise la lista de la simulación antes de aplicar.
 */

use Mypos\Services\AuditoriaService;
use Mypos\Services\CompraService;
use Mypos\Config\Database;
use Mypos\Support\Env;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Env::loadFile(dirname($root) . '/.env');
Env::loadFile($root . '/.env');
$zona = Env::get('APP_TIMEZONE', 'America/Santiago');
date_default_timezone_set(is_string($zona) && $zona !== '' ? $zona : 'America/Santiago');

$opciones = getopt('', ['aplicar', 'empresa:', 'desde:', 'hasta:', 'help']);
if (isset($opciones['help'])) {
    echo "Uso: php bin/recalcular-iva-compras.php [--empresa=ID] [--desde=AAAA-MM-DD] [--hasta=AAAA-MM-DD] [--aplicar]\n";
    exit(0);
}
$aplicar = isset($opciones['aplicar']);
$empresa = isset($opciones['empresa']) ? (int) $opciones['empresa'] : null;
foreach (['desde', 'hasta'] as $clave) {
    if (isset($opciones[$clave]) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $opciones[$clave])) {
        fwrite(STDERR, "--{$clave} debe tener el formato AAAA-MM-DD\n");
        exit(1);
    }
}

$db = Database::connection();
$sql = "SELECT c.id, c.empresa_id, c.sucursal_id, c.folio, c.fecha_documento, c.estado, c.subtotal, c.total
        FROM compras c
        WHERE c.tipo_documento = 'FACTURA_COMPRA'
          AND c.estado IN ('BORRADOR', 'CONFIRMADA')
          AND c.deleted_at IS NULL AND c.anulada_at IS NULL AND c.reversada_at IS NULL
          AND c.subtotal > 0 AND c.impuesto_total = 0 AND c.total = c.subtotal
          AND NOT EXISTS (
              SELECT 1 FROM compra_detalles d
              WHERE d.compra_id = c.id AND (d.iva <> 0 OR d.impuesto_total <> 0 OR d.total <> d.neto)
          )";
$parametros = [];
if ($empresa !== null) { $sql .= ' AND c.empresa_id = :empresa'; $parametros['empresa'] = $empresa; }
if (isset($opciones['desde'])) { $sql .= ' AND c.fecha_documento >= :desde'; $parametros['desde'] = $opciones['desde']; }
if (isset($opciones['hasta'])) { $sql .= ' AND c.fecha_documento <= :hasta'; $parametros['hasta'] = $opciones['hasta']; }
$sql .= ' ORDER BY c.empresa_id, c.fecha_documento, c.id';

$consulta = $db->prepare($sql);
$consulta->execute($parametros);
$compras = $consulta->fetchAll(PDO::FETCH_ASSOC);

$detalles = $db->prepare('SELECT id, neto FROM compra_detalles WHERE compra_id = :compra ORDER BY linea, id');
$actualizarDetalle = $db->prepare('UPDATE compra_detalles SET iva = :iva, impuesto_total = :iva2, total = :total WHERE id = :id');
// La condición repetida evita pisar una compra que cambió entre la lectura y la escritura.
$actualizarCompra = $db->prepare(
    'UPDATE compras SET impuesto_total = :iva, total = :total, updated_at = CURRENT_TIMESTAMP
     WHERE id = :id AND impuesto_total = 0 AND total = subtotal'
);

echo ($aplicar ? 'APLICANDO' : 'SIMULACION (nada se escribe; use --aplicar)') . PHP_EOL;
printf("%-8s %-8s %-11s %-12s %-10s %12s %10s %12s  %s\n", 'empresa', 'compra', 'fecha', 'folio', 'estado', 'neto', 'iva', 'total', 'resultado');

$resumen = ['revisadas' => count($compras), 'actualizadas' => 0, 'omitidas' => 0, 'errores' => 0, 'iva_total' => 0];
$porMes = [];

foreach ($compras as $compra) {
    $id = (int) $compra['id'];
    $detalles->execute(['compra' => $id]);
    $lineas = $detalles->fetchAll(PDO::FETCH_ASSOC);
    $items = array_map(
        static fn (array $l): array => ['id' => (int) $l['id'], 'neto' => (int) $l['neto'], 'iva' => 0, 'total' => (int) $l['neto'], 'monto_explicito' => false],
        $lineas,
    );
    $neto = array_sum(array_column($items, 'neto'));

    $resultado = 'ok';
    if ($items === [] || $neto !== (int) $compra['subtotal']) {
        $resultado = 'OMITIDA: el neto de las lineas no cuadra con la cabecera';
        $resumen['omitidas']++;
        $iva = 0;
    } else {
        $items = CompraService::aplicarIva($items, 'FACTURA_COMPRA');
        $iva = array_sum(array_column($items, 'iva'));
        if ($aplicar) {
            try {
                $db->beginTransaction();
                foreach ($items as $item) {
                    $actualizarDetalle->execute(['iva' => $item['iva'], 'iva2' => $item['iva'], 'total' => $item['total'], 'id' => $item['id']]);
                }
                $actualizarCompra->execute(['iva' => $iva, 'total' => $neto + $iva, 'id' => $id]);
                if ($actualizarCompra->rowCount() !== 1) {
                    throw new RuntimeException('la compra cambio mientras se recalculaba');
                }
                AuditoriaService::registrarEvento([
                    'empresa_id' => (int) $compra['empresa_id'],
                    'sucursal_id' => (int) $compra['sucursal_id'],
                    'modulo' => 'compras',
                    'accion' => 'recalcular_iva',
                    'entidad' => 'compras',
                    'entidad_id' => $id,
                    'descripcion' => 'IVA recalculado (bin/recalcular-iva-compras.php)',
                    'datos_anteriores' => ['impuesto_total' => 0, 'total' => (int) $compra['total']],
                    'datos_nuevos' => ['impuesto_total' => $iva, 'total' => $neto + $iva],
                    'ip' => 'cli',
                    'user_agent' => 'bin/recalcular-iva-compras.php',
                ], $db);
                $db->commit();
                $resultado = 'actualizada';
            } catch (Throwable $e) {
                if ($db->inTransaction()) { $db->rollBack(); }
                $resultado = 'ERROR: ' . $e->getMessage();
                $resumen['errores']++;
                $iva = 0;
            }
        }
        if (!str_starts_with($resultado, 'ERROR')) {
            $resumen['actualizadas'] += $aplicar ? 1 : 0;
            $resumen['iva_total'] += $iva;
            if ($compra['estado'] === 'CONFIRMADA' && $compra['fecha_documento'] !== null) {
                $mes = (int) $compra['empresa_id'] . ' ' . substr((string) $compra['fecha_documento'], 0, 7);
                $porMes[$mes] = ($porMes[$mes] ?? 0) + $iva;
            }
        }
    }

    printf("%-8d %-8d %-11s %-12s %-10s %12d %10d %12d  %s\n",
        (int) $compra['empresa_id'], $id, (string) ($compra['fecha_documento'] ?? '-'), mb_substr((string) ($compra['folio'] ?? '-'), 0, 12),
        $compra['estado'], $neto, $iva, $neto + $iva, $resultado);
}

echo PHP_EOL . 'Credito fiscal que se agrega al F29 (solo CONFIRMADAS), por empresa y mes:' . PHP_EOL;
foreach ($porMes as $clave => $monto) {
    [$idEmpresa, $mes] = explode(' ', $clave);
    printf("  empresa %-6s %s  %12d\n", $idEmpresa, $mes, $monto);
}
if ($porMes === []) { echo "  (ninguno)\n"; }

echo PHP_EOL . json_encode(['modo' => $aplicar ? 'aplicar' : 'simulacion'] + $resumen, JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit($resumen['errores'] > 0 ? 2 : 0);
