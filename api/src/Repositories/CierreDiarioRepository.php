<?php

declare(strict_types=1);

namespace Mypos\Repositories;

use PDO;

final class CierreDiarioRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function connection(): PDO
    {
        return $this->connection;
    }

    public function sucursalExists(int $empresaId, int $sucursalId): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 FROM sucursales WHERE id = :sucursal_id AND empresa_id = :empresa_id AND activo = 1 LIMIT 1'
        );
        $statement->execute(['empresa_id' => $empresaId, 'sucursal_id' => $sucursalId]);

        return (bool) $statement->fetchColumn();
    }

    public function findByDateForUpdate(int $empresaId, int $sucursalId, string $date): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT id, estado
             FROM cierres_diarios
             WHERE empresa_id = :empresa_id AND sucursal_id = :sucursal_id AND fecha_cierre = :fecha_cierre
             LIMIT 1
             FOR UPDATE'
        );
        $statement->execute(['empresa_id' => $empresaId, 'sucursal_id' => $sucursalId, 'fecha_cierre' => $date]);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * ¿Quedan cajas ABIERTAS abiertas ese día en la sucursal? Un día no puede
     * cerrarse mientras haya cajas sin cerrar (el cierre diario consolida el
     * cuadre de caja).
     */
    public function hasOpenCajasForDate(int $empresaId, int $sucursalId, string $date): bool
    {
        $statement = $this->connection->prepare(
            "SELECT 1
             FROM caja_aperturas
             WHERE empresa_id = :empresa_id
               AND sucursal_id = :sucursal_id
               AND estado = 'ABIERTA'
               AND DATE(fecha_apertura) = :fecha
             LIMIT 1"
        );
        $statement->execute(['empresa_id' => $empresaId, 'sucursal_id' => $sucursalId, 'fecha' => $date]);

        return (bool) $statement->fetchColumn();
    }

    /**
     * Días pendientes de cierre (por sucursal): días anteriores a hoy con ventas
     * y sin cierre CERRADO. Cada fila es un día+sucursal por cerrar.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendientes(int $empresaId, ?int $sucursalId, string $today): array
    {
        $sucursalFilter = $sucursalId !== null ? ' AND v.sucursal_id = :sucursal_id' : '';
        $statement = $this->connection->prepare(
            "SELECT DATE(v.fecha_venta) AS fecha,
                    v.sucursal_id,
                    s.nombre AS sucursal_nombre,
                    COALESCE(SUM(v.total), 0) AS total_ventas,
                    COUNT(v.id) AS cantidad_ventas
             FROM ventas v
             INNER JOIN sucursales s ON s.id = v.sucursal_id
             LEFT JOIN cierres_diarios c
                    ON c.empresa_id = v.empresa_id
                   AND c.sucursal_id = v.sucursal_id
                   AND c.fecha_cierre = DATE(v.fecha_venta)
                   AND c.estado = 'CERRADO'
             WHERE v.empresa_id = :empresa_id
               AND v.estado <> 'ANULADA'
               AND DATE(v.fecha_venta) < :hoy
               {$sucursalFilter}
               AND c.id IS NULL
             GROUP BY DATE(v.fecha_venta), v.sucursal_id, s.nombre
             ORDER BY fecha DESC, s.nombre"
        );
        $params = ['empresa_id' => $empresaId, 'hoy' => $today];
        if ($sucursalId !== null) {
            $params['sucursal_id'] = $sucursalId;
        }
        $statement->execute($params);

        return $statement->fetchAll();
    }

    public function findById(int $id, int $empresaId): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT id, empresa_id, sucursal_id, fecha_cierre, estado
             FROM cierres_diarios
             WHERE id = :id AND empresa_id = :empresa_id
             LIMIT 1'
        );
        $statement->execute(['id' => $id, 'empresa_id' => $empresaId]);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    public function reopenClosure(int $id): void
    {
        $statement = $this->connection->prepare(
            "UPDATE cierres_diarios SET estado = 'ABIERTO', reabierto_at = NOW() WHERE id = :id"
        );
        $statement->execute(['id' => $id]);
    }

    public function saleTotals(int $empresaId, int $sucursalId, string $date): array
    {
        $statement = $this->connection->prepare(
            'SELECT COALESCE(SUM(total), 0) AS total_ventas,
                    COALESCE(SUM(descuento_total), 0) AS total_descuentos,
                    COALESCE(SUM(impuesto_total), 0) AS total_impuestos,
                    COALESCE(SUM(margen_total), 0) AS total_margen,
                    COALESCE(SUM(comision_total), 0) AS total_comisiones,
                    COUNT(id) AS cantidad_ventas
             FROM ventas
             WHERE empresa_id = :empresa_id
               AND sucursal_id = :sucursal_id
               AND DATE(fecha_venta) = :fecha_cierre
               AND estado <> \'ANULADA\''
        );
        $statement->execute(['empresa_id' => $empresaId, 'sucursal_id' => $sucursalId, 'fecha_cierre' => $date]);

        return $statement->fetch();
    }

    public function createClosure(array $data): int
    {
        $statement = $this->connection->prepare(
            'INSERT INTO cierres_diarios (
                empresa_id, sucursal_id, usuario_id, fecha_cierre, estado,
                total_ventas, total_descuentos, total_impuestos, total_margen,
                total_comisiones, cantidad_ventas, cerrado_at
             ) VALUES (
                :empresa_id, :sucursal_id, :usuario_id, :fecha_cierre, \'CERRADO\',
                :total_ventas, :total_descuentos, :total_impuestos, :total_margen,
                :total_comisiones, :cantidad_ventas, CURRENT_TIMESTAMP
             )'
        );
        $statement->execute($data);

        return (int) $this->connection->lastInsertId();
    }

    public function updateClosure(int $id, array $data): void
    {
        // PDO rechaza parámetros sin placeholder (HY093): el UPDATE no usa estas claves.
        unset($data['empresa_id'], $data['sucursal_id'], $data['fecha_cierre']);
        $data['id'] = $id;
        $statement = $this->connection->prepare(
            'UPDATE cierres_diarios
             SET usuario_id = :usuario_id,
                 estado = \'CERRADO\',
                 total_ventas = :total_ventas,
                 total_descuentos = :total_descuentos,
                 total_impuestos = :total_impuestos,
                 total_margen = :total_margen,
                 total_comisiones = :total_comisiones,
                 cantidad_ventas = :cantidad_ventas,
                 cerrado_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $statement->execute($data);
    }

    public function clearSummaries(int $closureId): void
    {
        foreach (['cierre_resumen_pagos', 'cierre_resumen_productos', 'cierre_resumen_rubros', 'cierre_resumen_usuarios'] as $table) {
            $statement = $this->connection->prepare("DELETE FROM {$table} WHERE cierre_diario_id = :cierre_id");
            $statement->execute(['cierre_id' => $closureId]);
        }
    }

    public function insertPaymentSummaries(int $closureId, int $empresaId, int $sucursalId, string $date): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO cierre_resumen_pagos (empresa_id, cierre_diario_id, metodo_pago_id, metodo_pago_codigo, cantidad_operaciones, total)
             SELECT :empresa_id, :cierre_id, vp.metodo_pago_id, MAX(vp.metodo_pago_codigo), COUNT(vp.id), COALESCE(SUM(vp.monto), 0)
             FROM venta_pagos vp
             INNER JOIN ventas v ON v.id = vp.venta_id
             WHERE v.empresa_id = :empresa_id_filter
               AND v.sucursal_id = :sucursal_id
               AND DATE(v.fecha_venta) = :fecha_cierre
               AND v.estado <> \'ANULADA\'
             GROUP BY vp.metodo_pago_id'
        );
        $statement->execute([
            'empresa_id' => $empresaId,
            'cierre_id' => $closureId,
            'empresa_id_filter' => $empresaId,
            'sucursal_id' => $sucursalId,
            'fecha_cierre' => $date,
        ]);
    }

    public function insertProductSummaries(int $closureId, int $empresaId, int $sucursalId, string $date): void
    {
        // Agrupar solo por producto_id (clave unica del resumen). Las lineas de
        // balanza guardan un nombre por etiqueta y un producto renombrado durante
        // el dia deja nombres distintos: agrupar por nombre duplicaba la clave.
        $statement = $this->connection->prepare(
            'INSERT INTO cierre_resumen_productos (empresa_id, cierre_diario_id, producto_id, codigo_producto, nombre_producto, cantidad, total, margen_total, comision_total)
             SELECT :empresa_id, :cierre_id, vd.producto_id,
                    COALESCE(MAX(p.codigo), MAX(vd.codigo_producto)),
                    COALESCE(MAX(p.nombre), MAX(vd.nombre_producto)),
                    COALESCE(SUM(vd.cantidad), 0), COALESCE(SUM(vd.total), 0),
                    COALESCE(SUM(vd.margen_total), 0), COALESCE(SUM(vd.comision_total), 0)
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id
             LEFT JOIN productos p ON p.id = vd.producto_id
             WHERE v.empresa_id = :empresa_id_filter
               AND v.sucursal_id = :sucursal_id
               AND DATE(v.fecha_venta) = :fecha_cierre
               AND v.estado <> \'ANULADA\'
             GROUP BY vd.producto_id'
        );
        $statement->execute([
            'empresa_id' => $empresaId,
            'cierre_id' => $closureId,
            'empresa_id_filter' => $empresaId,
            'sucursal_id' => $sucursalId,
            'fecha_cierre' => $date,
        ]);
    }

    public function insertRubroSummaries(int $closureId, int $empresaId, int $sucursalId, string $date): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO cierre_resumen_rubros (empresa_id, cierre_diario_id, rubro_id, nombre_rubro, cantidad, total, margen_total)
             SELECT :empresa_id, :cierre_id, p.rubro_id, COALESCE(r.nombre, \'Sin rubro\'),
                    COALESCE(SUM(vd.cantidad), 0), COALESCE(SUM(vd.total), 0),
                    COALESCE(SUM(vd.margen_total), 0)
             FROM venta_detalles vd
             INNER JOIN ventas v ON v.id = vd.venta_id
             INNER JOIN productos p ON p.id = vd.producto_id
             LEFT JOIN rubros r ON r.id = p.rubro_id
             WHERE v.empresa_id = :empresa_id_filter
               AND v.sucursal_id = :sucursal_id
               AND DATE(v.fecha_venta) = :fecha_cierre
               AND v.estado <> \'ANULADA\'
             GROUP BY p.rubro_id, r.nombre'
        );
        $statement->execute([
            'empresa_id' => $empresaId,
            'cierre_id' => $closureId,
            'empresa_id_filter' => $empresaId,
            'sucursal_id' => $sucursalId,
            'fecha_cierre' => $date,
        ]);
    }

    public function insertUserSummaries(int $closureId, int $empresaId, int $sucursalId, string $date): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO cierre_resumen_usuarios (empresa_id, cierre_diario_id, usuario_id, nombre_usuario, cantidad_ventas, total, margen_total, comision_total)
             SELECT :empresa_id, :cierre_id, v.usuario_id, u.nombre, COUNT(v.id),
                    COALESCE(SUM(v.total), 0), COALESCE(SUM(v.margen_total), 0),
                    COALESCE(SUM(v.comision_total), 0)
             FROM ventas v
             INNER JOIN usuarios u ON u.id = v.usuario_id
             WHERE v.empresa_id = :empresa_id_filter
               AND v.sucursal_id = :sucursal_id
               AND DATE(v.fecha_venta) = :fecha_cierre
               AND v.estado <> \'ANULADA\'
             GROUP BY v.usuario_id, u.nombre'
        );
        $statement->execute([
            'empresa_id' => $empresaId,
            'cierre_id' => $closureId,
            'empresa_id_filter' => $empresaId,
            'sucursal_id' => $sucursalId,
            'fecha_cierre' => $date,
        ]);
    }

    public function listClosures(int $empresaId, int $sucursalId, ?string $from, ?string $to): array
    {
        $sql = 'SELECT id, empresa_id, sucursal_id, usuario_id, fecha_cierre, estado,
                       total_ventas, total_descuentos, total_impuestos, total_margen,
                       total_comisiones, cantidad_ventas, cerrado_at
                FROM cierres_diarios
                WHERE empresa_id = :empresa_id AND sucursal_id = :sucursal_id';
        $params = ['empresa_id' => $empresaId, 'sucursal_id' => $sucursalId];

        if ($from !== null) {
            $sql .= ' AND fecha_cierre >= :fecha_desde';
            $params['fecha_desde'] = $from;
        }

        if ($to !== null) {
            $sql .= ' AND fecha_cierre <= :fecha_hasta';
            $params['fecha_hasta'] = $to;
        }

        $sql .= ' ORDER BY fecha_cierre DESC';
        $statement = $this->connection->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    public function detail(int $id, int $empresaId): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT id, empresa_id, sucursal_id, usuario_id, fecha_cierre, estado,
                    total_ventas, total_descuentos, total_impuestos, total_margen,
                    total_comisiones, cantidad_ventas, cerrado_at
             FROM cierres_diarios
             WHERE id = :id AND empresa_id = :empresa_id
             LIMIT 1'
        );
        $statement->execute(['id' => $id, 'empresa_id' => $empresaId]);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    public function summaryPayments(int $closureId): array
    {
        return $this->fetchSummary(
            'SELECT id, empresa_id, cierre_diario_id, metodo_pago_id, metodo_pago_codigo, cantidad_operaciones, total
             FROM cierre_resumen_pagos
             WHERE cierre_diario_id = :cierre_id
             ORDER BY id',
            $closureId
        );
    }

    public function summaryProducts(int $closureId): array
    {
        return $this->fetchSummary(
            'SELECT id, empresa_id, cierre_diario_id, producto_id, codigo_producto, nombre_producto,
                    cantidad, total, margen_total, comision_total
             FROM cierre_resumen_productos
             WHERE cierre_diario_id = :cierre_id
             ORDER BY id',
            $closureId
        );
    }

    public function summaryRubros(int $closureId): array
    {
        return $this->fetchSummary(
            'SELECT id, empresa_id, cierre_diario_id, rubro_id, nombre_rubro, cantidad, total, margen_total
             FROM cierre_resumen_rubros
             WHERE cierre_diario_id = :cierre_id
             ORDER BY id',
            $closureId
        );
    }

    public function summaryUsers(int $closureId): array
    {
        return $this->fetchSummary(
            'SELECT id, empresa_id, cierre_diario_id, usuario_id, nombre_usuario, cantidad_ventas,
                    total, margen_total, comision_total
             FROM cierre_resumen_usuarios
             WHERE cierre_diario_id = :cierre_id
             ORDER BY id',
            $closureId
        );
    }

    private function fetchSummary(string $sql, int $closureId): array
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute(['cierre_id' => $closureId]);

        return $statement->fetchAll();
    }
}
