-- Migración 105: Plantillas HSM en español para seguimiento inteligente desde CRM
-- Idempotente y compatible con utf8mb4_unicode_ci (UTF-8 sin BOM)

INSERT INTO whatsapp_templates
    (empresa_id, nombre, template_name, idioma, categoria, header_texto, body_texto, footer_texto, variables, activo)
SELECT
    e.id,
    'Saludo cliente MyPOS',
    'saludo_cliente_mypos_es',
    'es',
    'MARKETING',
    NULL,
    'Hola {{1}}, te saludamos desde el equipo de MyPOS. Queríamos saber cómo estás y cómo ha funcionado el sistema en tu negocio. Si necesitas apoyo en algo, escríbenos por aquí.',
    'Responde este mensaje para conversar.',
    '["nombre"]',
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
    variables = VALUES(variables),
    activo = 1;

INSERT INTO whatsapp_templates
    (empresa_id, nombre, template_name, idioma, categoria, header_texto, body_texto, footer_texto, variables, activo)
SELECT
    e.id,
    'Retomar venta MyPOS',
    'retomar_venta_mypos_es',
    'es',
    'MARKETING',
    NULL,
    'Hola {{1}}, te escribimos desde MyPOS para retomar tu consulta sobre nuestro punto de venta con boleta y factura electrónica SII. ¿Te gustaría coordinar una demostración o resolver alguna duda?',
    'Responde este mensaje para continuar.',
    '["nombre"]',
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
    variables = VALUES(variables),
    activo = 1;
