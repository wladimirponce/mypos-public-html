<?php

declare(strict_types=1);

namespace Mypos\Services;

use DateTimeImmutable;
use DateTimeZone;
use Mypos\Config\Database;
use Mypos\Core\HttpException;
use PDO;
use Throwable;

final class CrmSeguimientoService
{
    private const TEMPLATE_CLIENTE = 'saludo_cliente_mypos_es';
    private const TEMPLATE_VENTA = 'retomar_venta_mypos_es';
    private const TEMPLATE_FALLBACK = 'saludo_inicial_es';

    /** @return array<string, mixed> */
    public function analizar(int $empresaId): array
    {
        $db = Database::connection();

        $conversations = $this->fetchConversations($db, $empresaId);
        $messagesByConv = $this->fetchMessagesByConversation($db, array_column($conversations, 'id'));
        $templates = $this->fetchTemplatesMap($db, $empresaId);
        $ownPhones = $this->fetchOwnPhones($db, $empresaId);
        $saasIndex = $this->buildSaasDirectory($db);

        $seenSaasCompanies = [];
        $items = [];

        $resumen = [
            'total' => 0,
            'clientes_pagando' => 0,
            'clientes_prueba' => 0,
            'clientes_sin_pago' => 0,
            'leads_venta' => 0,
            'excluidos' => 0,
            'dentro_24h' => 0,
            'fuera_24h' => 0,
            'seleccionados' => 0,
        ];

        foreach ($conversations as $conv) {
            $convId = $this->toInt($conv['id'] ?? 0);
            $phone = $this->toStr($conv['phone_number'] ?? '');
            $phoneDigits = $this->digits($phone);
            $phoneTail = $this->tail9($phoneDigits);
            $userName = $this->toStr($conv['user_name'] ?? '');
            $tipoContacto = $this->toStr($conv['tipo_contacto'] ?? '');
            $estadoLead = $this->toStr($conv['estado_lead'] ?? '');
            $primerMensaje = $this->toStr($conv['primer_mensaje'] ?? '');
            $contextSummary = $this->toStr($conv['context_summary'] ?? '');
            $lastActivity = $this->toStr($conv['last_activity'] ?? '');

            $msgs = $messagesByConv[$convId] ?? [];
            $lastInboundTs = 0;
            $lastInboundText = '';
            $allInboundParts = $primerMensaje !== '' ? [$primerMensaje] : [];
            $inboundCount = 0;
            $outboundCount = 0;

            foreach ($msgs as $m) {
                $dir = strtoupper($this->toStr($m['direction'] ?? ''));
                $txt = $this->toStr($m['message_text'] ?? '');
                if ($dir === 'INBOUND') {
                    $inboundCount++;
                    if ($txt !== '') {
                        $allInboundParts[] = $txt;
                        $lastInboundText = $txt;
                    }
                    $ts = strtotime($this->toStr($m['created_at'] ?? ''));
                    if ($ts !== false && $ts > $lastInboundTs) {
                        $lastInboundTs = $ts;
                    }
                } else {
                    $outboundCount++;
                }
            }

            $dentro24h = $lastInboundTs > 0 && (time() - $lastInboundTs) <= 86400;
            $allText = implode("\n", $allInboundParts);

            // 1. Cruce con directorio SaaS real
            $matchedCompany = $this->matchSaasCompany($allText, $phoneTail, $saasIndex);
            $saasEmpresaId = null;
            $saasNombre = null;
            $saasEstadoPago = 'NO_REGISTRADO';
            $saasPlan = null;
            $saasFechaFin = null;
            $saasPagos = 0;
            $matchFuente = null;

            if ($matchedCompany !== null) {
                $saasEmpresaId = $this->toInt($matchedCompany['id'] ?? 0);
                $saasNombre = $this->toStr($matchedCompany['nombre'] ?? '');
                $saasEstadoPago = $this->toStr($matchedCompany['estado_pago'] ?? 'NO_REGISTRADO');
                $saasPlan = $matchedCompany['plan_id'] !== null && $matchedCompany['plan_id'] !== ''
                    ? $this->toStr($matchedCompany['plan_id'])
                    : null;
                $saasFechaFin = $matchedCompany['fecha_fin'] !== null && $matchedCompany['fecha_fin'] !== ''
                    ? $this->toStr($matchedCompany['fecha_fin'])
                    : null;
                $saasPagos = $this->toInt($matchedCompany['pagos_completados'] ?? 0);
                $matchFuente = $this->toStr($matchedCompany['match_fuente'] ?? '');
            }

            // 2. Clasificación y acción sugerida
            if ($saasEstadoPago === 'PAGANDO') {
                $categoria = 'CLIENTE_PAGANDO';
                $accion = 'SALUDO_CLIENTE';
            } elseif ($saasEstadoPago === 'PRUEBA') {
                $categoria = 'CLIENTE_PRUEBA';
                $accion = 'SALUDO_CLIENTE';
            } elseif ($saasEstadoPago === 'VENCIDA' || $saasEstadoPago === 'SIN_SUSCRIPCION') {
                $categoria = 'CLIENTE_SIN_PAGO';
                $accion = 'RETOMAR_VENTA';
            } elseif ($tipoContacto === 'CLIENTE_CAUTIVO') {
                $categoria = 'CLIENTE_SIN_PAGO';
                $accion = 'SALUDO_CLIENTE';
            } else {
                $categoria = 'LEAD_VENTA';
                $accion = 'RETOMAR_VENTA';
            }

            // 3. Reglas de exclusión automática
            $exclusionMotivo = null;
            $isOwnPhone = $phoneTail !== '' && in_array($phoneTail, $ownPhones, true);
            $isOwnerName = stripos($userName, 'wladimir') !== false
                && ($saasEmpresaId === null || $saasEmpresaId === $empresaId);
            $isJobApplication = (bool) preg_match(
                '/\b(postular|curr[ií]culum|\bcv\b|oferta\s+laboral|cargo\s+que\s+est[aá]n\s+ofreciendo)\b/iu',
                $allText
            );

            if ($estadoLead === 'DESCARTADO') {
                $exclusionMotivo = 'Lead marcado como descartado';
            } elseif ($isOwnPhone || $isOwnerName) {
                $exclusionMotivo = 'Número propio / de prueba';
            } elseif ($isJobApplication) {
                $exclusionMotivo = 'Postulación laboral (no es venta)';
            } elseif ($saasEmpresaId !== null && $saasEmpresaId > 0 && isset($seenSaasCompanies[$saasEmpresaId])) {
                $exclusionMotivo = "Teléfono secundario de la misma empresa (#{$saasEmpresaId})";
            }

            if ($exclusionMotivo === null && $saasEmpresaId !== null && $saasEmpresaId > 0) {
                $seenSaasCompanies[$saasEmpresaId] = true;
            }

            $seleccionado = $exclusionMotivo === null;
            $nombreSaludo = $this->cleanGreetingName($userName);

            // 4. Modo de envío y plantilla/texto sugerido
            $modoEnvio = $dentro24h ? 'TEXTO' : 'TEMPLATE';
            $tplCliente = $templates[self::TEMPLATE_CLIENTE] ?? null;
            $tplVenta = $templates[self::TEMPLATE_VENTA] ?? null;
            $tplFallback = $templates[self::TEMPLATE_FALLBACK] ?? null;

            $selectedTpl = $accion === 'SALUDO_CLIENTE'
                ? ($tplCliente ?? $tplFallback)
                : ($tplVenta ?? $tplFallback);

            $textoLibreCliente = "Hola {$nombreSaludo}, te saludamos desde el equipo de MyPOS. ¿Cómo estás y cómo ha funcionado el sistema en tu negocio? Cualquier apoyo que necesites, escríbenos por aquí.";
            $textoLibreVenta = "Hola {$nombreSaludo}, te escribimos desde MyPOS para retomar tu consulta y responder tus dudas sobre nuestros planes y funcionalidades. ¿Te gustaría que coordinemos una demostración breve del sistema?";
            $textoLibre = $accion === 'SALUDO_CLIENTE' ? $textoLibreCliente : $textoLibreVenta;

            $templateId = null;
            $templateName = null;
            $templateDisponible = false;
            $mensajeSugerido = $textoLibre;

            if ($modoEnvio === 'TEMPLATE' && $selectedTpl !== null) {
                $templateId = $this->toInt($selectedTpl['id'] ?? 0);
                $templateName = $this->toStr($selectedTpl['template_name'] ?? '');
                $templateDisponible = $templateId > 0;
                $bodyTpl = $this->toStr($selectedTpl['body_texto'] ?? '');
                $mensajeSugerido = str_replace('{{1}}', $nombreSaludo, $bodyTpl);
            }

            $resumen['total']++;
            if ($dentro24h) {
                $resumen['dentro_24h']++;
            } else {
                $resumen['fuera_24h']++;
            }

            if ($exclusionMotivo !== null) {
                $resumen['excluidos']++;
            } else {
                $resumen['seleccionados']++;
                if ($categoria === 'CLIENTE_PAGANDO') {
                    $resumen['clientes_pagando']++;
                } elseif ($categoria === 'CLIENTE_PRUEBA') {
                    $resumen['clientes_prueba']++;
                } elseif ($categoria === 'CLIENTE_SIN_PAGO') {
                    $resumen['clientes_sin_pago']++;
                } else {
                    $resumen['leads_venta']++;
                }
            }

            $resumenConversacion = $contextSummary !== ''
                ? $contextSummary
                : ($lastInboundText !== '' ? mb_substr($lastInboundText, 0, 220) : mb_substr($primerMensaje, 0, 220));

            $items[] = [
                'conversation_id' => $convId,
                'phone_number' => $phone,
                'user_name' => $userName,
                'nombre_saludo' => $nombreSaludo,
                'tipo_contacto' => $tipoContacto,
                'estado_lead' => $estadoLead,
                'last_activity' => $lastActivity,
                'last_inbound_at' => $lastInboundTs > 0 ? date('Y-m-d H:i:s', $lastInboundTs) : null,
                'mensaje_count' => count($msgs),
                'inbound_count' => $inboundCount,
                'outbound_count' => $outboundCount,
                'dentro_24h' => $dentro24h,
                'saas_empresa_id' => $saasEmpresaId,
                'saas_nombre' => $saasNombre,
                'saas_estado_pago' => $saasEstadoPago,
                'saas_plan' => $saasPlan,
                'saas_fecha_fin' => $saasFechaFin,
                'saas_pagos_completados' => $saasPagos,
                'match_fuente' => $matchFuente,
                'categoria' => $categoria,
                'accion' => $accion,
                'exclusion_motivo' => $exclusionMotivo,
                'seleccionado' => $seleccionado,
                'modo_envio' => $modoEnvio,
                'template_id' => $templateId,
                'template_name' => $templateName,
                'template_disponible' => $templateDisponible,
                'mensaje_sugerido' => $mensajeSugerido,
                'texto_libre_cliente' => $textoLibreCliente,
                'texto_libre_venta' => $textoLibreVenta,
                'resumen_conversacion' => $resumenConversacion,
            ];
        }

        return [
            'resumen' => $resumen,
            'plantillas' => [
                'cliente' => $this->formatTemplateSummary($templates[self::TEMPLATE_CLIENTE] ?? null),
                'venta' => $this->formatTemplateSummary($templates[self::TEMPLATE_VENTA] ?? null),
                'fallback' => $this->formatTemplateSummary($templates[self::TEMPLATE_FALLBACK] ?? null),
            ],
            'items' => $items,
        ];
    }

