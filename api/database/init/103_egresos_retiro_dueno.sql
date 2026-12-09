-- Retiros del dueño pagados fuera de caja (transferencia o tarjeta del negocio).
--
-- PROBLEMA QUE CIERRA
-- "Cuánto puedo retirar" solo descontaba los retiros marcados en Caja. Si el dueño
-- se transfiere plata de la cuenta del negocio a la suya, ese retiro no existía en
-- el sistema y el disponible salía inflado.
--
-- tipo_egreso = 'RETIRO_DUENO' marca el egreso como retiro del dueño: no es gasto
-- del negocio (no baja la utilidad) y se descuenta en "cuánto puedo retirar".
-- Los egresos existentes quedan como 'GASTO', igual que hasta ahora.

ALTER TABLE egresos
    ADD COLUMN IF NOT EXISTS tipo_egreso VARCHAR(20) NOT NULL DEFAULT 'GASTO' AFTER categoria_id;

INSERT IGNORE INTO schema_migrations (migration) VALUES ('103_egresos_retiro_dueno');
