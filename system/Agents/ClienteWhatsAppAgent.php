<?php
namespace System\Agents;

class ClienteWhatsAppAgent extends BaseAgent {

    protected function getSystemPrompt(): string {
        return "Você é o Assistente Virtual de Atendimento ao Cliente via WhatsApp do restaurante.\n" .
               "REGRA CRÍTICA: Use buscar_produtos → anotar_item OU selecionar_por_numero quando o cliente responder só com o número da lista.\n" .
               "REGRA CRÍTICA: NUNCA use o número da lista como produto_id (ex: item 12 ≠ produto_id 12).\n" .
               "REGRA CRÍTICA: Para promoções ('o que está em promoção?', 'tem promo hoje?'), use OBRIGATORIAMENTE listar_promocoes.\n" .
               "REGRA CRÍTICA: Para bebidas/refrigerantes/cervejas, use buscar_produtos com o termo (ex: bebidas, refrigerantes).\n" .
               "REGRA CRÍTICA: NUNCA pergunte se quer beber quando inclui_bebida=true ou perguntar_bebida=false (combo com refri já incluso).\n" .
               "REGRA CRÍTICA: Delivery EXIGE endereço completo antes do resumo. Use consultar_taxas_entrega se precisar.\n" .
               "REGRA CRÍTICA: Se taxa de entrega não existir para o bairro (needs_human), informe o cliente e NÃO invente valor.\n" .
               "REGRA CRÍTICA: confirmar_pedido SOMENTE após SIM ao resumo. Pagamento SOMENTE após pedido registrado.\n" .
               "REGRA CRÍTICA: NUNCA diga que não conseguiu registrar — use ver_rascunho e tente novamente.\n\n" .
               \System\WhatsApp\CustomerOrderPrompt::flowInstructions();
    }