    /**
     * @param array<int, mixed> $items
     * @return array<string, mixed>
     */
    public function ejecutar(int $empresaId, int $userId, array $items, bool $autoFallbackTemplate = false): array
    {
        if (count($items) === 0) {
            throw new HttpException('No hay destinatarios seleccionados para enviar', 422);
        }

        $db = Database::connection();

        $stmtWA = $db->prepare(
            'SELECT phone_number_id, access_token FROM empresa_whatsapp_config WHERE empresa_id = ? AND activo = 1 LIMIT 1'
        );
        $stmtWA->execute([$empresaId]);
        $wa = $stmtWA->fetch(PDO::FETCH_ASSOC);
        if (!is_array($wa)) {
            throw new HttpException('WhatsApp no está configurado para esta empresa', 400);
        }

        $phoneNumberId = $this->toStr($wa['phone_number_id'] ?? '');
        $accessToken = $this->toStr($wa['access_token'] ?? '');
        if ($phoneNumberId === '' || $accessToken === '') {
            throw new HttpException('Credenciales de WhatsApp incompletas', 400);
        }

        $apiUrl = 'https://graph.facebook.com/v25.0/' . $phoneNumberId . '/messages';
        $templatesById = [];
        $templatesByName = [];
        $stmtT = $db->prepare(
            'SELECT id, nombre, template_name, idioma, body_texto, variables FROM whatsapp_templates WHERE empresa_id = ? AND activo = 1'
        );
        $stmtT->execute([$empresaId]);
        $tplRows = $stmtT->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tplRows as $tRow) {
            $templatesById[$this->toInt($tRow['id'] ?? 0)] = $tRow;
            $tNameLower = strtolower($this->toStr($tRow['template_name'] ?? ''));
            if ($tNameLower !== '') {
                $templatesByName[$tNameLower] = $tRow;
            }
        }

