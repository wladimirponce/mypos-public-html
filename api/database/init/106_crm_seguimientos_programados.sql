-- Migración 106: Cola de seguimientos inteligentes programados por fecha y hora en CRM
-- Idempotente y compatible con utf8mb4_unicode_ci (UTF-8 sin BOM)

CREATE TABLE IF NOT EXISTS crm_seguimientos_programados (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    empresa_id      BIGINT UNSIGNED NOT NULL,
    creado_por      BIGINT UNSIGNED NOT NULL,
    titulo          VARCHAR(160)    NULL DEFAULT NULL,
    programado_para DATETIME        NOT NULL,
    estado          ENUM('PENDIENTE','PROCESANDO','COMPLETADO','ERROR','CANCELADO') NOT NULL DEFAULT 'PENDIENTE',
    items_json      LONGTEXT        NOT NULL,
    total           INT             NOT NULL DEFAULT 0,
    enviados        INT             NOT NULL DEFAULT 0,
    errores         INT             NOT NULL DEFAULT 0,
    resultado_json  LONGTEXT        NULL DEFAULT NULL,
    error_detalle   TEXT            NULL DEFAULT NULL,
    ejecutado_at    DATETIME        NULL DEFAULT NULL,
    created_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_csp_empresa_estado (empresa_id, estado, programado_para),
    KEY idx_csp_pendientes (estado, programado_para),
    CONSTRAINT fk_csp_empresa FOREIGN KEY (empresa_id) REFERENCES empresas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
