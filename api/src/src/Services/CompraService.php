<?php

declare(strict_types=1);

namespace Mypos\Services;

use DateTimeImmutable;
use Mypos\Config\Database;
use Mypos\Core\HttpException;
use Mypos\Repositories\CompraRepository;
use Mypos\Repositories\LoteRepository;
use Mypos\Repositories\ProductoRepository;
use Mypos\Repositories\ProveedorRepository;
use Mypos\Repositories\StockRepository;
use Mypos\Support\PrecioCalculator;
use Throwable;

final class CompraService
{
    /** Compra sin factura ni boleta (feria, mayorista sin documento, particular). */
    public const TIPO_SIN_RESPALDO = 'SIN_RESPALDO';
    private const TIPOS = ['FACTURA_COMPRA', 'GUIA_DESPACHO_COMPRA', 'BOLETA_COMPRA', self::TIPO_SIN_RESPALDO];
    private const ESTADOS = ['BORRADOR', 'CONFIRMADA', 'ANULADA'];
    private const TASA_IVA = 0.19;
    private const CRITERIOS_FLETE = ['VALOR', 'CANTIDAD'];

    private CompraRepository $repository;

    public function __construct(?CompraRepository $repository = null)
    {
        $this->repository = $repository ?? new CompraRepository(Database::connection());
    }