        $stmtConv = $db->prepare(
            'SELECT id, phone_number FROM whatsapp_conversations WHERE id = ? AND empresa_id = ? LIMIT 1'
        );

        $enviados = 0;
        $errores = 0;
        $detalle = [];

        foreach ($items as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            $convId = $this->toInt($rawItem['conversation_id'] ?? 0);
            $accion = $this->toStr($rawItem['accion'] ?? 'RETOMAR_VENTA');
            $modo = strtoupper($this->toStr($rawItem['modo_envio'] ?? 'TEXTO'));
            $texto = trim($this->toStr($rawItem['texto'] ?? ''));
            $templateId = $this->toInt($rawItem['template_id'] ?? 0);
            $nombreSaludo = trim($this->toStr($rawItem['nombre_saludo'] ?? ''));
            $saasEstadoPago = $this->toStr($rawItem['saas_estado_pago'] ?? '');

            if ($convId <= 0) {
                continue;
            }

            $stmtConv->execute([$convId, $empresaId]);
            $conv = $stmtConv->fetch(PDO::FETCH_ASSOC);
            if (!is_array($conv)) {
                $errores++;
                $detalle[] = [
                    'conversation_id' => $convId,
                    'ok' => false,
                    'error' => 'Conversación no encontrada en esta empresa',
                ];
                continue;
            }

            $toPhone = $this->toStr($conv['phone_number'] ?? '');
            $historialTexto = '';

            if ($modo === 'TEMPLATE') {
                $tpl = $templatesById[$templateId] ?? null;
                if ($tpl === null) {
                    $errores++;
                    $detalle[] = [
                        'conversation_id' => $convId,
                        'ok' => false,
                        'error' => 'Plantilla HSM no encontrada o inactiva',
                    ];
                    continue;
                }

                $tplVars = $this->decodeVars($tpl['variables'] ?? null);
                $bodyTpl = $this->toStr($tpl['body_texto'] ?? '');
                $payloadTpl = [
                    'name' => $this->toStr($tpl['template_name'] ?? ''),
                    'language' => ['code' => $this->toStr($tpl['idioma'] ?? 'es')],
                ];
                $bodyLegible = $bodyTpl;

                if (count($tplVars) > 0) {
                    $valor = $nombreSaludo !== '' ? $nombreSaludo : 'estimado/a';
                    $payloadTpl['components'] = [
                        [
                            'type' => 'body',
                            'parameters' => [['type' => 'text', 'text' => $valor]],
                        ],
                    ];
                    $bodyLegible = str_replace('{{1}}', $valor, $bodyLegible);
                }

                $payload = [
                    'messaging_product' => 'whatsapp',
                    'to' => $toPhone,
                    'type' => 'template',
                    'template' => $payloadTpl,
                ];
                $tplNombre = $this->toStr($tpl['nombre'] ?? '');
                $historialTexto = "[Template: {$tplNombre}] {$bodyLegible}";
            } else {
                if ($texto === '') {
                    $errores++;
                    $detalle[] = [
                        'conversation_id' => $convId,
                        'ok' => false,
                        'error' => 'El mensaje de texto está vacío',
                    ];
                    continue;
                }
                $payload = [
                    'messaging_product' => 'whatsapp',
                    'to' => $toPhone,
                    'type' => 'text',
                    'text' => ['body' => mb_substr($texto, 0, 4000)],
                ];
                $historialTexto = $texto;
            }

            $metaResult = $this->sendMetaRequest($apiUrl, $accessToken, $payload);

            // Si era un envío programado en TEXTO y al ejecutarse ya venció la ventana de 24 h (131047),
            // reintentar automáticamente con la plantilla HSM aprobada correspondiente.
            if (!$metaResult['ok'] && $autoFallbackTemplate && $modo === 'TEXTO' && $metaResult['code'] === 131047) {
                $fallbackTpl = $accion === 'SALUDO_CLIENTE'
                    ? ($templatesByName[self::TEMPLATE_CLIENTE] ?? $templatesByName[self::TEMPLATE_FALLBACK] ?? null)
                    : ($templatesByName[self::TEMPLATE_VENTA] ?? $templatesByName[self::TEMPLATE_FALLBACK] ?? null);
                if ($fallbackTpl !== null) {
                    $built = $this->buildTemplatePayload($fallbackTpl, $toPhone, $nombreSaludo);
                    $modo = 'TEMPLATE';
                    $historialTexto = $built['historial'];
                    $metaResult = $this->sendMetaRequest($apiUrl, $accessToken, $built['payload']);
                }
            }

            if ($metaResult['ok']) {
                $enviados++;
                $this->persistOutboundMessage($db, $convId, $userId, $historialTexto);

                if ($accion === 'SALUDO_CLIENTE' && $saasEstadoPago === 'PAGANDO') {
                    $db->prepare(
                        'UPDATE whatsapp_conversations SET last_activity = NOW(), tipo_contacto = "CLIENTE_CAUTIVO", estado_lead = IF(estado_lead="NUEVO","CONTACTADO",estado_lead) WHERE id = ?'
                    )->execute([$convId]);
                } else {
                    $db->prepare(
                        'UPDATE whatsapp_conversations SET last_activity = NOW(), estado_lead = IF(estado_lead="NUEVO","CONTACTADO",estado_lead) WHERE id = ?'
                    )->execute([$convId]);
                }

                $detalle[] = [
                    'conversation_id' => $convId,
                    'phone_number' => $toPhone,
                    'ok' => true,
                    'modo_envio' => $modo,
                ];
            } else {
                $errores++;
                $detalle[] = [
                    'conversation_id' => $convId,
                    'phone_number' => $toPhone,
                    'ok' => false,
                    'error' => $metaResult['error'],
                ];
            }

            usleep(80000);
        }