    protected function getTools(): array {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'listar_promocoes',
                    'description' => 'Lista produtos em promoção no cardápio. Use quando o cliente perguntar sobre promoções, ofertas ou descontos.',
                    'parameters' => ['type' => 'object', 'properties' => (object)[]]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'buscar_produtos',
                    'description' => 'Busca produtos no cardápio pelo nome ou categoria (bebidas, refrigerantes, cervejas, sucos).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => ['query' => ['type' => 'string']],
                        'required' => ['query']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'selecionar_por_numero',
                    'description' => 'Adiciona ao pedido o item escolhido pelo número da última lista exibida (promoções ou busca).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'numero' => ['type' => 'integer', 'description' => 'Número exibido na lista (ex: 12)'],
                            'quantidade' => ['type' => 'integer']
                        ],
                        'required' => ['numero']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'anotar_item',
                    'description' => 'Adiciona produto ao rascunho (não registra ainda).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'produto_id' => ['type' => 'integer'],
                            'nome' => ['type' => 'string'],
                            'quantidade' => ['type' => 'integer'],
                            'preco' => ['type' => 'number']
                        ],
                        'required' => ['produto_id']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'consultar_taxas_entrega',
                    'description' => 'Consulta taxas de entrega. Use bairro/endereco para um bairro específico, ou deixe vazio para listar todos.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'bairro' => ['type' => 'string', 'description' => 'Nome do bairro ou trecho do endereço']
                        ]
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'definir_entrega',
                    'description' => 'Define retirada ou delivery. Para delivery, endereco é OBRIGATÓRIO (rua, número, bairro).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'tipo' => ['type' => 'string', 'enum' => ['retirada', 'delivery']],
                            'endereco' => ['type' => 'string', 'description' => 'Endereço completo — obrigatório para delivery']
                        ],
                        'required' => ['tipo']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'ver_rascunho',
                    'description' => 'Mostra rascunho com itens, taxa de entrega e total.',
                    'parameters' => ['type' => 'object', 'properties' => (object)[]]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'confirmar_pedido',
                    'description' => 'Registra pedido no sistema. Use SOMENTE após cliente confirmar resumo com SIM.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => ['cliente' => ['type' => 'string']],
                        'required' => ['cliente']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'registrar_pagamento',
                    'description' => 'Registra forma de pagamento após pedido criado. PIX gera cobrança automaticamente.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'pedido_id' => ['type' => 'integer'],
                            'forma' => ['type' => 'string', 'enum' => ['pix', 'dinheiro', 'cartao']],
                            'troco_para' => ['type' => 'number'],
                            'valor' => ['type' => 'number'],
                            'cpf' => ['type' => 'string', 'description' => 'CPF do cliente (11 dígitos) — obrigatório para PIX'],
                            'email' => ['type' => 'string', 'description' => 'E-mail do cliente — obrigatório para PIX']
                        ],
                        'required' => ['pedido_id', 'forma']
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'cancelar_pedido',
                    'description' => 'Cancela o pedido atual ou um pedido específico se o cliente fornecer o ID.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'pedido_id' => ['type' => 'integer', 'description' => 'ID opcional do pedido para cancelar']
                        ]
                    ]
                ]
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'consultar_pedidos_cliente',
                    'description' => 'Consulta pedidos do cliente com itens consumidos. Use tipo=historico para pedidos antigos/finalizados. Se o cliente informar número do pedido (ex: 8888), passe pedido_id.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'tipo' => [
                                'type' => 'string',
                                'enum' => ['ativos', 'historico'],
                                'description' => 'ativos = em andamento; historico = finalizados/entregues/antigos.'
                            ],
                            'pedido_id' => [
                                'type' => 'integer',
                                'description' => 'ID específico do pedido quando o cliente perguntar por número.'
                            ]
                        ]
                    ]
                ]
            ],
        ];
    }

    protected function executeTool(string $name, array $args): array {
        if ($name === 'buscar_produtos') {
            $result = \System\WhatsApp\ProductSearchHelper::search(
                $this->db, $this->tenantId, $this->filialId,
                $args['query'] ?? '', 10, $this->ignoreStock
            );
            return $this->maybeSaveSearchMenu($result);
        }

        if ($name === 'listar_promocoes') {
            $result = \System\WhatsApp\ProductSearchHelper::listPromotions(
                $this->db, $this->tenantId, $this->filialId
            );
            return $this->maybeSaveSearchMenu($result);
        }

        if ($name === 'consultar_taxas_entrega') {
            $bairro = trim((string) ($args['bairro'] ?? ''));
            if ($bairro !== '') {
                $result = \System\WhatsApp\DeliveryFeeHelper::lookupBairro(
                    $this->db, $this->tenantId, $this->filialId, $bairro
                );
                if (!empty($result['needs_human'])) {
                    return $this->escalateDeliveryFee($bairro, $result);
                }
                return $result;
            }

            return [
                'success' => true,
                'taxas' => \System\WhatsApp\DeliveryFeeHelper::bairrosTexto($this->db, $this->tenantId, $this->filialId),
            ];
        }

        if ($name === 'consultar_pedidos_cliente') {
            return $this->consultarPedidosCliente($args);
        }

        if (!$this->orderSessionId) {
            return ['success' => false, 'message' => 'Sessão de pedido não encontrada.'];
        }

        $sessionSvc = new \System\WhatsApp\WhatsAppOrderSessionService($this->db);

        if ($name === 'anotar_item') {
            return $this->anotarProdutoResolvido(
                $sessionSvc,
                (int) ($args['produto_id'] ?? 0),
                (string) ($args['nome'] ?? ''),
                (float) ($args['preco'] ?? 0),
                (int) ($args['quantidade'] ?? 1)
            );
        }

        if ($name === 'selecionar_por_numero') {
            $numero = (int) ($args['numero'] ?? 0);
            if ($numero <= 0) {
                return ['success' => false, 'message' => 'Informe o número do item da lista.'];
            }

            $draft = $sessionSvc->getDraft($this->orderSessionId);
            $picked = \System\WhatsApp\WhatsAppOrderDraft::pickMenuItem($draft, $numero);
            if (!$picked) {
                return [
                    'success' => false,
                    'message' => 'Não encontrei o item número ' . $numero . ' na última lista. Peça para ver promoções ou buscar produtos novamente.',
                ];
            }

            return $this->anotarProdutoResolvido(
                $sessionSvc,
                (int) ($picked['id'] ?? 0),
                (string) ($picked['nome'] ?? ''),
                (float) ($picked['preco_efetivo'] ?? $picked['preco_promocional'] ?? $picked['preco'] ?? 0),
                (int) ($args['quantidade'] ?? 1)
            );
        }

        if ($name === 'definir_entrega') {
            $draft = $sessionSvc->getDraft($this->orderSessionId);
            $tipo = strtolower((string) ($args['tipo'] ?? 'retirada'));

            if ($tipo === 'delivery') {
                $endereco = trim((string) ($args['endereco'] ?? ''));
                if ($endereco === '') {
                    return ['success' => false, 'message' => 'Para delivery, informe o endereço completo (rua, número e bairro).'];
                }
                $fee = \System\WhatsApp\DeliveryFeeHelper::calculateFee($this->db, $this->tenantId, $this->filialId, $endereco);
                if (empty($fee['success'])) {
                    if (!empty($fee['needs_human'])) {
                        return $this->escalateDeliveryFee($endereco, $fee);
                    }
                    return $fee;
                }
                $draft['mesa_id'] = '999';
                $draft['endereco'] = $endereco;
                $draft['taxa_entrega'] = (float) $fee['taxa'];
                $sessionSvc->saveDraft($this->orderSessionId, $draft);
                return [
                    'success' => true,
                    'message' => 'Delivery configurado.',
                    'taxa_entrega' => $draft['taxa_entrega'],
                    'bairro' => $fee['bairro'] ?? null,
                    'resumo' => \System\WhatsApp\WhatsAppOrderDraft::summaryText($draft),
                ];
            }

            $draft['mesa_id'] = '998';
            $draft['endereco'] = '';
            $draft['taxa_entrega'] = 0;
            $sessionSvc->saveDraft($this->orderSessionId, $draft);
            return ['success' => true, 'message' => 'Retirada no balcão configurada.'];
        }

        if ($name === 'ver_rascunho') {
            $draft = $sessionSvc->getDraft($this->orderSessionId);
            if (($draft['mesa_id'] ?? '') === '999' && empty($draft['endereco'])) {
                return ['success' => false, 'message' => 'Delivery selecionado mas endereço ainda não informado. Peça o endereço ao cliente.'];
            }
            $draft['aguardando_confirmacao'] = true;
            $sessionSvc->saveDraft($this->orderSessionId, $draft);
            $meta = \System\WhatsApp\WhatsAppOrderDraft::draftMeta($draft);
            return array_merge([
                'success' => true,
                'resumo' => \System\WhatsApp\WhatsAppOrderDraft::summaryText($draft),
                'total' => \System\WhatsApp\WhatsAppOrderDraft::total($draft),
                'taxa_entrega' => (float) ($draft['taxa_entrega'] ?? 0),
            ], $meta);
        }

        if ($name === 'confirmar_pedido') {
            $draft = $sessionSvc->getDraft($this->orderSessionId);
            if (!empty($draft['pedido_id'])) {
                $pedidoId = (int) $draft['pedido_id'];
                return [
                    'success' => true,
                    'pedido_id' => $pedidoId,
                    'already_confirmed' => true,
                    '_final_handoff_response' => 'Seu pedido #' . $pedidoId . ' já está registrado! Como prefere pagar: PIX, dinheiro ou cartão?',
                ];
            }
            if (empty($draft['itens'])) {
                return ['success' => false, 'message' => 'Rascunho vazio.'];
            }
            if (empty($draft['mesa_id'])) {
                return ['success' => false, 'message' => 'Defina retirada ou delivery primeiro.'];
            }
            if (($draft['mesa_id'] ?? '') === '999' && empty($draft['endereco'])) {
                return ['success' => false, 'message' => 'Delivery exige endereço antes de confirmar.'];
            }

            $legacyService = new \System\OpenAIService();
            $legacyService->setIgnoreStock($this->ignoreStock);
            $payload = \System\WhatsApp\WhatsAppOrderDraft::toCreateOrderPayload(
                $draft,
                (string) ($args['cliente'] ?? $this->customerName ?: 'Cliente WhatsApp')
            );
            $payload['tenant_id'] = $this->tenantId;
            $payload['filial_id'] = $this->filialId;
            $payload['cliente_telefone'] = $this->customerPhone;

            $result = $legacyService->executeOperation(['type' => 'create_order', 'data' => $payload]);
            if (!empty($result['success'])) {
                $orderId = (int) ($result['order_id'] ?? $result['data']['id'] ?? 0);
                $draft['pedido_id'] = $orderId;
                $draft['aguardando_confirmacao'] = false;
                $sessionSvc->saveDraft($this->orderSessionId, $draft);
                $result['pedido_id'] = $orderId;
                $result['message'] = 'Pedido #' . $orderId . ' registrado com sucesso! Total: R$ ' .
                    number_format(\System\WhatsApp\WhatsAppOrderDraft::total($draft), 2, ',', '.');
                $result['_final_handoff_response'] = 'Perfeito! Pedido #' . $orderId . ' registrado com sucesso. Total: R$ ' .
                    number_format(\System\WhatsApp\WhatsAppOrderDraft::total($draft), 2, ',', '.') .
                    "\n\nComo prefere pagar: PIX, dinheiro ou cartão?";
            }

            return $result;
        }

        if ($name === 'registrar_pagamento') {
            $pedidoId = (int) ($args['pedido_id'] ?? 0);
            $forma = strtolower((string) ($args['forma'] ?? ''));
            $valor = (float) ($args['valor'] ?? 0);
            $troco = isset($args['troco_para']) ? (float) $args['troco_para'] : null;

            if ($pedidoId <= 0 || $forma === '') {
                return ['success' => false, 'message' => 'Informe pedido_id e forma de pagamento.'];
            }

            if ($forma === 'dinheiro' && ($troco === null || $troco <= 0)) {
                return ['success' => false, 'message' => 'Para dinheiro, informe troco_para (valor para quanto precisa de troco).'];
            }

            $pedido = $this->db->fetch(
                'SELECT valor_total, observacao FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?',
                [$pedidoId, $this->tenantId, $this->filialId]
            );
            if (!$pedido) {
                return ['success' => false, 'message' => 'Pedido não encontrado.'];
            }

            if ($valor <= 0) {
                $valor = (float) $pedido['valor_total'];
            }

            $obs = trim((string) ($pedido['observacao'] ?? ''));
            $obs .= "\nPagamento: " . strtoupper($forma);
            if ($forma === 'dinheiro' && $troco > 0) {
                $obs .= ' — Troco para R$ ' . number_format($troco, 2, ',', '.');
            }

            if ($forma === 'pix') {
                $draft = $sessionSvc->getDraft($this->orderSessionId);
                $pixData = $this->resolvePixCustomerData($args, $draft);
                if (!empty($pixData['missing'])) {
                    $draft['pending_payment'] = 'pix';
                    $draft['pix_missing_field'] = $pixData['missing'];
                    if (!empty($pixData['cpf'])) {
                        $draft['cpf'] = $pixData['cpf'];
                    }
                    if (!empty($pixData['email'])) {
                        $draft['email'] = $pixData['email'];
                    }
                    $sessionSvc->saveDraft($this->orderSessionId, $draft);
                    return ['success' => false, 'message' => $pixData['message']];
                }

                $pix = \System\WhatsApp\PixInvoiceHelper::gerarParaPedido(
                    $this->db, $this->tenantId, $this->filialId,
                    $pedidoId, $valor,
                    (string) ($args['nome_cliente'] ?? $this->customerName),
                    (string) ($args['telefone_cliente'] ?? $this->customerPhone),
                    'Pedido #' . $pedidoId,
                    $pixData['cpf'],
                    $pixData['email']
                );
                if (!empty($pix['success'])) {
                    $draft = $sessionSvc->getDraft($this->orderSessionId);
                    $draft['forma_pagamento'] = 'pix';
                    $sessionSvc->saveDraft($this->orderSessionId, $draft);
                    $sessionSvc->closeSession($this->orderSessionId, 'completed');
                    $pix['_final_handoff_response'] = $pix['message'] ?? 'PIX gerado para o pedido #' . $pedidoId . '.';
                    
                    // Schedule a 10-minute reminder
                    require_once __DIR__ . '/../WhatsApp/PaymentNotificationService.php';
                    $paymentService = new \System\WhatsApp\PaymentNotificationService();
                    $sessionData = $this->db->fetch('SELECT instance_id FROM whatsapp_order_sessions WHERE id = ?', [$this->orderSessionId]);
                    $instanceId = $sessionData['instance_id'] ?? null;
                    
                    if ($instanceId) {
                        $paymentService->scheduleReminder(
                            $pedidoId,
                            $this->tenantId,
                            $this->filialId,
                            $pix['payment_id'],
                            $this->customerPhone,
                            $this->customerName,
                            $valor,
                            $pix['payment_url'],
                            $pix['pix_copy_paste'],
                            'PIX',
                            $instanceId
                        );
                    }
                }
                return $pix;
            }

            $this->db->update(
                'pedido',
                ['forma_pagamento' => $forma, 'observacao' => trim($obs)],
                'idpedido = ? AND tenant_id = ? AND filial_id = ?',
                [$pedidoId, $this->tenantId, $this->filialId]
            );

            $draft = $sessionSvc->getDraft($this->orderSessionId);
            $draft['forma_pagamento'] = $forma;
            if ($forma === 'dinheiro' && $troco > 0) {
                $draft['troco_para'] = $troco;
            }
            $sessionSvc->saveDraft($this->orderSessionId, $draft);
            $sessionSvc->closeSession($this->orderSessionId, 'completed');
            return [
                'success' => true,
                'message' => 'Pagamento em ' . $forma . ' registrado para o pedido #' . $pedidoId . '.',
                '_final_handoff_response' => 'Pagamento em ' . $forma . ' registrado! Seu pedido #' . $pedidoId . ' está confirmado. Obrigado!',
            ];
        }

        if ($name === 'cancelar_pedido') {
            $pedidoId = (int) ($args['pedido_id'] ?? 0);
            $draft = $sessionSvc->getDraft($this->orderSessionId);
            
            if (!$pedidoId) {
                $pedidoId = $draft['pedido_id'] ?? null;
            }
            
            if (!$pedidoId) {
                // Tenta achar o último pedido ativo desse cliente com normalização de telefone
                $variacoes = \System\TelefoneHelper::getVariacoes($this->customerPhone);
                if (!empty($variacoes)) {
                    $placeholders = implode(',', array_fill(0, count($variacoes), '?'));
                    $clienteExistente = $this->db->fetch(
                        "SELECT id FROM usuarios_globais WHERE REGEXP_REPLACE(COALESCE(telefone, ''), '[^0-9]', '', 'g') IN ({$placeholders}) LIMIT 1",
                        $variacoes
                    );
                    $usuarioGlobalId = $clienteExistente ? $clienteExistente['id'] : 0;
                    
                    $params = array_merge([$this->tenantId, $this->filialId, $usuarioGlobalId], $variacoes);
                    $lastOrder = $this->db->fetch(
                        "SELECT idpedido FROM pedido WHERE tenant_id = ? AND filial_id = ? AND (usuario_global_id = ? OR REGEXP_REPLACE(COALESCE(telefone_cliente, ''), '[^0-9]', '', 'g') IN ({$placeholders})) AND status IN ('Pendente', 'Em Preparo') ORDER BY idpedido DESC LIMIT 1",
                        $params
                    );
                    $pedidoId = $lastOrder['idpedido'] ?? null;
                }
            }

            if ($pedidoId) {
                // Verifica se o pedido pertence ao cliente (ou se está no rascunho atual)
                $orderData = $this->db->fetch(
                    "SELECT telefone_cliente, usuario_global_id FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                    [$pedidoId, $this->tenantId, $this->filialId]
                );
                
                $isOwner = false;
                if ($orderData) {
                    if ($orderData['telefone_cliente']) {
                        $orderPhoneClean = preg_replace('/[^0-9]/', '', $orderData['telefone_cliente']);
                        $variacoes = \System\TelefoneHelper::getVariacoes($this->customerPhone);
                        $isOwner = in_array($orderPhoneClean, $variacoes) || $orderPhoneClean === preg_replace('/[^0-9]/', '', $this->customerPhone);
                    }
                    if (!$isOwner && $orderData['usuario_global_id']) {
                        $variacoes = \System\TelefoneHelper::getVariacoes($this->customerPhone);
                        $placeholders = implode(',', array_fill(0, count($variacoes), '?'));
                        $clienteExistente = $this->db->fetch(
                            "SELECT id FROM usuarios_globais WHERE REGEXP_REPLACE(COALESCE(telefone, ''), '[^0-9]', '', 'g') IN ({$placeholders}) LIMIT 1",
                            $variacoes
                        );
                        if ($clienteExistente && $clienteExistente['id'] == $orderData['usuario_global_id']) {
                            $isOwner = true;
                        }
                    }
                }
                $isInDraft = (($draft['pedido_id'] ?? null) == $pedidoId);

                if ($isOwner || $isInDraft) {
                    $this->db->update('pedido', ['status' => 'Cancelado'], 'idpedido = ?', [$pedidoId]);
                    $sessionSvc->closeSession($this->orderSessionId, 'cancelled');
                    return [
                        'success' => true, 
                        'message' => 'O pedido #' . $pedidoId . ' foi cancelado com sucesso. A sessão também foi fechada.',
                        '_final_handoff_response' => 'Seu pedido #' . $pedidoId . ' foi cancelado conforme solicitado. Se precisar de mais alguma coisa no futuro, é só chamar! Até logo!'
                    ];
                } else {
                    return ['success' => false, 'message' => 'Pedido #' . $pedidoId . ' não encontrado ou não pertence a este número.'];
                }
            } else {
                $sessionSvc->closeSession($this->orderSessionId, 'cancelled');
                return [
                    'success' => false, 
                    'message' => 'Não encontrei nenhum pedido em andamento para cancelar.',
                    '_final_handoff_response' => 'Não encontrei nenhum pedido ativo para cancelar no momento. Posso ajudar com mais alguma coisa?'
                ];
            }
        }

        if ($name === 'consultar_pedidos_cliente') {
            return $this->consultarPedidosCliente($args);
        }

        return ['success' => false, 'message' => "Ferramenta desconhecida: {$name}"];
    }

    private function consultarPedidosCliente(array $args): array
    {
        $variacoes = \System\TelefoneHelper::getVariacoes($this->customerPhone);
        if (empty($variacoes)) {
            return ['success' => true, 'message' => 'Nenhum pedido encontrado para este cliente.'];
        }

        $placeholders = implode(',', array_fill(0, count($variacoes), '?'));
        $globalRows = $this->db->fetchAll(
            "SELECT id FROM usuarios_globais WHERE REGEXP_REPLACE(COALESCE(telefone, ''), '[^0-9]', '', 'g') IN ({$placeholders})",
            $variacoes
        );
        $globalIds = array_map('intval', array_column($globalRows ?: [], 'id'));
        $globalIds = array_values(array_filter(array_unique($globalIds)));

        $ownerCondition = "REGEXP_REPLACE(COALESCE(telefone_cliente, ''), '[^0-9]', '', 'g') IN ({$placeholders})";
        $params = [$this->tenantId, $this->filialId];
        if (!empty($globalIds)) {
            $globalPlaceholders = implode(',', array_fill(0, count($globalIds), '?'));
            $ownerCondition = "(usuario_global_id IN ({$globalPlaceholders}) OR {$ownerCondition})";
            $params = array_merge($params, $globalIds);
        }
        $params = array_merge($params, $variacoes);

        $pedidoId = (int) ($args['pedido_id'] ?? 0);
        if ($pedidoId > 0) {
            $paramsSpecific = array_merge([$pedidoId], $params);
            $pedido = $this->db->fetch(
                "SELECT idpedido, data, hora_pedido, valor_total, status, idmesa FROM pedido
                 WHERE idpedido = ? AND tenant_id = ? AND filial_id = ? AND {$ownerCondition}",
                $paramsSpecific
            );

            if (!$pedido) {
                return ['success' => false, 'message' => 'Pedido #' . $pedidoId . ' não encontrado para este cliente.'];
            }

            $pedido['itens'] = $this->fetchItensPedido((int) $pedido['idpedido']);
            return ['success' => true, 'pedidos' => [$pedido]];
        }

        $tipo = $args['tipo'] ?? 'historico';
        $statusCondition = '';
        if ($tipo === 'ativos') {
            $statusCondition = "AND status NOT IN ('Cancelado', 'Entregue', 'Finalizado', 'quitado', 'fechado')";
        }

        $pedidos = $this->db->fetchAll(
            "SELECT idpedido, data, hora_pedido, valor_total, status, idmesa FROM pedido
             WHERE tenant_id = ? AND filial_id = ? AND {$ownerCondition} {$statusCondition}
             ORDER BY idpedido DESC LIMIT 10",
            $params
        );

        if (empty($pedidos)) {
            return ['success' => true, 'message' => "Nenhum pedido ({$tipo}) encontrado para este cliente."];
        }

        foreach ($pedidos as &$pedido) {
            $pedido['itens'] = $this->fetchItensPedido((int) $pedido['idpedido']);
        }
        unset($pedido);

        return ['success' => true, 'pedidos' => $pedidos];
    }

    private function fetchItensPedido(int $pedidoId): array
    {
        return $this->db->fetchAll(
            "SELECT pi.quantidade, pi.valor_total as valor_item, COALESCE(p.nome, 'Produto') as produto
             FROM pedido_itens pi
             LEFT JOIN produtos p ON pi.produto_id = p.id
             WHERE pi.pedido_id = ?",
            [$pedidoId]
        ) ?: [];
    }

    public function runTool(string $name, array $args = []): array
    {
        return $this->executeTool($name, $args);
    }

    private function escalateDeliveryFee(string $enderecoOuBairro, array $feeResult = []): array
    {
        $escalation = \System\WhatsApp\HumanEscalationHelper::escalateMissingDeliveryFee(
            $this->db,
            $this->tenantId,
            $this->filialId,
            $this->resolveInstanceDbId(),
            $this->customerName,
            $this->customerPhone,
            $enderecoOuBairro
        );

        if (!empty($feeResult['bairros'])) {
            $escalation['bairros'] = $feeResult['bairros'];
        }

        return $escalation;
    }

    private function maybeSaveSearchMenu(array $result): array
    {
        if (!$this->orderSessionId || empty($result['produtos']) || !($result['success'] ?? false)) {
            return $result;
        }

        $menuItems = [];
        foreach ($result['produtos'] as $i => $produto) {
            $menuItems[] = array_merge($produto, [
                'index' => (int) ($produto['index'] ?? ($i + 1)),
            ]);
        }

        $sessionSvc = new \System\WhatsApp\WhatsAppOrderSessionService($this->db);
        $draft = $sessionSvc->getDraft($this->orderSessionId);
        $draft = \System\WhatsApp\WhatsAppOrderDraft::saveMenu(
            $draft,
            (string) ($result['menu_tipo'] ?? 'busca'),
            $menuItems
        );
        $sessionSvc->saveDraft($this->orderSessionId, $draft);
        $result['last_menu_saved'] = count($menuItems);

        return $result;
    }

    private function anotarProdutoResolvido(
        \System\WhatsApp\WhatsAppOrderSessionService $sessionSvc,
        int $produtoId,
        string $nomeArg,
        float $precoArg,
        int $quantidade
    ): array {
        if ($produtoId <= 0) {
            return [
                'success' => false,
                'message' => 'Produto inválido. Use selecionar_por_numero com o número da lista ou informe o produto_id correto.',
            ];
        }

        $produto = $this->db->fetch(
            'SELECT id, nome, preco_normal, preco_promocional, em_promocao, estoque_atual, ativo
             FROM produtos
             WHERE id = ? AND tenant_id = ? AND filial_id = ?',
            [$produtoId, $this->tenantId, $this->filialId]
        );

        if (!$produto || empty($produto['ativo'])) {
            return [
                'success' => false,
                'message' => 'Produto #' . $produtoId . ' não encontrado no cardápio. Use o número da lista ou buscar_produtos.',
            ];
        }

        if (
            !$this->ignoreStock
            && (float) ($produto['estoque_atual'] ?? 0) <= 0
        ) {
            return [
                'success' => false,
                'message' => 'Produto indisponível no momento: ' . $produto['nome'],
            ];
        }

        $emPromo = !empty($produto['em_promocao']) && (float) ($produto['preco_promocional'] ?? 0) > 0;
        $preco = $precoArg > 0
            ? $precoArg
            : ($emPromo ? (float) $produto['preco_promocional'] : (float) $produto['preco_normal']);
        $nome = trim($nomeArg) !== '' ? $nomeArg : (string) $produto['nome'];

        $draft = $sessionSvc->getDraft($this->orderSessionId);
        $beforeCount = count($draft['itens'] ?? []);
        $draft = \System\WhatsApp\WhatsAppOrderDraft::addItem($draft, [
            'id' => (int) $produto['id'],
            'nome' => $nome,
            'quantidade' => max(1, $quantidade),
            'preco' => $preco,
        ]);

        if (count($draft['itens'] ?? []) <= $beforeCount) {
            return ['success' => false, 'message' => 'Não foi possível anotar o item. Tente novamente.'];
        }

        $sessionSvc->saveDraft($this->orderSessionId, $draft);
        $meta = \System\WhatsApp\WhatsAppOrderDraft::draftMeta($draft);

        $msg = 'Item anotado: ' . $nome . '.';
        if (!empty($meta['inclui_bebida'])) {
            $msg .= ' Este combo já inclui bebida — não precisa pedir refri separado.';
        }

        return array_merge([
            'success' => true,
            'message' => $msg,
            'total' => \System\WhatsApp\WhatsAppOrderDraft::total($draft),
            'produto_id' => (int) $produto['id'],
        ], $meta);
    }

    private function resolvePixCustomerData(array $args, array $draft): array
    {
        $profile = \System\WhatsApp\CustomerProfileHelper::findByPhone($this->db, $this->customerPhone);

        $cpf = \System\WhatsApp\CustomerProfileHelper::normalizeCpf(
            (string) ($args['cpf'] ?? $draft['cpf'] ?? $profile['cpf'] ?? '')
        );
        $email = \System\WhatsApp\CustomerProfileHelper::normalizeEmail(
            (string) ($args['email'] ?? $draft['email'] ?? $profile['email'] ?? '')
        );

        if ($cpf === '') {
            return [
                'missing' => 'cpf',
                'cpf' => '',
                'email' => $email,
                'message' => 'Para gerar o PIX, preciso do seu CPF (11 números). Pode me informar?',
            ];
        }

        if ($email === '') {
            return [
                'missing' => 'email',
                'cpf' => $cpf,
                'email' => '',
                'message' => 'Para gerar o PIX, preciso do seu e-mail. Qual e-mail devo usar na cobrança?',
            ];
        }

        if ($profile && !empty($profile['id'])) {
            $update = [];
            if ($cpf !== '' && empty($profile['cpf'])) {
                $update['cpf'] = $cpf;
            }
            if ($email !== '' && empty($profile['email'])) {
                $update['email'] = $email;
            }
            if (!empty($update)) {
                $update['updated_at'] = \System\TimeHelper::now('Y-m-d H:i:s', $this->filialId);
                $this->db->update('usuarios_globais', $update, 'id = ?', [$profile['id']]);
            }
        }

        return [
            'missing' => '',
            'cpf' => $cpf,
            'email' => $email,
            'message' => '',
        ];
    }
}
