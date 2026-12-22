<?php

declare(strict_types=1);

namespace Mypos\Repositories;

use PDO;

final class ReporteRepository
{
    /** Costo actual del producto (alias `p`), para líneas vendidas sin costo histórico. */
    private const COSTO_PRODUCTO_SQL = 'COALESCE(NULLIF(p.costo_actual, 0), NULLIF(p.precio_costo, 0), 0)';

    private ?bool $tipoEgresoDisponible = null;

    public function __construct(private readonly PDO $connection)
    {
    }

    public function sucursalExists(int $empresaId, int $sucursalId): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 FROM sucursales WHERE id = :id AND empresa_id = :empresa_id AND activo = 1 LIMIT 1'
        );
        $statement->execute(['id' => $sucursalId, 'empresa_id' => $empresaId]);

        return (bool) $statement->fetchColumn();
    }

    /** @return array<string, int> */
    public function calidadDatos(int $empresaId): array
    {
        $queries = [
            'productos_activos' => 'SELECT COUNT(*) FROM productos p WHERE p.empresa_id = :empresa_id AND p.activo = 1',
            'productos_sin_costo' => 'SELECT COUNT(*) FROM productos p WHERE p.empresa_id = :empresa_id AND p.activo = 1 AND p.costo_actual <= 0',
            'productos_sin_rubro' => 'SELECT COUNT(*) FROM productos p WHERE p.empresa_id = :empresa_id AND p.activo = 1 AND p.rubro_id IS NULL',
            'productos_sin_proveedor' => 'SELECT COUNT(*) FROM productos p WHERE p.empresa_id = :empresa_id AND p.activo = 1 AND NOT EXISTS (SELECT 1 FROM proveedor_productos pp WHERE pp.empresa_id = p.empresa_id AND pp.producto_id = p.id AND pp.activo = 1 AND pp.deleted_at IS NULL)',
            'productos_sin_parametros_stock' => 'SELECT COUNT(*) FROM productos p WHERE p.empresa_id = :empresa_id AND p.activo = 1 AND p.controla_stock = 1 AND NOT EXISTS (SELECT 1 FROM stock_ubicacion su WHERE su.empresa_id = p.empresa_id AND su.producto_id = p.id AND su.punto_reorden > 0 AND su.stock_maximo > 0)',
            'relaciones_sin_plazo_entrega' => 'SELECT COUNT(*) FROM proveedor_productos pp WHERE pp.empresa_id = :empresa_id AND pp.activo = 1 AND pp.deleted_at IS NULL AND (pp.plazo_entrega_dias IS NULL OR pp.plazo_entrega_dias = 0)',
            'ventas_sin_costo_historico' => 'SELECT COUNT(DISTINCT vd.producto_id) FROM venta_detalles vd INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id WHERE vd.empresa_id = :empresa_id AND v.estado = \'REGISTRADA\' AND v.fecha_venta >= DATE_SUB(NOW(), INTERVAL 90 DAY) AND vd.costo_unitario <= 0',
            'productos_lote_sin_vencimiento' => 'SELECT COUNT(DISTINCT p.id) FROM productos p INNER JOIN stock_ubicacion su ON su.empresa_id = p.empresa_id AND su.producto_id = p.id AND su.cantidad > 0 WHERE p.empresa_id = :empresa_id AND p.activo = 1 AND p.requiere_lote = 1 AND NOT EXISTS (SELECT 1 FROM stock_lotes sl WHERE sl.empresa_id = p.empresa_id AND sl.producto_id = p.id AND sl.activo = 1 AND sl.fecha_vencimiento IS NOT NULL)',
        ];

        $resultado = [];
        foreach ($queries as $key => $sql) {
            $stmt = $this->connection->prepare($sql);
            $stmt->execute(['empresa_id' => $empresaId]);
            $resultado[$key] = (int) $stmt->fetchColumn();
        }
        return $resultado;
    }

    /** @return array<string, mixed> */
    public function analiticaAvanzada(int $empresaId, string $desde, string $hasta): array
    {
        $stmt = $this->connection->prepare(
            'SELECT COALESCE(SUM(ventas),0) ventas, COALESCE(SUM(unidades),0) unidades,
                    COALESCE(SUM(total),0) total, COALESCE(SUM(descuentos),0) descuentos,
                    COALESCE(SUM(margen),0) margen, COALESCE(SUM(anulaciones),0) anulaciones
             FROM analytics_ventas_diarias
             WHERE empresa_id=:empresa_id AND fecha BETWEEN :desde AND :hasta'
        );
        $stmt->execute(['empresa_id' => $empresaId, 'desde' => $desde, 'hasta' => $hasta]);
        $resumen = $stmt->fetch() ?: [];

        $stmt = $this->connection->prepare(
            'SELECT hora, SUM(ventas) ventas, SUM(total) total
             FROM analytics_ventas_diarias
             WHERE empresa_id=:empresa_id AND fecha BETWEEN :desde AND :hasta
             GROUP BY hora ORDER BY hora'
        );
        $stmt->execute(['empresa_id' => $empresaId, 'desde' => $desde, 'hasta' => $hasta]);
        $horarios = $stmt->fetchAll();

        $stmt = $this->connection->prepare(
            'SELECT a.producto_id,p.nombre,p.sku,
                    SUM(a.unidades_vendidas) unidades_vendidas,SUM(a.venta_neta) venta_neta,SUM(a.margen) margen,
                    MAX(a.stock_cierre) stock_actual,MAX(a.valor_stock) capital_inmovilizado,
                    CASE WHEN SUM(a.unidades_vendidas)>0
                         THEN ROUND(MAX(a.stock_cierre)/(SUM(a.unidades_vendidas)/GREATEST(DATEDIFF(:hasta_dias,:desde_dias)+1,1)),1)
                         ELSE NULL END dias_inventario
             FROM analytics_producto_sucursal_diario a
             INNER JOIN productos p ON p.id=a.producto_id AND p.empresa_id=a.empresa_id
             WHERE a.empresa_id=:empresa_id AND a.fecha BETWEEN :desde AND :hasta
             GROUP BY a.producto_id,p.nombre,p.sku
             ORDER BY unidades_vendidas DESC, p.nombre ASC LIMIT 100'
        );
        $stmt->execute([
            'empresa_id' => $empresaId, 'desde' => $desde, 'hasta' => $hasta,
            'desde_dias' => $desde, 'hasta_dias' => $hasta,
        ]);
        $productos = $stmt->fetchAll();

        $stmt = $this->connection->prepare(
            'SELECT a.sucursal_id,s.nombre,SUM(a.ventas) ventas,SUM(a.total) total,SUM(a.margen) margen,SUM(a.anulaciones) anulaciones
             FROM analytics_ventas_diarias a INNER JOIN sucursales s ON s.id=a.sucursal_id AND s.empresa_id=a.empresa_id
             WHERE a.empresa_id=:empresa_id AND a.fecha BETWEEN :desde AND :hasta
             GROUP BY a.sucursal_id,s.nombre ORDER BY total DESC'
        );
        $stmt->execute(['empresa_id' => $empresaId, 'desde' => $desde, 'hasta' => $hasta]);
        $sucursales = $stmt->fetchAll();

        $stmt = $this->connection->prepare(
            'SELECT a.proveedor_id,p.razon_social proveedor,a.ordenes_recibidas,a.entregas_atrasadas,a.plazo_real_promedio,a.cumplimiento_pct
             FROM analytics_proveedor_desempeno a INNER JOIN proveedores p ON p.id=a.proveedor_id AND p.empresa_id=a.empresa_id
             WHERE a.empresa_id=:empresa_id AND a.fecha_calculo=(SELECT MAX(x.fecha_calculo) FROM analytics_proveedor_desempeno x WHERE x.empresa_id=a.empresa_id)
             ORDER BY a.cumplimiento_pct DESC, p.razon_social'
        );
        $stmt->execute(['empresa_id' => $empresaId]);

        return [
            'resumen' => $resumen,
            'ventas_por_hora' => $horarios,
            'productos' => $productos,
            'sucursales' => $sucursales,
            'proveedores' => $stmt->fetchAll(),
        ];
    }

    /** @return array<string, mixed> */
    public function resumenVentas(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            'SELECT COALESCE(SUM(v.total), 0) AS total_ventas,
                    COALESCE(SUM(v.impuesto_total), 0) AS total_impuestos,
                    COALESCE(SUM(v.descuento_total), 0) AS total_descuentos,
                    COUNT(v.id) AS cantidad_ventas
             FROM ventas v
             WHERE ' . $this->salesWhere($sucursalId, 'v')
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));
        $fetched = $statement->fetch();
        $summary = is_array($fetched) ? $fetched : [];
        $summary['total_margen_estimado'] = $this->margenNeto($empresaId, $sucursalId, $from, $to);
        $summary['cantidad_productos'] = $this->cantidadProductos($empresaId, $sucursalId, $from, $to);
        $summary['dias_cerrados'] = $this->closedDays($empresaId, $sucursalId, $from, $to);

        return $summary;
    }

    /**
     * Margen bruto del periodo en pesos netos: venta sin impuestos menos costo. No usa
     * `ventas.margen_total`, que se guarda con IVA incluido (y alimenta comisiones por margen).
     * Mismo criterio de costo que `utilidadPeriodo`: histórico, si falta el actual del producto,
     * y las líneas sin ningún costo no suman margen.
     */
    private function margenNeto(int $empresaId, ?int $sucursalId, string $from, string $to): int
    {
        $costo = self::COSTO_PRODUCTO_SQL;
        $statement = $this->connection->prepare(
            "SELECT COALESCE(SUM(CASE
                        WHEN vd.costo_unitario > 0 THEN vd.total - vd.impuesto_total - vd.costo_unitario * vd.cantidad
                        WHEN {$costo} > 0 THEN vd.total - vd.impuesto_total - {$costo} * vd.cantidad
                        ELSE 0 END), 0) AS margen
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id
             LEFT JOIN productos p ON p.id = vd.producto_id AND p.empresa_id = vd.empresa_id
             WHERE {$this->salesWhere($sucursalId, 'v')}"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));
        $margen = $this->numericRow($statement->fetch())['margen'] ?? 0.0;

        return (int) round($margen);
    }

    /**
     * Agregados para el informe de utilidad del periodo. Todo en pesos netos (sin IVA ni impuestos
     * adicionales), que es como se registra el costo de compra.
     *
     * Costo de cada línea vendida: el costo histórico guardado al vender. Si la venta se hizo sin
     * costo (costo_unitario = 0) pero el producto ya tiene costo cargado, se estima con el costo
     * actual y se informa aparte. Lo que sigue sin costo queda fuera de la utilidad bruta.
     *
     * @return array<string, float>
     */
    public function utilidadPeriodo(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $costoProducto = self::COSTO_PRODUCTO_SQL;

        $ventas = $this->connection->prepare(
            "SELECT COUNT(DISTINCT v.id) AS cantidad_ventas,
                    COALESCE(SUM(vd.total), 0) AS total_con_impuestos,
                    COALESCE(SUM(vd.impuesto_total), 0) AS impuestos,
                    COALESCE(SUM(CASE WHEN vd.impuesto_total <= 0 THEN vd.total ELSE 0 END), 0) AS ventas_sin_impuesto,
                    COALESCE(SUM(CASE WHEN vd.costo_unitario > 0 THEN vd.total - vd.impuesto_total ELSE 0 END), 0) AS neto_costo_historico,
                    COALESCE(SUM(CASE WHEN vd.costo_unitario > 0 THEN vd.costo_unitario * vd.cantidad ELSE 0 END), 0) AS costo_historico,
                    COALESCE(SUM(CASE WHEN vd.costo_unitario <= 0 AND {$costoProducto} > 0 THEN vd.total - vd.impuesto_total ELSE 0 END), 0) AS neto_costo_estimado,
                    COALESCE(SUM(CASE WHEN vd.costo_unitario <= 0 AND {$costoProducto} > 0 THEN {$costoProducto} * vd.cantidad ELSE 0 END), 0) AS costo_estimado,
                    COALESCE(SUM(CASE WHEN vd.costo_unitario <= 0 AND {$costoProducto} > 0 THEN 1 ELSE 0 END), 0) AS lineas_costo_estimado,
                    COALESCE(SUM(CASE WHEN vd.costo_unitario <= 0 AND {$costoProducto} <= 0 THEN vd.total - vd.impuesto_total ELSE 0 END), 0) AS neto_sin_costo,
                    COALESCE(SUM(CASE WHEN vd.costo_unitario <= 0 AND {$costoProducto} <= 0 THEN 1 ELSE 0 END), 0) AS lineas_sin_costo,
                    COUNT(DISTINCT CASE WHEN vd.costo_unitario <= 0 AND {$costoProducto} <= 0 THEN vd.producto_id END) AS productos_sin_costo
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id
             LEFT JOIN productos p ON p.id = vd.producto_id AND p.empresa_id = vd.empresa_id
             WHERE {$this->salesWhere($sucursalId, 'v')}"
        );
        $ventas->execute($this->salesParams($empresaId, $sucursalId, $from, $to));
        $resultado = $this->numericRow($ventas->fetch());

        // Devoluciones del periodo (por fecha de la devolución), proporcionales al neto de la línea.
        $sucursalDevolucion = $sucursalId !== null ? ' AND d.sucursal_id = :sucursal_id' : '';
        $devoluciones = $this->connection->prepare(
            "SELECT COALESCE(SUM(CASE WHEN vd.total > 0
                        THEN dd.total_linea * (vd.total - vd.impuesto_total) / vd.total ELSE 0 END), 0) AS neto,
                    COALESCE(SUM(dd.cantidad * CASE WHEN vd.costo_unitario > 0 THEN vd.costo_unitario ELSE {$costoProducto} END), 0) AS costo
             FROM devoluciones d
             INNER JOIN devolucion_detalles dd ON dd.devolucion_id = d.id AND dd.empresa_id = d.empresa_id
             INNER JOIN venta_detalles vd ON vd.id = dd.venta_detalle_id AND vd.empresa_id = d.empresa_id
             INNER JOIN ventas v ON v.id = d.venta_id AND v.empresa_id = d.empresa_id AND v.estado <> 'ANULADA'
             LEFT JOIN productos p ON p.id = dd.producto_id AND p.empresa_id = d.empresa_id
             WHERE d.empresa_id = :empresa_id
               AND d.created_at >= :fecha_desde
               AND d.created_at < DATE_ADD(:fecha_hasta, INTERVAL 1 DAY){$sucursalDevolucion}"
        );
        $devoluciones->execute($this->closureParams($empresaId, $sucursalId, $from, $to));
        $dev = $this->numericRow($devoluciones->fetch());
        $resultado['devoluciones_neto'] = $dev['neto'] ?? 0.0;
        $resultado['devoluciones_costo'] = $dev['costo'] ?? 0.0;

        // Mermas valorizadas a costo: el del movimiento o, si no quedó, el costo actual del producto.
        $sucursalMerma = $sucursalId !== null ? ' AND sm.sucursal_id = :sucursal_id' : '';
        $mermas = $this->connection->prepare(
            "SELECT COALESCE(SUM(ABS(sm.cantidad) * CASE WHEN sm.costo_unitario > 0 THEN sm.costo_unitario ELSE {$costoProducto} END), 0) AS costo
             FROM stock_movimientos sm
             LEFT JOIN productos p ON p.id = sm.producto_id AND p.empresa_id = sm.empresa_id
             WHERE sm.empresa_id = :empresa_id
               AND sm.tipo_movimiento = 'MERMA'
               AND sm.created_at >= :fecha_desde
               AND sm.created_at < DATE_ADD(:fecha_hasta, INTERVAL 1 DAY){$sucursalMerma}"
        );
        $mermas->execute($this->closureParams($empresaId, $sucursalId, $from, $to));
        $resultado['mermas_costo'] = $this->numericRow($mermas->fetch())['costo'] ?? 0.0;

        return $resultado;
    }

    /**
     * Utilidad bruta por producto en pesos netos, con el mismo criterio que `utilidadPeriodo`:
     * costo histórico de la línea o, si falta, el costo actual del producto (estimado). Las líneas
     * sin ningún costo no entran al ranking; se cuentan aparte en `utilidadPeriodo`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function utilidadPorProducto(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $costo = self::COSTO_PRODUCTO_SQL;
        // GROUP BY solo por producto_id: código y nombre de venta_detalles son snapshots por venta.
        $statement = $this->connection->prepare(
            "SELECT vd.producto_id,
                    MAX(vd.codigo_producto) AS codigo,
                    MAX(vd.nombre_producto) AS nombre,
                    COALESCE(SUM(vd.cantidad), 0) AS cantidad,
                    COALESCE(SUM(vd.total - vd.impuesto_total), 0) AS venta_neta,
                    COALESCE(SUM(vd.cantidad * CASE WHEN vd.costo_unitario > 0 THEN vd.costo_unitario ELSE {$costo} END), 0) AS costo,
                    COALESCE(SUM(CASE WHEN vd.costo_unitario > 0 THEN 0 ELSE 1 END), 0) AS lineas_costo_estimado
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id
             LEFT JOIN productos p ON p.id = vd.producto_id AND p.empresa_id = vd.empresa_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
               AND (vd.costo_unitario > 0 OR {$costo} > 0)
             GROUP BY vd.producto_id"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /**
     * Devoluciones del periodo por producto (por fecha de la devolución), con el mismo cálculo
     * que `utilidadPeriodo`: neto proporcional de la línea y costo de la venta original.
     *
     * @return array<int, array<string, mixed>>
     */
    public function devolucionesPorProducto(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $costo = self::COSTO_PRODUCTO_SQL;
        $sucursal = $sucursalId !== null ? ' AND d.sucursal_id = :sucursal_id' : '';
        $statement = $this->connection->prepare(
            "SELECT dd.producto_id,
                    MAX(vd.codigo_producto) AS codigo,
                    MAX(vd.nombre_producto) AS nombre,
                    COALESCE(SUM(dd.cantidad), 0) AS cantidad,
                    COALESCE(SUM(CASE WHEN vd.total > 0
                        THEN dd.total_linea * (vd.total - vd.impuesto_total) / vd.total ELSE 0 END), 0) AS venta_neta,
                    COALESCE(SUM(dd.cantidad * CASE WHEN vd.costo_unitario > 0 THEN vd.costo_unitario ELSE {$costo} END), 0) AS costo
             FROM devoluciones d
             INNER JOIN devolucion_detalles dd ON dd.devolucion_id = d.id AND dd.empresa_id = d.empresa_id
             INNER JOIN venta_detalles vd ON vd.id = dd.venta_detalle_id AND vd.empresa_id = d.empresa_id
             INNER JOIN ventas v ON v.id = d.venta_id AND v.empresa_id = d.empresa_id AND v.estado <> 'ANULADA'
             LEFT JOIN productos p ON p.id = dd.producto_id AND p.empresa_id = d.empresa_id
             WHERE d.empresa_id = :empresa_id
               AND d.created_at >= :fecha_desde
               AND d.created_at < DATE_ADD(:fecha_hasta, INTERVAL 1 DAY){$sucursal}
               AND (vd.costo_unitario > 0 OR {$costo} > 0)
             GROUP BY dd.producto_id"
        );
        $statement->execute($this->closureParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<string, float> Fila de agregados con cada valor numérico como float. */
    private function numericRow(mixed $row): array
    {
        $numeros = [];
        foreach (is_array($row) ? $row : [] as $clave => $valor) {
            $numeros[(string) $clave] = is_numeric($valor) ? (float) $valor : 0.0;
        }

        return $numeros;
    }

    /**
     * Egresos registrados del periodo agrupados por motivo. Excluye los reembolsos en efectivo de
     * devoluciones: esos ya restan como devolución, no son un gasto del negocio.
     *
     * @return array<int, array<string, mixed>>
     */
    public function gastosPeriodo(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $sucursal = $sucursalId !== null ? ' AND e.sucursal_id = :sucursal_id' : '';
        // El retiro del dueño (migración 103) no es gasto del negocio.
        $sucursal .= $this->tipoEgresoDisponible() ? " AND e.tipo_egreso <> 'RETIRO_DUENO'" : '';
        $statement = $this->connection->prepare(
            "SELECT COALESCE(NULLIF(TRIM(c.nombre), ''), NULLIF(TRIM(e.motivo), ''), e.descripcion) AS concepto,
                    COUNT(*) AS cantidad,
                    COALESCE(SUM(e.monto), 0) AS total
             FROM egresos e
             LEFT JOIN egreso_categorias c ON c.id = e.categoria_id AND c.empresa_id = e.empresa_id
             WHERE e.empresa_id = :empresa_id
               AND e.estado = 'REGISTRADO'
               AND e.fecha_egreso BETWEEN :fecha_desde AND :fecha_hasta{$sucursal}
               AND NOT EXISTS (
                   SELECT 1 FROM devoluciones d
                   WHERE d.empresa_id = e.empresa_id AND d.egreso_id = e.id
               )
             GROUP BY concepto
             ORDER BY total DESC"
        );
        $statement->execute($this->closureParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function ventasPorDia(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT DATE(v.fecha_venta) AS fecha,
                    COALESCE(SUM(v.total), 0) AS total_ventas,
                    COUNT(v.id) AS cantidad_ventas,
                    CASE WHEN COUNT(DISTINCT v.sucursal_id) = COUNT(DISTINCT c.sucursal_id)
                         THEN 'CERRADO' ELSE 'PARCIAL' END AS estado
             FROM ventas v
             LEFT JOIN cierres_diarios c
                    ON c.empresa_id = v.empresa_id
                   AND c.sucursal_id = v.sucursal_id
                   AND c.fecha_cierre = DATE(v.fecha_venta)
                   AND c.estado = 'CERRADO'
             WHERE {$this->salesWhere($sucursalId, 'v')}
             GROUP BY DATE(v.fecha_venta)
             ORDER BY fecha"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function ventasPorMetodoPago(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT vp.metodo_pago_id,
                    vp.metodo_pago_codigo AS codigo,
                    COALESCE(mp.nombre, vp.metodo_pago_codigo) AS nombre,
                    COALESCE(SUM(vp.monto), 0) AS total,
                    COUNT(vp.id) AS cantidad_operaciones
             FROM venta_pagos vp
             INNER JOIN ventas v ON v.id = vp.venta_id AND v.empresa_id = vp.empresa_id
             LEFT JOIN metodos_pago mp ON mp.id = vp.metodo_pago_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
             GROUP BY vp.metodo_pago_id, vp.metodo_pago_codigo, mp.nombre
             ORDER BY total DESC"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function ventasDiariasPorMetodoPago(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT DATE(v.fecha_venta) AS fecha,
                    vp.metodo_pago_id,
                    vp.metodo_pago_codigo AS codigo,
                    COALESCE(mp.nombre, vp.metodo_pago_codigo) AS nombre,
                    COALESCE(SUM(vp.monto), 0) AS total,
                    COUNT(vp.id) AS cantidad_operaciones
             FROM venta_pagos vp
             INNER JOIN ventas v ON v.id = vp.venta_id AND v.empresa_id = vp.empresa_id
             LEFT JOIN metodos_pago mp ON mp.id = vp.metodo_pago_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
             GROUP BY DATE(v.fecha_venta), vp.metodo_pago_id, vp.metodo_pago_codigo, mp.nombre
             ORDER BY fecha, nombre"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function vales(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT v.id, v.folio, v.tipo_venta, v.fecha_venta, v.subtotal,
                    v.descuento_total, v.impuesto_total, v.total,
                    s.nombre AS sucursal, c.nombre AS caja, u.nombre AS usuario
             FROM ventas v
             INNER JOIN sucursales s ON s.id = v.sucursal_id AND s.empresa_id = v.empresa_id
             INNER JOIN cajas c ON c.id = v.caja_id AND c.empresa_id = v.empresa_id
             INNER JOIN usuarios u ON u.id = v.usuario_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
             ORDER BY v.fecha_venta DESC, v.id DESC"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function detallesVales(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT vd.venta_id, vd.linea, vd.producto_id, vd.codigo_producto,
                    vd.nombre_producto, vd.cantidad, vd.precio_unitario,
                    vd.descuento_total, vd.impuesto_total, vd.total
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
             ORDER BY vd.venta_id DESC, vd.linea"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function pagosVales(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT vp.venta_id, vp.metodo_pago_codigo AS codigo,
                    COALESCE(mp.nombre, vp.metodo_pago_codigo) AS nombre,
                    vp.monto
             FROM venta_pagos vp
             INNER JOIN ventas v ON v.id = vp.venta_id AND v.empresa_id = vp.empresa_id
             LEFT JOIN metodos_pago mp ON mp.id = vp.metodo_pago_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
             ORDER BY vp.venta_id DESC, vp.id"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function productosPorDia(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            'SELECT DATE(v.fecha_venta) AS fecha,
                    COALESCE(SUM(vd.cantidad), 0) AS cantidad_productos
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id
             WHERE ' . $this->salesWhere($sucursalId, 'v') . '
             GROUP BY DATE(v.fecha_venta)
             ORDER BY fecha'
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function ventasPorProducto(int $empresaId, ?int $sucursalId, string $from, string $to, int $limit, string $order): array
    {
        $orderBy = $order === 'cantidad' ? 'cantidad_vendida' : 'total_vendido';
        // GROUP BY solo por producto_id: codigo/nombre en venta_detalles son
        // SNAPSHOTS por venta — si el producto cambio de nombre o codigo entre
        // ventas, agrupar por ellos parte el historial en filas duplicadas
        // (bug real: el mismo producto aparecia 2 veces en el top, 2026-07-04).
        $statement = $this->connection->prepare(
            "SELECT vd.producto_id,
                    MAX(vd.codigo_producto) AS codigo,
                    MAX(vd.nombre_producto) AS nombre,
                    COALESCE(SUM(vd.cantidad), 0) AS cantidad_vendida,
                    COALESCE(SUM(vd.total), 0) AS total_vendido,
                    COALESCE(SUM(vd.margen_total), 0) AS margen_estimado
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
             GROUP BY vd.producto_id
             ORDER BY {$orderBy} DESC
             LIMIT {$limit}"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function ventasPorRubro(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT p.rubro_id,
                    COALESCE(r.nombre, 'Sin rubro') AS rubro,
                    COALESCE(SUM(vd.cantidad), 0) AS cantidad_vendida,
                    COALESCE(SUM(vd.total), 0) AS total_vendido,
                    COALESCE(SUM(vd.margen_total), 0) AS margen_estimado
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id
             INNER JOIN productos p ON p.id = vd.producto_id AND p.empresa_id = vd.empresa_id
             LEFT JOIN rubros r ON r.id = p.rubro_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
             GROUP BY p.rubro_id, r.nombre
             ORDER BY total_vendido DESC"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function ventasPorUsuario(int $empresaId, ?int $sucursalId, string $from, string $to, int $limit = 100): array
    {
        $statement = $this->connection->prepare(
            "SELECT v.usuario_id,
                    u.nombre AS usuario,
                    COUNT(v.id) AS cantidad_ventas,
                    COALESCE(SUM(v.total), 0) AS total_vendido,
                    COALESCE(SUM(v.margen_total), 0) AS margen_estimado
             FROM ventas v
             INNER JOIN usuarios u ON u.id = v.usuario_id
             WHERE {$this->salesWhere($sucursalId, 'v')}
             GROUP BY v.usuario_id, u.nombre
             ORDER BY total_vendido DESC
             LIMIT {$limit}"
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return $statement->fetchAll();
    }

    /** @return array<int, array<string, mixed>> */
    public function stockBajo(int $empresaId, ?int $sucursalId): array
    {
        $where = 'ss.empresa_id = :empresa_id
            AND p.controla_stock = 1
            AND p.activo = 1
            AND p.stock_minimo IS NOT NULL
            AND CAST(p.stock_minimo AS DECIMAL(20,3)) > 0
            AND ss.cantidad <= CAST(p.stock_minimo AS DECIMAL(20,3))';
        $params = ['empresa_id' => $empresaId];
        if ($sucursalId !== null) {
            $where .= ' AND ss.sucursal_id = :sucursal_id';
            $params['sucursal_id'] = $sucursalId;
        }

        $statement = $this->connection->prepare(
            "SELECT p.id, p.codigo, p.nombre,
                    COALESCE(r.nombre, 'Sin rubro') AS rubro,
                    CAST(ss.cantidad AS DECIMAL(20,3)) AS stock_actual,
                    CAST(p.stock_minimo AS DECIMAL(20,3)) AS stock_minimo
             FROM stock_sucursal ss
             INNER JOIN productos p ON p.id = ss.producto_id AND p.empresa_id = ss.empresa_id
             LEFT JOIN rubros r ON r.id = p.rubro_id
             WHERE {$where}
             ORDER BY (ss.cantidad - CAST(p.stock_minimo AS DECIMAL(20,3))) ASC
             LIMIT 20"
        );
        $statement->execute($params);

        return $statement->fetchAll();
    }

    private function cantidadProductos(int $empresaId, ?int $sucursalId, string $from, string $to): string
    {
        $statement = $this->connection->prepare(
            'SELECT COALESCE(SUM(vd.cantidad), 0)
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id AND v.empresa_id = vd.empresa_id
             WHERE ' . $this->salesWhere($sucursalId, 'v')
        );
        $statement->execute($this->salesParams($empresaId, $sucursalId, $from, $to));

        return number_format((float) $statement->fetchColumn(), 3, '.', '');
    }

    /**
     * Días "accionables" pendientes de cierre dentro del rango: días ANTERIORES
     * a hoy que tuvieron ventas y cuyo cierre no está completo (alguna sucursal
     * con ventas ese día sigue sin cierre CERRADO). NO cuenta hoy (en curso) ni
     * días sin ventas (no hay nada que cerrar).
     */
    public function diasPendientesDeCierre(int $empresaId, ?int $sucursalId, string $from, string $to, string $today): int
    {
        $statement = $this->connection->prepare(
            "SELECT COUNT(*) FROM (
                SELECT DATE(v.fecha_venta) AS fecha
                FROM ventas v
                LEFT JOIN cierres_diarios c
                       ON c.empresa_id = v.empresa_id
                      AND c.sucursal_id = v.sucursal_id
                      AND c.fecha_cierre = DATE(v.fecha_venta)
                      AND c.estado = 'CERRADO'
                WHERE {$this->salesWhere($sucursalId, 'v')}
                  AND DATE(v.fecha_venta) < :hoy
                GROUP BY DATE(v.fecha_venta)
                HAVING COUNT(DISTINCT v.sucursal_id) <> COUNT(DISTINCT c.sucursal_id)
            ) t"
        );
        $params = $this->salesParams($empresaId, $sucursalId, $from, $to);
        $params['hoy'] = $today;
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    public function closedDays(int $empresaId, ?int $sucursalId, string $from, string $to): int
    {
        $where = 'empresa_id = :empresa_id
            AND fecha_cierre >= :fecha_desde
            AND fecha_cierre <= :fecha_hasta
            AND estado = \'CERRADO\'';
        if ($sucursalId !== null) {
            $where .= ' AND sucursal_id = :sucursal_id';
        }

        $statement = $this->connection->prepare("SELECT COUNT(DISTINCT fecha_cierre) FROM cierres_diarios WHERE {$where}");
        $statement->execute($this->closureParams($empresaId, $sucursalId, $from, $to));

        return (int) $statement->fetchColumn();
    }

    private function salesWhere(?int $sucursalId, string $alias): string
    {
        $where = "{$alias}.empresa_id = :empresa_id
            AND {$alias}.fecha_venta >= :fecha_desde
            AND {$alias}.fecha_venta < DATE_ADD(:fecha_hasta, INTERVAL 1 DAY)
            AND {$alias}.estado <> 'ANULADA'";
        if ($sucursalId !== null) {
            $where .= " AND {$alias}.sucursal_id = :sucursal_id";
        }

        return $where;
    }

    /** @return array<string, int|string> */
    private function salesParams(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        return $this->closureParams($empresaId, $sucursalId, $from, $to);
    }

    /** @return array<string, int|string> */
    /** Migración 103_egresos_retiro_dueno aplicada (columna egresos.tipo_egreso). */
    private function tipoEgresoDisponible(): bool
    {
        if ($this->tipoEgresoDisponible === null) {
            $statement = $this->connection->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'egresos' AND COLUMN_NAME = 'tipo_egreso'"
            );
            $statement->execute();
            $this->tipoEgresoDisponible = (int) $statement->fetchColumn() === 1;
        }

        return $this->tipoEgresoDisponible;
    }

    /** Retiros del dueño registrados como egreso pagado por transferencia o tarjeta. */
    public function retirosDuenoEgresosPeriodo(int $empresaId, ?int $sucursalId, string $from, string $to): int
    {
        if (!$this->tipoEgresoDisponible()) {
            return 0;
        }
        $sucursal = $sucursalId !== null ? ' AND e.sucursal_id = :sucursal_id' : '';
        $statement = $this->connection->prepare(
            "SELECT COALESCE(SUM(e.monto), 0)
             FROM egresos e
             WHERE e.empresa_id = :empresa_id
               AND e.estado = 'REGISTRADO'
               AND e.tipo_egreso = 'RETIRO_DUENO'
               AND e.fecha_egreso BETWEEN :fecha_desde AND :fecha_hasta{$sucursal}"
        );
        $statement->execute($this->closureParams($empresaId, $sucursalId, $from, $to));
        $total = $statement->fetchColumn();

        return is_numeric($total) ? (int) $total : 0;
    }

    /**
     * Retiros de caja del período: los marcados como retiro del dueño y el resto de
     * los retiros que no son egresos (depósitos, cambio de sencillo, etc.).
     *
     * @return array{retiros_dueno:int, otros_retiros:int}
     */
    public function retirosCajaPeriodo(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $sucursal = $sucursalId !== null ? ' AND m.sucursal_id = :sucursal_id' : '';
        $statement = $this->connection->prepare(
            "SELECT COALESCE(SUM(CASE WHEN m.referencia_tipo = 'RETIRO_DUENO' THEN m.monto ELSE 0 END), 0) AS retiros_dueno,
                    COALESCE(SUM(CASE WHEN m.referencia_tipo IS NULL THEN m.monto ELSE 0 END), 0) AS otros_retiros
             FROM caja_movimientos m
             WHERE m.empresa_id = :empresa_id
               AND m.tipo = 'RETIRO'
               AND DATE(m.created_at) BETWEEN :fecha_desde AND :fecha_hasta{$sucursal}"
        );
        $statement->execute($this->closureParams($empresaId, $sucursalId, $from, $to));
        $row = $statement->fetch();
        $monto = static fn (string $campo): int => is_array($row) && is_numeric($row[$campo] ?? null) ? (int) $row[$campo] : 0;

        return [
            'retiros_dueno' => $monto('retiros_dueno'),
            'otros_retiros' => $monto('otros_retiros'),
        ];
    }

    /**
     * Compras confirmadas sin respaldo tributario del período (por fecha del documento o,
     * si falta, de registro).
     *
     * @return array{cantidad:int, total:int}
     */
    public function comprasSinRespaldoPeriodo(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $sucursal = $sucursalId !== null ? ' AND c.sucursal_id = :sucursal_id' : '';
        $statement = $this->connection->prepare(
            "SELECT COUNT(*) AS cantidad, COALESCE(SUM(c.total), 0) AS total
             FROM compras c
             WHERE c.empresa_id = :empresa_id
               AND c.estado = 'CONFIRMADA'
               AND c.tipo_documento = 'SIN_RESPALDO'
               AND COALESCE(c.fecha_documento, DATE(c.created_at)) BETWEEN :fecha_desde AND :fecha_hasta{$sucursal}"
        );
        $statement->execute($this->closureParams($empresaId, $sucursalId, $from, $to));
        $row = $statement->fetch();
        $valor = static fn (string $campo): int => is_array($row) && is_numeric($row[$campo] ?? null) ? (int) $row[$campo] : 0;

        return ['cantidad' => $valor('cantidad'), 'total' => $valor('total')];
    }

    /** Saldo por cobrar de las ventas fiadas (a crédito) hechas en el período. */
    public function fiadoPendientePeriodo(int $empresaId, ?int $sucursalId, string $from, string $to): int
    {
        $sucursal = $sucursalId !== null ? ' AND c.sucursal_id = :sucursal_id' : '';
        $statement = $this->connection->prepare(
            "SELECT COALESCE(SUM(c.saldo_pendiente), 0)
             FROM creditos_clientes c
             WHERE c.empresa_id = :empresa_id
               AND c.estado IN ('PENDIENTE', 'PARCIAL')
               AND DATE(c.fecha_credito) BETWEEN :fecha_desde AND :fecha_hasta{$sucursal}"
        );
        $statement->execute($this->closureParams($empresaId, $sucursalId, $from, $to));

        return (int) $statement->fetchColumn();
    }

    private function closureParams(int $empresaId, ?int $sucursalId, string $from, string $to): array
    {
        $params = ['empresa_id' => $empresaId, 'fecha_desde' => $from, 'fecha_hasta' => $to];
        if ($sucursalId !== null) {
            $params['sucursal_id'] = $sucursalId;
        }

        return $params;
    }

    /**
     * Resumen de capital inmovilizado y stock muerto (P8). "Muerto" = producto
     * con stock > 0 y SIN ventas en los últimos $dias días. Valor = stock ×
     * costo actual (o precio_costo si no hay costo).
     *
     * @return array{items_total:int, valor_inventario_total:int, items_muertos:int, valor_stock_muerto:int}
     */
    public function capitalInmovilizadoResumen(int $empresaId, int $dias): array
    {
        $stmt = $this->connection->prepare(
            'SELECT COUNT(*) AS items_total,
                    COALESCE(SUM(valor), 0)                              AS valor_inventario_total,
                    COALESCE(SUM(muerto), 0)                             AS items_muertos,
                    COALESCE(SUM(CASE WHEN muerto = 1 THEN valor ELSE 0 END), 0) AS valor_stock_muerto
             FROM (
                SELECT SUM(su.cantidad) * COALESCE(NULLIF(p.costo_actual, 0), p.precio_costo) AS valor,
                       CASE WHEN NOT EXISTS (
                            SELECT 1 FROM stock_movimientos sm
                             WHERE sm.empresa_id = p.empresa_id AND sm.producto_id = p.id
                               AND sm.tipo_movimiento = \'VENTA\' AND sm.cantidad < 0
                               AND sm.created_at >= DATE_SUB(CURRENT_DATE, INTERVAL :dias DAY)
                       ) THEN 1 ELSE 0 END AS muerto
                FROM productos p
                INNER JOIN stock_ubicacion su
                        ON su.producto_id = p.id AND su.empresa_id = p.empresa_id
                WHERE p.empresa_id = :empresa_id AND p.activo = 1
                GROUP BY p.id
                HAVING SUM(su.cantidad) > 0
             ) t'
        );
        $stmt->execute(['dias' => max(1, $dias), 'empresa_id' => $empresaId]);
        $row = $stmt->fetch();

        return [
            'items_total'            => (int) ($row['items_total'] ?? 0),
            'valor_inventario_total' => (int) round((float) ($row['valor_inventario_total'] ?? 0)),
            'items_muertos'          => (int) ($row['items_muertos'] ?? 0),
            'valor_stock_muerto'     => (int) round((float) ($row['valor_stock_muerto'] ?? 0)),
        ];
    }

    /**
     * Top productos de stock muerto (sin ventas en $dias) por valor inmovilizado.
     *
     * @return array<int, array<string, mixed>>
     */
    public function stockMuertoTop(int $empresaId, int $dias, int $limit): array
    {
        $limit = max(1, min(200, $limit));
        $stmt = $this->connection->prepare(
            'SELECT p.id, p.codigo, p.nombre,
                    SUM(su.cantidad) AS stock,
                    COALESCE(NULLIF(p.costo_actual, 0), p.precio_costo) AS costo,
                    SUM(su.cantidad) * COALESCE(NULLIF(p.costo_actual, 0), p.precio_costo) AS valor,
                    (SELECT MAX(sm.created_at) FROM stock_movimientos sm
                      WHERE sm.empresa_id = p.empresa_id AND sm.producto_id = p.id
                        AND sm.tipo_movimiento = \'VENTA\' AND sm.cantidad < 0) AS ultima_venta
             FROM productos p
             INNER JOIN stock_ubicacion su
                     ON su.producto_id = p.id AND su.empresa_id = p.empresa_id
             WHERE p.empresa_id = :empresa_id AND p.activo = 1
               AND NOT EXISTS (
                    SELECT 1 FROM stock_movimientos sm
                     WHERE sm.empresa_id = p.empresa_id AND sm.producto_id = p.id
                       AND sm.tipo_movimiento = \'VENTA\' AND sm.cantidad < 0
                       AND sm.created_at >= DATE_SUB(CURRENT_DATE, INTERVAL :dias DAY)
               )
             GROUP BY p.id
             HAVING stock > 0
             ORDER BY valor DESC
             LIMIT ' . $limit
        );
        $stmt->execute(['empresa_id' => $empresaId, 'dias' => max(1, $dias)]);

        return $stmt->fetchAll();
    }
}