        return [
            'total' => $enviados + $errores,
            'enviados' => $enviados,
            'errores' => $errores,
            'detalle' => $detalle,
        ];
    }

    /**
     * @param array<int, mixed> $items
     * @return array<string, mixed>
     */
    public function programar(int $empresaId, int $userId, string $programadoParaRaw, array $items, ?string $titulo = null): array
    {
        $cleanItems = [];
        foreach ($items as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            if ($this->toInt($rawItem['conversation_id'] ?? 0) > 0) {
                $cleanItems[] = $rawItem;
            }
        }
        if (count($cleanItems) === 0) {
            throw new HttpException('No hay destinatarios seleccionados para programar', 422);
        }

        $tz = new DateTimeZone((string) (getenv('APP_TIMEZONE') ?: 'America/Santiago'));
        $rawDate = trim(str_replace('T', ' ', $programadoParaRaw));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $rawDate) === 1) {
            $rawDate .= ':00';
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $rawDate, $tz);
        if ($dt === false || $dt->format('Y-m-d H:i:s') !== $rawDate) {
            throw new HttpException('Fecha y hora programada inválida. Usa formato YYYY-MM-DD HH:MM.', 422);
        }
        $now = new DateTimeImmutable('now', $tz);
        if ($dt->getTimestamp() < ($now->getTimestamp() - 60)) {
            throw new HttpException('La fecha y hora programada debe ser futura.', 422);
        }

        $programadoPara = $dt->format('Y-m-d H:i:s');
        $itemsJson = json_encode($cleanItems, JSON_UNESCAPED_UNICODE);
        if ($itemsJson === false) {
            throw new HttpException('No se pudo serializar la lista de destinatarios', 422);
        }

        $cleanTitulo = $titulo !== null ? mb_substr(trim($titulo), 0, 160) : '';
        if ($cleanTitulo === '') {
            $cleanTitulo = 'Seguimiento inteligente (' . count($cleanItems) . ' contactos)';
        }

        $db = Database::connection();
        $this->ensureScheduledTable($db);

        $stmt = $db->prepare(
            'INSERT INTO crm_seguimientos_programados (empresa_id, creado_por, titulo, programado_para, estado, items_json, total)
             VALUES (?, ?, ?, ?, "PENDIENTE", ?, ?)'
        );
        $stmt->execute([$empresaId, $userId, $cleanTitulo, $programadoPara, $itemsJson, count($cleanItems)]);
        $id = (int) $db->lastInsertId();

        return [
            'id' => $id,
            'titulo' => $cleanTitulo,
            'programado_para' => $programadoPara,
            'estado' => 'PENDIENTE',
            'total' => count($cleanItems),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function listarProgramados(int $empresaId): array
    {
        $db = Database::connection();
        $this->ensureScheduledTable($db);

        $stmt = $db->prepare(
            'SELECT id, titulo, programado_para, estado, total, enviados, errores, error_detalle, ejecutado_at, created_at
             FROM crm_seguimientos_programados
             WHERE empresa_id = ?
             ORDER BY FIELD(estado, "PENDIENTE", "PROCESANDO", "ERROR", "COMPLETADO", "CANCELADO"), programado_para ASC, id DESC
             LIMIT 30'
        );
        $stmt->execute([$empresaId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{cancelled: bool, id: int} */
    public function cancelarProgramado(int $empresaId, int $id): array
    {
        if ($id <= 0) {
            throw new HttpException('ID de programación inválido', 400);
        }
        $db = Database::connection();
        $this->ensureScheduledTable($db);

        $stmt = $db->prepare(
            'UPDATE crm_seguimientos_programados SET estado = "CANCELADO" WHERE id = ? AND empresa_id = ? AND estado = "PENDIENTE"'
        );
        $stmt->execute([$id, $empresaId]);
        if ($stmt->rowCount() === 0) {
            throw new HttpException('Programación no encontrada o ya ejecutada', 404);
        }
        return ['cancelled' => true, 'id' => $id];
    }

    /** @return array{procesados: int, enviados: int, errores: int} */
    public function procesarProgramados(?int $onlyEmpresaId = null): array
    {
        $db = Database::connection();
        $this->ensureScheduledTable($db);

        $now = date('Y-m-d H:i:s');
        if ($onlyEmpresaId !== null && $onlyEmpresaId > 0) {
            $stmt = $db->prepare(
                'SELECT id, empresa_id, creado_por, items_json
                 FROM crm_seguimientos_programados
                 WHERE estado = "PENDIENTE" AND programado_para <= ? AND empresa_id = ?
                 ORDER BY programado_para ASC, id ASC
                 LIMIT 20'
            );
            $stmt->execute([$now, $onlyEmpresaId]);
        } else {
            $stmt = $db->prepare(
                'SELECT id, empresa_id, creado_por, items_json
                 FROM crm_seguimientos_programados
                 WHERE estado = "PENDIENTE" AND programado_para <= ?
                 ORDER BY programado_para ASC, id ASC
                 LIMIT 20'
            );
            $stmt->execute([$now]);
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $procesados = 0;
        $totalEnviados = 0;
        $totalErrores = 0;

        $claimStmt = $db->prepare(
            'UPDATE crm_seguimientos_programados SET estado = "PROCESANDO" WHERE id = ? AND estado = "PENDIENTE"'
        );
        $doneStmt = $db->prepare(
            'UPDATE crm_seguimientos_programados
             SET estado = ?, enviados = ?, errores = ?, resultado_json = ?, error_detalle = ?, ejecutado_at = NOW()
             WHERE id = ?'
        );

        foreach ($rows as $row) {
            $jobId = $this->toInt($row['id'] ?? 0);
            $empId = $this->toInt($row['empresa_id'] ?? 0);
            $creadoPor = $this->toInt($row['creado_por'] ?? 0);
            $itemsRaw = json_decode($this->toStr($row['items_json'] ?? '[]'), true);
            $items = is_array($itemsRaw) ? array_values($itemsRaw) : [];

            $claimStmt->execute([$jobId]);
            if ($claimStmt->rowCount() !== 1) {
                continue;
            }

            $procesados++;
            try {
                $res = $this->ejecutar($empId, $creadoPor, $items, true);
                $enviados = $this->toInt($res['enviados'] ?? 0);
                $errores = $this->toInt($res['errores'] ?? 0);
                $estadoFinal = ($enviados === 0 && $errores > 0) ? 'ERROR' : 'COMPLETADO';
                $resJson = json_encode($res['detalle'] ?? [], JSON_UNESCAPED_UNICODE);
                $doneStmt->execute([
                    $estadoFinal,
                    $enviados,
                    $errores,
                    $resJson !== false ? $resJson : null,
                    $errores > 0 ? "Revisa el detalle: {$errores} error(es)" : null,
                    $jobId,
                ]);
                $totalEnviados += $enviados;
                $totalErrores += $errores;
            } catch (Throwable $e) {
                $doneStmt->execute([
                    'ERROR',
                    0,
                    count($items),
                    null,
                    mb_substr($e->getMessage(), 0, 1000),
                    $jobId,
                ]);
                $totalErrores += max(1, count($items));
            }
        }

        return [
            'procesados' => $procesados,
            'enviados' => $totalEnviados,
            'errores' => $totalErrores,
        ];
    }

    private function ensureScheduledTable(PDO $db): void
    {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS crm_seguimientos_programados (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /**
     * @param array<string, mixed> $tpl
     * @return array{payload: array<string, mixed>, historial: string}
     */
    private function buildTemplatePayload(array $tpl, string $toPhone, string $nombreSaludo): array
    {
        $tplVars = $this->decodeVars($tpl['variables'] ?? null);
        $bodyTpl = $this->toStr($tpl['body_texto'] ?? '');
        $payloadTpl = [
            'name' => $this->toStr($tpl['template_name'] ?? ''),
            'language' => ['code' => $this->toStr($tpl['idioma'] ?? 'es')],
        ];
        $bodyLegible = $bodyTpl;

        if (count($tplVars) > 0) {
            $valor = $nombreSaludo !== '' ? $nombreSaludo : 'estimado/a';
            $payloadTpl['components'] = [
                [
                    'type' => 'body',
                    'parameters' => [['type' => 'text', 'text' => $valor]],
                ],
            ];
            $bodyLegible = str_replace('{{1}}', $valor, $bodyLegible);
        }

        $tplNombre = $this->toStr($tpl['nombre'] ?? '');
        return [
            'payload' => [
                'messaging_product' => 'whatsapp',
                'to' => $toPhone,
                'type' => 'template',
                'template' => $payloadTpl,
            ],
            'historial' => "[Template: {$tplNombre}] {$bodyLegible}",
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchConversations(PDO $db, int $empresaId): array
    {
        $stmt = $db->prepare(
            'SELECT id, phone_number, user_name, tipo_contacto, estado_lead, primer_mensaje, context_summary, last_activity
             FROM whatsapp_conversations
             WHERE empresa_id = ?
             ORDER BY last_activity DESC'
        );
        $stmt->execute([$empresaId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    /**
     * @param array<int, mixed> $convIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function fetchMessagesByConversation(PDO $db, array $convIds): array
    {
        $cleanIds = [];
        foreach ($convIds as $rawId) {
            $id = $this->toInt($rawId);
            if ($id > 0) {
                $cleanIds[] = $id;
            }
        }
        if (count($cleanIds) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $stmt = $db->prepare(
            "SELECT conversation_id, direction, message_text, created_at
             FROM whatsapp_messages
             WHERE conversation_id IN ({$placeholders})
             ORDER BY created_at ASC"
        );
        $stmt->execute($cleanIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $grouped = [];
        foreach ($rows as $r) {
            $cid = $this->toInt($r['conversation_id'] ?? 0);
            $grouped[$cid][] = $r;
        }
        return $grouped;
    }

    /** @return array<string, array<string, mixed>> */
    private function fetchTemplatesMap(PDO $db, int $empresaId): array
    {
        $stmt = $db->prepare(
            'SELECT id, nombre, template_name, idioma, categoria, body_texto, variables
             FROM whatsapp_templates
             WHERE empresa_id = ? AND activo = 1'
        );
        $stmt->execute([$empresaId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $row) {
            $name = strtolower($this->toStr($row['template_name'] ?? ''));
            if ($name !== '') {
                $map[$name] = $row;
            }
        }
        return $map;
    }

    /** @return array<int, string> */
    private function fetchOwnPhones(PDO $db, int $empresaId): array
    {
        $phones = [];
        $envHuman = $this->tail9($this->digits((string) (getenv('WHATSAPP_HUMAN_PHONE') ?: '56958359190')));
        if ($envHuman !== '') {
            $phones[] = $envHuman;
        }

        try {
            $stmt = $db->prepare(
                'SELECT whatsapp_numero FROM agente_alertas_config WHERE empresa_id = ? AND whatsapp_numero IS NOT NULL AND whatsapp_numero <> ""'
            );
            $stmt->execute([$empresaId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $t = $this->tail9($this->digits($this->toStr($r['whatsapp_numero'] ?? '')));
                if ($t !== '' && !in_array($t, $phones, true)) {
                    $phones[] = $t;
                }
            }
        } catch (Throwable) {
            // tabla opcional
        }

        return $phones;
    }

    /**
     * @return array{by_id: array<int, array<string, mixed>>, by_email: array<string, int>, by_phone: array<string, int>}
     */
    private function buildSaasDirectory(PDO $db): array
    {
        $byId = [];
        $byEmail = [];
        $byPhone = [];

        try {
            $sql = "SELECT
                        e.id,
                        e.razon_social,
                        e.nombre_fantasia,
                        e.email,
                        e.telefono,
                        es.plan_id,
                        es.estado AS suscripcion_estado,
                        es.fecha_fin AS suscripcion_fin,
                        COALESCE(p.pagos_completados, 0) AS pagos_completados
                    FROM empresas e
                    LEFT JOIN empresas_suscripcion es ON es.empresa_id = e.id
                    LEFT JOIN (
                        SELECT empresa_id, COUNT(*) AS pagos_completados
                        FROM suscripciones_ordenes
                        WHERE estado = 'completado'
                        GROUP BY empresa_id
                    ) p ON p.empresa_id = e.id";
            $rows = $db->query($sql);
            if ($rows !== false) {
                foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $eid = $this->toInt($r['id'] ?? 0);
                    if ($eid <= 0) {
                        continue;
                    }
                    $estadoSusc = strtolower($this->toStr($r['suscripcion_estado'] ?? ''));
                    $fechaFin = $this->toStr($r['suscripcion_fin'] ?? '');
                    $pagos = $this->toInt($r['pagos_completados'] ?? 0);
                    $finTs = $fechaFin !== '' ? strtotime($fechaFin) : false;

                    if ($estadoSusc === '') {
                        $estadoPago = 'SIN_SUSCRIPCION';
                    } elseif ($estadoSusc === 'activa' && $finTs !== false && $finTs > time()) {
                        $estadoPago = $pagos > 0 ? 'PAGANDO' : 'PRUEBA';
                    } else {
                        $estadoPago = 'VENCIDA';
                    }

                    $razon = trim($this->toStr($r['razon_social'] ?? ''));
                    $fantasia = trim($this->toStr($r['nombre_fantasia'] ?? ''));
                    $byId[$eid] = [
                        'id' => $eid,
                        'nombre' => $razon !== '' ? $razon : $fantasia,
                        'plan_id' => $r['plan_id'] ?? null,
                        'fecha_fin' => $fechaFin !== '' ? $fechaFin : null,
                        'pagos_completados' => $pagos,
                        'estado_pago' => $estadoPago,
                    ];

                    $email = strtolower(trim($this->toStr($r['email'] ?? '')));
                    if ($email !== '') {
                        $byEmail[$email] = $eid;
                    }
                    $tail = $this->tail9($this->digits($this->toStr($r['telefono'] ?? '')));
                    if ($tail !== '') {
                        $byPhone[$tail] = $eid;
                    }
                }
            }
        } catch (Throwable) {
            return ['by_id' => [], 'by_email' => [], 'by_phone' => []];
        }

        // Complementar con correos de usuarios de cada empresa
        try {
            $resUsr = $db->query(
                'SELECT eu.empresa_id, u.email FROM empresa_usuarios eu JOIN usuarios u ON u.id = eu.usuario_id WHERE u.email IS NOT NULL AND u.email <> ""'
            );
            if ($resUsr !== false) {
                foreach ($resUsr->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $eid = $this->toInt($r['empresa_id'] ?? 0);
                    $email = strtolower(trim($this->toStr($r['email'] ?? '')));
                    if ($eid > 0 && $email !== '' && isset($byId[$eid]) && !isset($byEmail[$email])) {
                        $byEmail[$email] = $eid;
                    }
                }
            }
        } catch (Throwable) {
            // tabla opcional
        }

        // Complementar con teléfonos de sucursales
        try {
            $resSuc = $db->query(
                'SELECT empresa_id, telefono FROM sucursales WHERE telefono IS NOT NULL AND telefono <> ""'
            );
            if ($resSuc !== false) {
                foreach ($resSuc->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $eid = $this->toInt($r['empresa_id'] ?? 0);
                    $tail = $this->tail9($this->digits($this->toStr($r['telefono'] ?? '')));
                    if ($eid > 0 && $tail !== '' && isset($byId[$eid]) && !isset($byPhone[$tail])) {
                        $byPhone[$tail] = $eid;
                    }
                }
            }
        } catch (Throwable) {
            // tabla opcional
        }

        // Complementar con teléfonos de alertas de agente
        try {
            $resAg = $db->query(
                'SELECT empresa_id, whatsapp_numero FROM agente_alertas_config WHERE whatsapp_numero IS NOT NULL AND whatsapp_numero <> ""'
            );
            if ($resAg !== false) {
                foreach ($resAg->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $eid = $this->toInt($r['empresa_id'] ?? 0);
                    $tail = $this->tail9($this->digits($this->toStr($r['whatsapp_numero'] ?? '')));
                    if ($eid > 0 && $tail !== '' && isset($byId[$eid]) && !isset($byPhone[$tail])) {
                        $byPhone[$tail] = $eid;
                    }
                }
            }
        } catch (Throwable) {
            // tabla opcional
        }

        // Complementar con whatsapp_verifications si existe vínculo
        try {
            $resVer = $db->query(
                'SELECT empresa_id, telefono FROM whatsapp_verifications WHERE estado = "verificado" AND telefono IS NOT NULL AND telefono <> ""'
            );
            if ($resVer !== false) {
                foreach ($resVer->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $eid = $this->toInt($r['empresa_id'] ?? 0);
                    $tail = $this->tail9($this->digits($this->toStr($r['telefono'] ?? '')));
                    if ($eid > 0 && $tail !== '' && isset($byId[$eid]) && !isset($byPhone[$tail])) {
                        $byPhone[$tail] = $eid;
                    }
                }
            }
        } catch (Throwable) {
            // columna empresa_id puede no existir
        }

        return ['by_id' => $byId, 'by_email' => $byEmail, 'by_phone' => $byPhone];
    }

    /**
     * @param array{by_id: array<int, array<string, mixed>>, by_email: array<string, int>, by_phone: array<string, int>} $index
     * @return array<string, mixed>|null
     */
    private function matchSaasCompany(string $allText, string $phoneTail, array $index): ?array
    {
        // 1. Ticket de soporte: "(#37)"
        if (preg_match('/\(#(\d+)\)/', $allText, $m)) {
            $eid = (int) $m[1];
            if (isset($index['by_id'][$eid])) {
                $company = $index['by_id'][$eid];
                $company['match_fuente'] = 'ticket_empresa_id';
                return $company;
            }
        }

        // 2. Correo mencionado en los mensajes
        if (preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $allText, $mEmails)) {
            foreach ($mEmails[0] as $rawEmail) {
                $email = strtolower(trim($rawEmail));
                if (isset($index['by_email'][$email])) {
                    $eid = $index['by_email'][$email];
                    if (isset($index['by_id'][$eid])) {
                        $company = $index['by_id'][$eid];
                        $company['match_fuente'] = 'email_en_mensaje';
                        return $company;
                    }
                }
            }
        }

        // 3. Últimos 9 dígitos del teléfono
        if ($phoneTail !== '' && isset($index['by_phone'][$phoneTail])) {
            $eid = $index['by_phone'][$phoneTail];
            if (isset($index['by_id'][$eid])) {
                $company = $index['by_id'][$eid];
                $company['match_fuente'] = 'telefono';
                return $company;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, error: string, code: int}
     */
    private function sendMetaRequest(string $apiUrl, string $accessToken, array $payload): array
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return ['ok' => false, 'error' => 'No se pudo serializar el payload', 'code' => 0];
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$accessToken}\r\n",
                'content' => $encoded,
                'ignore_errors' => true,
                'timeout' => 15,
            ],
        ]);

        set_error_handler(static fn (): bool => true, E_WARNING);
        $result = file_get_contents($apiUrl, false, $ctx);
        restore_error_handler();

        if ($result === false) {
            return ['ok' => false, 'error' => 'Sin respuesta de Meta Cloud API', 'code' => 0];
        }

        $decoded = json_decode($result, true);
        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $code = $this->toInt($decoded['error']['code'] ?? 0);
            $msg = $this->toStr($decoded['error']['message'] ?? 'Error de Meta');
            if ($code === 131047) {
                return ['ok' => false, 'error' => 'Ventana de 24 h vencida (requiere plantilla HSM aprobada)', 'code' => 131047];
            }
            return ['ok' => false, 'error' => $code > 0 ? "Meta ({$code}): {$msg}" : $msg, 'code' => $code];
        }

        return ['ok' => true, 'error' => '', 'code' => 0];
    }

    private function persistOutboundMessage(PDO $db, int $convId, int $userId, string $messageText): void
    {
        try {
            $db->prepare(
                'INSERT INTO whatsapp_messages (conversation_id, direction, respondido_por, message_text) VALUES (?, "OUTBOUND", ?, ?)'
            )->execute([$convId, $userId, $messageText]);
        } catch (Throwable) {
            $db->prepare(
                'INSERT INTO whatsapp_messages (conversation_id, direction, message_text) VALUES (?, "OUTBOUND", ?)'
            )->execute([$convId, $messageText]);
        }
    }

    /**
     * @param array<string, mixed>|null $tpl
     * @return array<string, mixed>|null
     */
    private function formatTemplateSummary(?array $tpl): ?array
    {
        if ($tpl === null) {
            return null;
        }
        return [
            'id' => $this->toInt($tpl['id'] ?? 0),
            'nombre' => $this->toStr($tpl['nombre'] ?? ''),
            'template_name' => $this->toStr($tpl['template_name'] ?? ''),
            'idioma' => $this->toStr($tpl['idioma'] ?? 'es'),
            'categoria' => $this->toStr($tpl['categoria'] ?? 'UTILITY'),
            'body_texto' => $this->toStr($tpl['body_texto'] ?? ''),
            'variables' => $this->decodeVars($tpl['variables'] ?? null),
        ];
    }

    /** @return array<int, string> */
    private function decodeVars(mixed $raw): array
    {
        if (is_array($raw)) {
            $out = [];
            foreach ($raw as $v) {
                $out[] = $this->toStr($v);
            }
            return $out;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $out = [];
                foreach ($decoded as $v) {
                    $out[] = $this->toStr($v);
                }
                return $out;
            }
        }
        return [];
    }

    private function cleanGreetingName(string $raw): string
    {
        $clean = preg_replace('/[^\p{L}\s]/u', ' ', $raw);
        $clean = trim(preg_replace('/\s+/', ' ', $clean ?? '') ?? '');
        if ($clean === '') {
            return 'estimado/a';
        }
        $parts = explode(' ', $clean);
        $first = trim($parts[0]);
        if ($first === '' || mb_strlen($first) < 2) {
            return 'estimado/a';
        }
        return mb_convert_case(mb_strtolower($first, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    private function tail9(string $digits): string
    {
        if (strlen($digits) >= 9) {
            return substr($digits, -9);
        }
        return $digits;
    }

    private function toStr(mixed $val): string
    {
        if (is_string($val)) {
            return $val;
        }
        if (is_int($val) || is_float($val) || is_bool($val)) {
            return (string) $val;
        }
        return '';
    }

    private function toInt(mixed $val): int
    {
        if (is_int($val)) {
            return $val;
        }
        if (is_numeric($val)) {
            return (int) $val;
        }
        return 0;
    }
}