    public function crear(int $userId, array $payload): array
    {
        $empresaId = $this->positiveInt($payload, 'empresa_id');
        $sucursalId = $this->positiveInt($payload, 'sucursal_id');
        $estado = strtoupper((string) ($payload['estado'] ?? 'BORRADOR'));
        $items = self::aplicarIva(
            $this->prepareItems($empresaId, $payload['items'] ?? []),
            strtoupper((string) ($payload['tipo_documento'] ?? '')),
        );
        [$flete, $criterioFlete] = $this->fleteDesdePayload($payload);
        $items = self::prorratearFlete($items, $flete, $criterioFlete);

        $this->validateHeader($empresaId, $sucursalId, $payload, $estado);
        $totals = $this->totals($items);
        $connection = $this->repository->connection();

        try {
            $connection->beginTransaction();
            $purchaseId = $this->repository->insertPurchase([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'proveedor_id' => $payload['proveedor_id'] ?? null,
                'usuario_id' => $userId,
                'tipo_documento' => strtoupper((string) $payload['tipo_documento']),
                'folio' => $payload['folio'] ?? null,
                'fecha_documento' => $this->dateOrNull($payload['fecha_documento'] ?? null),
                'fecha_ingreso' => $this->dateOrNull($payload['fecha_ingreso'] ?? null),
                'estado' => $estado,
                'subtotal' => $totals['neto'],
                'impuesto_total' => $totals['iva'],
                'total' => $totals['total'],
                'observacion' => $payload['observacion'] ?? null,
                'flete_monto' => $flete,
                'flete_criterio' => $criterioFlete,
            ]);

            foreach ($items as $index => $item) {
                $this->repository->insertDetail($this->detailPayload($empresaId, $purchaseId, $index + 1, $item));
            }

            $propuestas = [];
            if ($estado === 'CONFIRMADA') {
                $this->sumarStock($purchaseId, $empresaId, $sucursalId, $userId, $items, $connection);
                $this->registrarPreciosObservados($purchaseId, $empresaId, $payload['proveedor_id'] ?? null, $items, $connection);
                // Igual que al confirmar un borrador: el costo del producto pasa a ser el costo real.
                $propuestas = $this->calcularPropuestasMargen($empresaId, $items, $connection);
            }

            AuditoriaService::registrarEvento([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'usuario_id' => $userId,
                'modulo' => 'compras',
                'accion' => 'crear',
                'entidad' => 'compras',
                'entidad_id' => $purchaseId,
                'descripcion' => 'Compra registrada',
                'datos_nuevos' => [
                    'estado' => $estado,
                    'tipo_documento' => strtoupper((string) $payload['tipo_documento']),
                    'proveedor_id' => $payload['proveedor_id'] ?? null,
                    'total' => $totals['total'],
                    'items' => count($items),
                    'stock_movido' => $estado === 'CONFIRMADA',
                    'flete_monto' => $flete,
                    'flete_criterio' => $criterioFlete,
                ],
            ], $connection);

            $connection->commit();

            return ['compra_id' => $purchaseId, 'estado' => $estado, 'total' => $totals['total'], 'flete_monto' => $flete, 'propuestas_precio' => $propuestas];
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    public function listar(int $empresaId, array $filters): array
    {
        if ($empresaId <= 0) {
            throw new HttpException('empresa_id obligatorio', 422);
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min((int) ($filters['per_page'] ?? 20), 500));
        $total = $this->repository->countList($empresaId, $filters);

        return [
            'compras' => $this->repository->list($empresaId, $filters, $perPage, ($page - 1) * $perPage),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => (int) ceil($total / $perPage),
        ];
    }

    /**
     * Eliminacion logica de una compra. Si $revertirStock es true y la compra
     * esta CONFIRMADA, primero se reversa el stock con el flujo estandar de
     * AnulacionService; si es false, el stock queda tal como esta.
     */
    public function eliminar(int $userId, int $id, int $empresaId, bool $revertirStock, ?string $motivo): array
    {
        $purchase = $this->repository->findForUpdate($empresaId, $id);

        if ($purchase === null || $purchase['deleted_at'] !== null) {
            throw new HttpException('Compra no encontrada', 404);
        }

        $stockReversed = false;
        if ($revertirStock && (string) $purchase['estado'] === 'CONFIRMADA') {
            $this->reversarCompra($userId, $id, [
                'empresa_id' => $empresaId,
                'motivo' => $motivo ?? 'Eliminacion de compra con reversa de stock',
            ]);
            $stockReversed = true;
        }

        $this->repository->markDeleted($empresaId, $id);
        AuditoriaService::registrarEvento([
            'empresa_id' => $empresaId,
            'sucursal_id' => (int) $purchase['sucursal_id'],
            'usuario_id' => $userId,
            'modulo' => 'compras',
            'accion' => 'eliminar',
            'entidad' => 'compras',
            'entidad_id' => $id,
            'descripcion' => $stockReversed
                ? 'Compra eliminada con reversa de stock'
                : 'Compra eliminada conservando stock',
            'datos_anteriores' => ['estado' => (string) $purchase['estado']],
            'datos_nuevos' => ['deleted' => true, 'stock_reversado' => $stockReversed, 'motivo' => $motivo],
        ], $this->repository->connection());

        return ['compra_id' => $id, 'eliminada' => true, 'stock_reversado' => $stockReversed];
    }

    public function detalle(int $empresaId, int $id): array
    {
        $purchase = $this->repository->find($empresaId, $id);

        if ($purchase === null) {
            throw new HttpException('Compra no encontrada', 404);
        }

        return ['compra' => $purchase, 'detalles' => $this->repository->details($empresaId, $id)];
    }

    public function confirmar(int $userId, int $id, int $empresaId): array
    {
        $connection = $this->repository->connection();

        try {
            $connection->beginTransaction();
            $purchase = $this->repository->findForUpdate($empresaId, $id);

            if ($purchase === null) {
                throw new HttpException('Compra no encontrada', 404);
            }

            if ($purchase['estado'] !== 'BORRADOR') {
                throw new HttpException('La compra no está en estado BORRADOR', 422);
            }

            $details = $this->repository->details($empresaId, $id);
            $this->repository->markConfirmed($empresaId, $id);
            $this->sumarStock($id, $empresaId, (int) $purchase['sucursal_id'], $userId, $details, $connection);
            $this->registrarPreciosObservados($id, $empresaId, $purchase['proveedor_id'] ?? null, $details, $connection);
            $propuestas = $this->calcularPropuestasMargen($empresaId, $details, $connection);
            AuditoriaService::registrarEvento([
                'empresa_id' => $empresaId,
                'sucursal_id' => (int) $purchase['sucursal_id'],
                'usuario_id' => $userId,
                'modulo' => 'compras',
                'accion' => 'confirmar',
                'entidad' => 'compras',
                'entidad_id' => $id,
                'descripcion' => 'Compra confirmada',
                'datos_anteriores' => ['estado' => (string) $purchase['estado']],
                'datos_nuevos' => ['estado' => 'CONFIRMADA', 'items' => count($details)],
            ], $connection);
            $connection->commit();

            return ['compra_id' => $id, 'estado' => 'CONFIRMADA', 'propuestas_precio' => $propuestas];
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }

    public function anular(int $id, int $empresaId, ?string $reason): array
    {
        $purchase = $this->repository->findForUpdate($empresaId, $id);

        if ($purchase === null) {
            throw new HttpException('Compra no encontrada', 404);
        }

        if ($purchase['estado'] === 'CONFIRMADA') {
            throw new HttpException('La anulación de compras confirmadas se implementará con reversa de stock en una fase posterior', 422);
        }

        if ($purchase['estado'] !== 'BORRADOR') {
            throw new HttpException('La compra no puede ser anulada', 422);
        }

        $this->repository->markCancelled($empresaId, $id, $reason);
        AuditoriaService::registrarEvento([
            'empresa_id' => $empresaId,
            'sucursal_id' => (int) $purchase['sucursal_id'],
            'modulo' => 'compras',
            'accion' => 'anular',
            'entidad' => 'compras',
            'entidad_id' => $id,
            'descripcion' => 'Compra borrador anulada',
            'datos_anteriores' => ['estado' => (string) $purchase['estado']],
            'datos_nuevos' => ['estado' => 'ANULADA', 'motivo' => $reason],
        ], $this->repository->connection());

        return ['compra_id' => $id, 'estado' => 'ANULADA'];
    }

    public function reversarCompra(int $userId, int $id, array $payload): array
    {
        return (new AnulacionService())->reversarCompra($userId, $id, $payload);
    }

    private function validateHeader(int $empresaId, int $sucursalId, array $payload, string $estado): void
    {
        if (!$this->repository->sucursalExists($empresaId, $sucursalId)) {
            throw new HttpException('Sucursal no encontrada', 422);
        }

        if (!$this->repository->proveedorExists($empresaId, isset($payload['proveedor_id']) ? (int) $payload['proveedor_id'] : null)) {
            throw new HttpException('Proveedor no encontrado', 422);
        }

        if (!in_array(strtoupper((string) ($payload['tipo_documento'] ?? '')), self::TIPOS, true)) {
            throw new HttpException('Tipo de documento inválido', 422);
        }

        if (!in_array($estado, self::ESTADOS, true) || $estado === 'ANULADA') {
            throw new HttpException('Estado inválido', 422);
        }
    }

    private function prepareItems(int $empresaId, mixed $items): array
    {
        if (!is_array($items) || $items === []) {
            throw new HttpException('La compra debe incluir items', 422);
        }

        $prepared = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new HttpException('Item inválido', 422);
            }

            $productId = $this->positiveInt($item, 'producto_id');
            $product = $this->repository->product($empresaId, $productId);

            if ($product === null) {
                throw new HttpException('Producto no existe', 422);
            }

            $quantity = $this->quantity($item['cantidad'] ?? null);
            $cost = $this->nonNegativeInt($item, 'costo_unitario');
            $net = isset($item['neto']) ? $this->nonNegativeInt($item, 'neto') : (int) round($quantity * $cost);
            $ivaExplicito = isset($item['iva']);
            $iva = $ivaExplicito ? $this->nonNegativeInt($item, 'iva') : 0;
            $totalExplicito = isset($item['total']);
            $total = $totalExplicito ? $this->nonNegativeInt($item, 'total') : $net + $iva;

            $prepared[] = [
                'producto_id' => $productId,
                'codigo_producto' => $product['codigo'] ?? $product['sku'] ?? null,
                'codigo_barra_usado' => isset($item['codigo_barra_usado']) && trim((string) $item['codigo_barra_usado']) !== ''
                    ? trim((string) $item['codigo_barra_usado']) : null,
                'nombre_producto' => $product['nombre'],
                'controla_stock' => (int) $product['controla_stock'],
                'cantidad' => $this->formatQuantity($quantity),
                'costo_unitario' => $cost,
                'neto' => $net,
                'iva' => $iva,
                'total' => $total,
                'monto_explicito' => $ivaExplicito || $totalExplicito,
                'numero_lote'       => isset($item['numero_lote']) && trim((string) $item['numero_lote']) !== ''
                    ? trim((string) $item['numero_lote']) : null,
                'fecha_vencimiento' => $item['fecha_vencimiento'] ?? null,
                'fecha_fabricacion' => $item['fecha_fabricacion'] ?? null,
            ];
        }

        return $prepared;
    }

    /**
     * IVA de una factura de compra: 19 % del neto total, repartido por línea
     * (el redondeo va a la última, para que la suma coincida con la factura).
     * Antes ninguna compra traía IVA y quedaba en $0: el Libro de Compras y el
     * crédito fiscal del F29 salían en cero.
     *
     * Solo FACTURA_COMPRA: la guía de despacho no da crédito fiscal (lo da la
     * factura que la ampara) y en la boleta el IVA no se recupera. Si quien
     * llama ya indica el IVA o el total de alguna línea, se respetan sus montos.
     *
     * SIN_RESPALDO nunca lleva IVA, aunque venga indicado: sin documento no hay
     * crédito fiscal y el costo es lo que se pagó.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function aplicarIva(array $items, string $tipoDocumento): array
    {
        if ($tipoDocumento === self::TIPO_SIN_RESPALDO) {
            foreach ($items as $indice => $item) {
                $neto = is_numeric($item['neto'] ?? null) ? (int) $item['neto'] : 0;
                $items[$indice]['iva'] = 0;
                $items[$indice]['total'] = $neto;
            }

            return $items;
        }
        $explicitos = array_filter($items, static fn (array $item): bool => !empty($item['monto_explicito']));
        if ($tipoDocumento !== 'FACTURA_COMPRA' || $explicitos !== [] || $items === []) {
            return $items;
        }

        $ivaTotal = (int) round(array_sum(array_column($items, 'neto')) * self::TASA_IVA);
        $asignado = 0;
        $ultima = count($items) - 1;
        foreach ($items as $indice => $item) {
            $neto = is_numeric($item['neto'] ?? null) ? (int) $item['neto'] : 0;
            $iva = $indice === $ultima
                ? max(0, $ivaTotal - $asignado)
                : (int) round($neto * self::TASA_IVA);
            $asignado += $iva;
            $items[$indice]['iva'] = $iva;
            $items[$indice]['total'] = $neto + $iva;
        }

        return $items;
    }

    private function sumarStock(int $purchaseId, int $empresaId, int $sucursalId, int $userId, array $items, $connection): void
    {
        $stockService = new StockService(new StockRepository($connection));

        foreach ($items as $item) {
            if ((int) ($item['controla_stock'] ?? 1) !== 1) {
                continue;
            }

            // Si el item trae numero_lote O fecha de vencimiento, registrar via
            // LoteService (que internamente llama a StockService y actualiza
            // stock_lotes_ubicacion). Cuando el OCR detecta vencimiento pero no
            // hay número de lote impreso, se sintetiza un lote por fecha
            // ("VTO-AAAA-MM-DD") para no perder la trazabilidad de vencimiento.
            $numeroLote = $item['numero_lote'] ?? null;
            $fechaVenc  = $item['fecha_vencimiento'] ?? null;
            if ($numeroLote === null && $fechaVenc !== null) {
                $numeroLote = 'VTO-' . $fechaVenc;
            }
            if ($numeroLote !== null) {
                $loteService = new LoteService(
                    new \Mypos\Repositories\LoteRepository($connection)
                );
                $loteService->registrarEntradaLote($userId, [
                    'empresa_id'        => $empresaId,
                    'sucursal_id'       => $sucursalId,
                    'producto_id'       => (int) $item['producto_id'],
                    'numero_lote'       => $numeroLote,
                    'fecha_vencimiento' => $fechaVenc,
                    'fecha_fabricacion' => $item['fecha_fabricacion'] ?? null,
                    'cantidad'          => $item['cantidad'],
                    'costo_unitario'    => self::costoReal($item),
                    'compra_id'         => $purchaseId,
                    'referencia_tipo'   => 'COMPRA',
                    'referencia_id'     => $purchaseId,
                    'observacion'       => 'Compra #' . $purchaseId,
                ], $connection);
            } else {
                $stockService->sumarPorCompra([
                    'empresa_id' => $empresaId,
                    'sucursal_id' => $sucursalId,
                    'producto_id' => (int) $item['producto_id'],
                    'usuario_id' => $userId,
                    'tipo' => 'COMPRA',
                    'referencia_tipo' => 'COMPRA',
                    'referencia_id' => $purchaseId,
                    'cantidad' => $item['cantidad'],
                    'costo_unitario' => self::costoReal($item),
                    'observacion' => 'Compra #' . $purchaseId,
                ], $connection);
            }
        }
    }

    public function actualizarPreciosVenta(int $userId, int $id, int $empresaId, array $actualizaciones): array
    {
        $purchase = $this->repository->findForUpdate($empresaId, $id);

        if ($purchase === null) {
            throw new HttpException('Compra no encontrada', 404);
        }

        if ($purchase['estado'] !== 'CONFIRMADA') {
            throw new HttpException('La compra debe estar en estado CONFIRMADA', 422);
        }

        $productoRepo = new ProductoRepository(Database::connection());
        $updated = 0;

        foreach ($actualizaciones as $item) {
            $productoId = (int) ($item['producto_id'] ?? 0);
            $precioVenta = (int) ($item['precio_venta'] ?? 0);

            if ($productoId <= 0 || $precioVenta <= 0) {
                continue;
            }

            $productoRepo->actualizarPrecioVenta($empresaId, $productoId, $precioVenta);
            $updated++;
        }

        AuditoriaService::registrarEvento([
            'empresa_id' => $empresaId,
            'usuario_id' => $userId,
            'modulo' => 'compras',
            'accion' => 'actualizar_precios',
            'entidad' => 'compras',
            'entidad_id' => $id,
            'descripcion' => "Precios de venta actualizados tras compra #{$id}",
            'datos_nuevos' => ['precios_actualizados' => $updated],
        ], $this->repository->connection());

        return ['actualizaciones' => $updated];
    }

    private function calcularPropuestasMargen(int $empresaId, array $details, $connection): array
    {
        $productoRepo = new ProductoRepository($connection);
        $propuestas = [];

        foreach ($details as $item) {
            $productoId = (int) ($item['producto_id'] ?? 0);
            $costoNuevo = self::costoReal($item);

            if ($productoId <= 0 || $costoNuevo <= 0) {
                continue;
            }

            try {
                $producto = $productoRepo->findParaMargen($empresaId, $productoId);
            } catch (Throwable $exception) {
                error_log('[Compras] No se pudo calcular propuesta de margen: ' . $exception->getMessage());
                $producto = null;
            }

            $productoRepo->actualizarCostoActual($empresaId, $productoId, $costoNuevo);

            if ($producto === null || $producto['margen_ganancia'] === null || $producto['margen_ganancia'] === '') {
                continue;
            }

            $costoAnterior = (int) $producto['costo_actual'];
            if ($costoNuevo === $costoAnterior) {
                continue;
            }

            $margen = (float) $producto['margen_ganancia'];
            $tipoMargen = PrecioCalculator::normalizarTipo($producto['tipo_margen'] ?? null);
            $propuestas[] = [
                'producto_id'         => $productoId,
                'nombre'              => $producto['nombre'],
                'margen_ganancia'     => $margen,
                'tipo_margen'         => $tipoMargen,
                'costo_anterior'      => $costoAnterior,
                'costo_nuevo'         => $costoNuevo,
                'precio_venta_actual' => (int) $producto['precio_venta'],
                'precio_venta_sugerido' => PrecioCalculator::sugerido($costoNuevo, $margen, $tipoMargen),
            ];
        }

        return $propuestas;
    }

    private function registrarPreciosObservados(int $purchaseId, int $empresaId, mixed $proveedorId, array $items, $connection): void
    {
        $providerId = (int) ($proveedorId ?? 0);

        if ($providerId <= 0) {
            return;
        }

        $service = new ProveedorService(new ProveedorRepository($connection));

        foreach ($items as $item) {
            $service->registrarPrecioObservadoCompra($empresaId, $providerId, $purchaseId, $item);
        }
    }

    private function detailPayload(int $empresaId, int $purchaseId, int $line, array $item): array
    {
        return [
            'empresa_id' => $empresaId,
            'compra_id' => $purchaseId,
            'producto_id' => $item['producto_id'],
            'linea' => $line,
            'codigo_producto' => $item['codigo_producto'],
            'codigo_barra_usado' => $item['codigo_barra_usado'],
            'nombre_producto' => $item['nombre_producto'],
            'cantidad' => $item['cantidad'],
            'costo_unitario' => $item['costo_unitario'],
            'neto' => $item['neto'],
            'iva' => $item['iva'],
            'impuesto_total' => $item['iva'],
            'total' => $item['total'],
            'numero_lote' => $item['numero_lote'] ?? null,
            'fecha_vencimiento' => $item['fecha_vencimiento'] ?? null,
            'fecha_fabricacion' => $item['fecha_fabricacion'] ?? null,
            'flete_asignado' => (int) ($item['flete_asignado'] ?? 0),
            'costo_real_unitario' => self::costoReal($item),
        ];
    }

    /**
     * Reparte el flete de la compra entre sus líneas y calcula el costo real por unidad.
     *
     * VALOR reparte en proporción al neto de cada línea (lo usual: el producto caro carga
     * más flete); CANTIDAD, en proporción a las unidades. Si no hay base para repartir por
     * valor (todo a costo 0), se reparte por cantidad. El redondeo va a la última línea con
     * base, para que la suma asignada sea exactamente el flete. La factura no cambia.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function prorratearFlete(array $items, int $flete, string $criterio): array
    {
        $base = static function (array $item, string $criterio): float {
            $valor = $criterio === 'CANTIDAD' ? ($item['cantidad'] ?? 0) : ($item['neto'] ?? 0);
            return is_numeric($valor) ? max(0.0, (float) $valor) : 0.0;
        };
        if ($criterio === 'VALOR' && array_sum(array_map(static fn (array $i): float => $base($i, 'VALOR'), $items)) <= 0) {
            $criterio = 'CANTIDAD';
        }
        $bases = array_map(static fn (array $i): float => $base($i, $criterio), $items);
        $totalBase = array_sum($bases);

        $ultimaConBase = null;
        foreach ($bases as $indice => $valor) {
            if ($valor > 0) {
                $ultimaConBase = $indice;
            }
        }

        $asignado = 0;
        foreach ($items as $indice => $item) {
            $parte = 0;
            if ($flete > 0 && $totalBase > 0 && $bases[$indice] > 0) {
                $parte = $indice === $ultimaConBase
                    ? $flete - $asignado
                    : (int) round($flete * $bases[$indice] / $totalBase);
            }
            $asignado += $parte;
            $cantidad = is_numeric($item['cantidad'] ?? null) ? (float) $item['cantidad'] : 0.0;
            $costo = is_numeric($item['costo_unitario'] ?? null) ? (int) $item['costo_unitario'] : 0;
            $items[$indice]['flete_asignado'] = $parte;
            $items[$indice]['costo_real_unitario'] = $cantidad > 0
                ? (int) round($costo + $parte / $cantidad)
                : $costo;
        }

        return $items;
    }

    /**
     * Costo por unidad que entra al inventario: el de la factura más su parte del flete.
     *
     * @param array<string, mixed> $item
     */
    private static function costoReal(array $item): int
    {
        $real = is_numeric($item['costo_real_unitario'] ?? null) ? (int) $item['costo_real_unitario'] : 0;
        if ($real > 0) {
            return $real;
        }

        return is_numeric($item['costo_unitario'] ?? null) ? (int) $item['costo_unitario'] : 0;
    }

    /**
     * Flete neto en pesos y criterio de reparto desde el payload. Sin la migración 102 se
     * acepta flete 0 (compras de siempre) y se rechaza un flete mayor, en vez de perderlo.
     *
     * @param array<string, mixed> $payload
     * @return array{0: int, 1: string}
     */
    private function fleteDesdePayload(array $payload): array
    {
        $flete = 0;
        if (isset($payload['flete_monto']) && $payload['flete_monto'] !== '' && $payload['flete_monto'] !== null) {
            $flete = $this->nonNegativeInt($payload, 'flete_monto');
        }
        $criterio = strtoupper(is_string($payload['flete_criterio'] ?? null) ? $payload['flete_criterio'] : 'VALOR');
        if (!in_array($criterio, self::CRITERIOS_FLETE, true)) {
            throw new HttpException('Criterio de flete inválido: use VALOR o CANTIDAD', 422);
        }
        if ($flete > 0 && !$this->repository->fleteDisponible()) {
            throw new HttpException('Para registrar flete en la compra falta aplicar la migración 102_compras_flete.', 503);
        }

        return [$flete, $criterio];
    }

    private function totals(array $items): array
    {
        return [
            'neto' => array_sum(array_column($items, 'neto')),
            'iva' => array_sum(array_column($items, 'iva')),
            'total' => array_sum(array_column($items, 'total')),
        ];
    }

    private function positiveInt(array $data, string $field): int
    {
        $value = (int) ($data[$field] ?? 0);

        if ($value <= 0) {
            throw new HttpException('Error de validación', 422, [$field => ["El campo {$field} es obligatorio"]]);
        }

        return $value;
    }

    private function nonNegativeInt(array $data, string $field): int
    {
        if (!isset($data[$field]) || !is_numeric($data[$field]) || (int) $data[$field] < 0) {
            throw new HttpException('Error de validación', 422, [$field => ["El campo {$field} debe ser >= 0"]]);
        }

        return (int) $data[$field];
    }

    private function quantity(mixed $value): float
    {
        if (!is_numeric($value) || (float) $value <= 0) {
            throw new HttpException('La cantidad debe ser mayor a 0', 422);
        }

        return round((float) $value, 3);
    }

    private function formatQuantity(float $value): string
    {
        return number_format($value, 3, '.', '');
    }

    private function dateOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('Y-m-d', (string) $value);

        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new HttpException('Fecha inválida', 422);
        }

        return (string) $value;
    }
}
