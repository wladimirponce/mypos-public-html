-- Flete de la compra repartido en el costo de los productos.
--
-- PROBLEMA QUE CIERRA
-- Un minimarket que compra en Santiago con su propia camioneta paga combustible,
-- peajes o un flete aparte de la factura. Ese gasto no llegaba al costo de los
-- productos: el margen y la utilidad salían más altos que los reales.
--
-- La factura no cambia: neto, IVA, total, Libro de Compras y precio observado del
-- proveedor siguen siendo los del documento. El flete solo sube el costo real que
-- alimenta productos.costo_actual, los movimientos de stock y los lotes.

ALTER TABLE compras
    ADD COLUMN IF NOT EXISTS flete_monto BIGINT NOT NULL DEFAULT 0 AFTER total,
    ADD COLUMN IF NOT EXISTS flete_criterio VARCHAR(10) NOT NULL DEFAULT 'VALOR' AFTER flete_monto;

-- flete_asignado: pesos del flete que le tocaron a la línea.
-- costo_real_unitario: costo_unitario + flete_asignado / cantidad. 0 en líneas
-- anteriores a esta migración (equivale a costo_unitario).
ALTER TABLE compra_detalles
    ADD COLUMN IF NOT EXISTS flete_asignado BIGINT NOT NULL DEFAULT 0 AFTER total,
    ADD COLUMN IF NOT EXISTS costo_real_unitario BIGINT NOT NULL DEFAULT 0 AFTER flete_asignado;

INSERT IGNORE INTO schema_migrations (migration) VALUES ('102_compras_flete');
