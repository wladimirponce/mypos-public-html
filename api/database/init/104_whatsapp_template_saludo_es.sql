-- Migración 104: Desactivar hello_world en inglés y registrar saludo_inicial_es en español
-- Idempotente y compatible con utf8mb4_unicode_ci (UTF-8 sin BOM)

UPDATE whatsapp_templates
SET activo = 0
WHERE template_name = 'hello_world';

INSERT INTO whatsapp_templates
    (empresa_id, nombre, template_name, idioma, categoria, header_texto, body_texto, footer_texto, variables, activo)
SELECT
    e.id,
    'Saludo inicial',
    'saludo_inicial_es',
    'es',
    'UTILITY',
    NULL,
    'Hola, te escribimos desde MyPOS para retomar tu consulta. ¿En qué podemos ayudarte hoy?',
    'Responde este mensaje para continuar.',
    NULL,
    1
FROM empresas e
WHERE EXISTS (
    SELECT 1 FROM empresa_whatsapp_config ewc
    WHERE ewc.empresa_id = e.id AND ewc.activo = 1
)
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    idioma = VALUES(idioma),
    categoria = VALUES(categoria),
    body_texto = VALUES(body_texto),
    footer_texto = VALUES(footer_texto),
    variables = NULL,
    activo = 1;
