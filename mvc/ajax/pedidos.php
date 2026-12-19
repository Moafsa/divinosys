<?php
session_start();
header('Content-Type: application/json');

// Autoloader
spl_autoload_register(function ($class) {
    $prefixes = [
        'System\\' => __DIR__ . '/../../system/',
        'App\\' => __DIR__ . '/../../app/',
    ];
    
    foreach ($prefixes as $prefix => $base_dir) {
        $len = strlen($prefix);
        if (strncmp($prefix, $class, $len) !== 0) {
            continue;
        }
        
        $relative_class = substr($class, $len);
        $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';
        
        if (file_exists($file)) {
            require $file;
        }
    }
});

// Simples e direto - usar require_once
require_once __DIR__ . '/../../system/Config.php';
require_once __DIR__ . '/../../system/Database.php';
require_once __DIR__ . '/../../system/Session.php';
require_once __DIR__ . '/../../system/Middleware/SubscriptionCheck.php';

try {
    $action = $_POST['action'] ?? $_GET['action'] ?? '';
    $buscarPedido = $_GET['buscar_pedido'] ?? $_POST['buscar_pedido'] ?? '';
    $atualizarStatus = $_GET['atualizar_status'] ?? $_POST['atualizar_status'] ?? '';
    $excluirPedido = $_GET['excluir_pedido'] ?? $_POST['excluir_pedido'] ?? '';
    $fecharMesa = $_GET['fechar_mesa'] ?? $_POST['fechar_mesa'] ?? '';
    $fecharPedido = $_GET['fechar_pedido'] ?? $_POST['fechar_pedido'] ?? '';
    $atualizarObservacao = $_GET['atualizar_observacao'] ?? $_POST['atualizar_observacao'] ?? '';
    $alterarQuantidade = $_GET['alterar_quantidade'] ?? $_POST['alterar_quantidade'] ?? '';
    $removerItem = $_GET['remover_item'] ?? $_POST['remover_item'] ?? '';
    $atualizarMesa = $_GET['atualizar_mesa'] ?? $_POST['atualizar_mesa'] ?? '';
    
    if ($buscarPedido == '1') {
        $action = 'buscar_pedido';
    } elseif ($atualizarStatus == '1') {
        $action = 'atualizar_status';
    } elseif ($excluirPedido == '1') {
        $action = 'excluir_pedido';
    } elseif ($fecharMesa == '1') {
        $action = 'fechar_mesa';
    } elseif ($fecharPedido == '1') {
        $action = 'fechar_pedido';
    } elseif ($atualizarObservacao == '1') {
        $action = 'atualizar_observacao';
    } elseif ($alterarQuantidade == '1') {
        $action = 'alterar_quantidade';
    } elseif ($removerItem == '1') {
        $action = 'remover_item';
    } elseif ($atualizarMesa == '1') {
        $action = 'atualizar_mesa';
    }
    
    switch ($action) {
        case 'criar_pedido':
            // VERIFICAÇÃO DE ASSINATURA - Bloquear se trial expirado ou fatura vencida
            if (!\System\Middleware\SubscriptionCheck::canPerformCriticalAction()) {
                $status = \System\Middleware\SubscriptionCheck::checkSubscriptionStatus();
                throw new \Exception($status['message'] . ' Para criar pedidos, regularize sua situação.');
            }
            
            $mesaId = $_POST['mesa_id'] ?? '';
            $itens = json_decode($_POST['itens'] ?? '[]', true);
            $observacao = $_POST['observacao'] ?? '';
            $dadosCliente = json_decode($_POST['dados_cliente'] ?? '{}', true);
            
            if (empty($mesaId) || empty($itens)) {
                throw new \Exception('Mesa e itens são obrigatórios');
            }
            
            // Para delivery, usar um ID especial
            if ($mesaId === 'delivery') {
                $mesaId = '999'; // ID especial para delivery
            } elseif (strpos($mesaId, ',') !== false) {
                // Múltiplas mesas - usar a primeira como principal
                $mesas = explode(',', $mesaId);
                $mesaId = trim($mesas[0]); // Usar primeira mesa como ID principal
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            $usuarioId = $session->getUserId();
            
            // Pedido criado sem internet: o mesmo client_uuid nunca cria dois pedidos
            require_once __DIR__ . '/../../system/OfflineHelper.php';
            $clientUuid = \System\OfflineHelper::uuidValido($_POST['client_uuid'] ?? '');
            if ($clientUuid !== '') {
                \System\OfflineHelper::garantirColunaClientUuid($db);
                $jaExiste = \System\OfflineHelper::pedidoPorUuid($db, $tenantId, $clientUuid);
                if ($jaExiste) {
                    echo json_encode([
                        'success' => true,
                        'message' => 'Pedido já estava registrado.',
                        'pedido_id' => $jaExiste['idpedido'],
                        'pedido' => $jaExiste,
                        'impressao_automatica' => 0,
                        'duplicado' => true
                    ]);
                    break;
                }
            }
            
            // Process customer data if provided
            $clienteId = null;
            if (!empty($dadosCliente) && !empty($dadosCliente['nome'])) {
                try {
                    // Load ClienteController
                    require_once __DIR__ . '/../../mvc/controller/ClienteController.php';
                    $clienteController = new \MVC\Controller\ClienteController();
                    
                    // Create or find client
                    $result = $clienteController->criarOuBuscarCliente($dadosCliente);
                    if ($result['success'] && $result['cliente']) {
                        $clienteId = $result['cliente']['id'];
                    }
                } catch (Exception $e) {
                    error_log("Erro ao processar cliente: " . $e->getMessage());
                }
            }
            
        // Verificar se o usuário existe na tabela usuarios
        if ($usuarioId) {
            $usuarioExiste = $db->fetch("SELECT id FROM usuarios WHERE id = ?", [$usuarioId]);
            if (!$usuarioExiste) {
                // Verificar se existe no sistema usuarios_globais
                $usuarioGlobal = $db->fetch("SELECT * FROM usuarios_globais WHERE id = ?", [$usuarioId]);
                if ($usuarioGlobal) {
                    // Verificar se já existe um usuário com esse login no tenant
                    $usuarioExistente = $db->fetch(
                        "SELECT id FROM usuarios WHERE login = ? AND tenant_id = ?", 
                        [$usuarioGlobal['nome'], $tenantId]
                    );
                    
                    if ($usuarioExistente) {
                        // Usar o usuário existente
                        $usuarioId = $usuarioExistente['id'];
                        error_log("PEDIDOS: Usando usuário existente na tabela usuarios (ID: {$usuarioId}) para usuário global ID {$usuarioGlobal['id']}");
                    } else {
                        // Criar registro na tabela usuarios para compatibilidade
                        $novoUsuarioId = $db->insert('usuarios', [
                            'login' => $usuarioGlobal['nome'] ?? "Usuario_{$usuarioId}",
                            'senha' => password_hash('temp_password', PASSWORD_DEFAULT),
                            'nivel' => 1,
                            'pergunta' => 'Pergunta temporária',
                            'resposta' => 'Resposta temporária',
                            'tenant_id' => $tenantId,
                            'filial_id' => $filialId
                        ]);
                        
                        if ($novoUsuarioId) {
                            $usuarioId = $novoUsuarioId;
                            error_log("PEDIDOS: Criado usuário na tabela usuarios (ID: {$usuarioId}) para usuário global ID {$usuarioGlobal['id']}");
                        } else {
                            $usuarioId = 1; // Fallback para admin
                            error_log("PEDIDOS: Erro ao criar usuário na tabela usuarios, usando admin (ID=1)");
                        }
                    }
                } else {
                    // Se não existe em nenhuma tabela, usar admin
                    $usuarioId = 1;
                    error_log("PEDIDOS: Usuário ID {$usuarioId} não encontrado em nenhuma tabela, usando admin (ID=1)");
                }
            }
        } else {
            // Se não há usuário na sessão, usar admin
            $usuarioId = 1;
            error_log("PEDIDOS: Nenhum usuário na sessão, usando admin (ID=1)");
        }
            
            // PostgreSQL gerencia sequências automaticamente - não precisamos interferir
            
            // Calcular valor total
            $valorTotal = 0;
            foreach ($itens as $item) {
                $valorTotal += $item['preco'] * $item['quantidade'];
            }
            
            // Buscar dados do usuário para registrar junto com o pedido
            $usuarioData = $db->fetch("SELECT login FROM usuarios WHERE id = ?", [$usuarioId]);
            if (!$usuarioData) {
                // Se não encontrar na tabela usuarios, buscar em usuarios_globais
                $usuarioGlobal = $db->fetch("SELECT nome, telefone FROM usuarios_globais WHERE id = ?", [$usuarioId]);
                if ($usuarioGlobal) {
                    $usuarioData = [
                        'login' => $usuarioGlobal['nome'],
                        'telefone' => $usuarioGlobal['telefone'] ?? ''
                    ];
                }
            }
            
            // Se não tem telefone, tentar buscar de usuarios_globais pelo ID
            if (empty($usuarioData['telefone'])) {
                $telefoneUsuario = $db->fetch("SELECT telefone FROM usuarios_globais WHERE id = ?", [$usuarioId]);
                $usuarioData['telefone'] = $telefoneUsuario['telefone'] ?? '';
            }
            
            // Criar pedido - usando timezone do estabelecimento
            $dadosPedido = [
                'idmesa' => $mesaId,
                'cliente' => $clienteId ? 'Cliente Cadastrado' : 'Cliente Mesa',
                'usuario_global_id' => $clienteId,
                'data' => \System\TimeHelper::today($filialId),
                'hora_pedido' => \System\TimeHelper::currentTime($filialId),
                'valor_total' => $valorTotal,
                'valor_pago' => 0.00,
                'saldo_devedor' => $valorTotal,
                'status_pagamento' => 'pendente',
                'status' => 'Pendente',
                'observacao' => $observacao,
                'usuario_id' => $usuarioId,
                'tenant_id' => $tenantId,
                'filial_id' => $filialId,
                'delivery' => ($mesaId === '999') ? 1 : 0,
                'tipo_entrega' => ($mesaId === '999') ? 'delivery' : null
            ];
            if ($clientUuid !== '') {
                $dadosPedido['client_uuid'] = $clientUuid;
            }
            try {
                $pedidoId = $db->insert('pedido', $dadosPedido);
            } catch (\Exception $e) {
                // dois envios ao mesmo tempo: o índice único barra o segundo, devolvemos o pedido que já existe
                if ($clientUuid !== '' && strpos($e->getMessage(), '23505') !== false) {
                    $jaExiste = \System\OfflineHelper::pedidoPorUuid($db, $tenantId, $clientUuid);
                    if ($jaExiste) {
                        echo json_encode(['success' => true, 'message' => 'Pedido já estava registrado.', 'pedido_id' => $jaExiste['idpedido'], 'pedido' => $jaExiste, 'impressao_automatica' => 0, 'duplicado' => true]);
                        break;
                    }
                }
                throw $e;
            }
            
            // Register client interaction if client exists
            if ($clienteId) {
                try {
                    require_once __DIR__ . '/../../mvc/controller/ClienteController.php';
                    $clienteController = new \MVC\Controller\ClienteController();
                    $clienteController->registrarInteracaoPedido($clienteId, $pedidoId, $valorTotal);
                } catch (Exception $e) {
                    error_log("Erro ao registrar interação do cliente: " . $e->getMessage());
                }
            }
            
            // Criar itens do pedido
            foreach ($itens as $item) {
                // Preparar ingredientes
                $ingredientesCom = [];
                $ingredientesSem = [];
                
                // Verificar ingredientes adicionados - tratar undefined/null/vazio
                if (isset($item['ingredientes_adicionados']) && 
                    $item['ingredientes_adicionados'] !== null && 
                    $item['ingredientes_adicionados'] !== 'undefined' &&
                    $item['ingredientes_adicionados'] !== '' &&
                    is_array($item['ingredientes_adicionados']) && 
                    !empty($item['ingredientes_adicionados'])) {
                    foreach ($item['ingredientes_adicionados'] as $ing) {
                        if (isset($ing['nome']) && !empty($ing['nome'])) {
                            $ingredientesCom[] = $ing['nome'];
                        }
                    }
                }
                
                // Verificar ingredientes removidos - tratar undefined/null/vazio
                if (isset($item['ingredientes_removidos']) && 
                    $item['ingredientes_removidos'] !== null && 
                    $item['ingredientes_removidos'] !== 'undefined' &&
                    $item['ingredientes_removidos'] !== '' &&
                    is_array($item['ingredientes_removidos']) && 
                    !empty($item['ingredientes_removidos'])) {
                    foreach ($item['ingredientes_removidos'] as $ing) {
                        if (isset($ing['nome']) && !empty($ing['nome'])) {
                            $ingredientesSem[] = $ing['nome'];
                        }
                    }
                }
                
                $db->insert('pedido_itens', [
                    'pedido_id' => $pedidoId,
                    'produto_id' => $item['id'],
                    'quantidade' => $item['quantidade'],
                    'valor_unitario' => $item['preco'],
                    'valor_total' => $item['preco'] * $item['quantidade'],
                    'tamanho' => $item['tamanho'] ?? 'normal',
                    'observacao' => $item['observacao'] ?? '',
                    'ingredientes_com' => implode(', ', $ingredientesCom),
                    'ingredientes_sem' => implode(', ', $ingredientesSem),
                    'tenant_id' => $tenantId,
                    'filial_id' => $filialId
                ]);
            }
            
            // Atualizar status da mesa para ocupada (apenas se não for delivery)
            if ($mesaId !== '999') {
                $db->update('mesas', ['status' => '2'], 'id_mesa = ? AND tenant_id = ? AND filial_id = ?', [$mesaId, $tenantId, $filialId]);
            }
            
            // Impressão automática nas impressoras cadastradas (nunca impede a criação do pedido)
            require_once __DIR__ . '/../../system/ImpressaoHelper.php';
            // (se o cupom já saiu no computador durante a queda de internet, não imprime de novo)
            // (se o operador desmarcou "Imprimir cupom" na tela, não imprime em nenhuma impressora)
            $naoImprimir = isset($_POST['imprimir']) && (string)$_POST['imprimir'] === '0';
            $impressoesAutomaticas = (!empty($_POST['impresso_local']) || $naoImprimir) ? 0 : \System\ImpressaoHelper::enfileirarPedido($db, $tenantId, $filialId, $pedidoId, 'garcom');
            
            // Buscar dados do pedido criado
            $pedido = $db->fetch("SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?", [$pedidoId, $tenantId, $filialId]);
            
            echo json_encode([
                'success' => true, 
                'message' => 'Pedido criado com sucesso!',
                'pedido_id' => $pedidoId,
                'pedido' => $pedido,
                'impressao_automatica' => $impressoesAutomaticas
            ]);
            break;
            
        case 'buscar_pedido':
            try {
                $pedidoId = $_GET['pedido_id'] ?? $_POST['pedido_id'] ?? '';
                
                if (empty($pedidoId)) {
                    throw new \Exception('ID do pedido é obrigatório');
                }
                
                $db = \System\Database::getInstance();
                $session = \System\Session::getInstance();
                $tenantId = $session->getTenantId() ?? 1;
                $filialId = $session->getFilialId();
                
                // Se não há filial específica, usar filial padrão do tenant
                if ($filialId === null) {
                    $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                    $filialId = $filial_padrao ? $filial_padrao['id'] : null;
                }
                
                error_log("Buscando pedido ID: $pedidoId, Tenant: $tenantId, Filial: $filialId");
            
                // Buscar dados do pedido (incluindo descontos aplicados)
                $pedido = $db->fetch(
                    "SELECT p.*, 
                            COALESCE((SELECT SUM(da.valor_desconto) FROM descontos_aplicados da WHERE da.pedido_id = p.idpedido AND da.tenant_id = p.tenant_id AND da.filial_id = p.filial_id), 0) as total_descontos,
                            CASE 
                                WHEN p.idmesa = '999' THEN 'Delivery'
                                WHEN m.nome IS NOT NULL THEN m.nome
                                ELSE 'Mesa ' || p.idmesa
                            END as mesa_nome,
                            u.login as usuario_nome,
                            ug.nome as cliente_nome_global,
                            ug.telefone as cliente_telefone_global,
                            ug.email as cliente_email_global,
                            ug.cpf as cliente_cpf_global
                     FROM pedido p 
                     LEFT JOIN mesas m ON p.idmesa::varchar = m.id_mesa AND m.tenant_id = p.tenant_id AND m.filial_id = p.filial_id
                     LEFT JOIN usuarios u ON p.usuario_id = u.id AND u.tenant_id = p.tenant_id
                     LEFT JOIN usuarios_globais ug ON p.usuario_global_id = ug.id
                     WHERE p.idpedido = ? AND p.tenant_id = ? AND p.filial_id = ?",
                    [$pedidoId, $tenantId, $filialId]
                );
                
                // Sobrescrever os dados do cliente com os dados reais se for "Cliente Cadastrado"
                if ($pedido && !empty($pedido['usuario_global_id'])) {
                    if (!empty($pedido['cliente_nome_global'])) {
                        $pedido['cliente'] = $pedido['cliente_nome_global'];
                    }
                    if (!empty($pedido['cliente_telefone_global']) && empty($pedido['telefone_cliente'])) {
                        $pedido['telefone_cliente'] = $pedido['cliente_telefone_global'];
                    }
                    if (!empty($pedido['cliente_cpf_global']) && empty($pedido['cliente_cpf'])) {
                        $pedido['cliente_cpf'] = $pedido['cliente_cpf_global'];
                    }
                }
                
                // Debug log
                error_log("Pedido encontrado: " . json_encode($pedido));
            
            if (!$pedido) {
                throw new \Exception('Pedido não encontrado');
            }
            
            // Buscar itens do pedido
            $itens = $db->fetchAll(
                "SELECT pi.*, 
                        pr.nome as nome_produto,
                        pr.preco_normal as preco_produto
                 FROM pedido_itens pi 
                 LEFT JOIN produtos pr ON pi.produto_id = pr.id AND pr.tenant_id = pi.tenant_id AND pr.filial_id = ?
                 WHERE pi.pedido_id = ? AND pi.tenant_id = ?",
                [$filialId, $pedidoId, $tenantId]
            );
            
            // Processar ingredientes para cada item
            foreach ($itens as &$item) {
                error_log("Item antes do processamento: " . json_encode($item));
                
                if (!empty($item['ingredientes_com']) && trim($item['ingredientes_com']) !== '') {
                    $item['ingredientes_com'] = explode(', ', $item['ingredientes_com']);
                } else {
                    $item['ingredientes_com'] = [];
                }
                
                if (!empty($item['ingredientes_sem']) && trim($item['ingredientes_sem']) !== '') {
                    $item['ingredientes_sem'] = explode(', ', $item['ingredientes_sem']);
                } else {
                    $item['ingredientes_sem'] = [];
                }
                
                error_log("Item após processamento: " . json_encode($item));
            }
            
            $pedido['itens'] = $itens;
            
                echo json_encode([
                    'success' => true,
                    'pedido' => $pedido,
                    'itens' => $itens
                ]);
                
            } catch (\Exception $e) {
                error_log("Erro ao buscar pedido: " . $e->getMessage());
                echo json_encode([
                    'success' => false,
                    'message' => 'Erro ao carregar dados do pedido: ' . $e->getMessage()
                ]);
            }
            break;
            
        case 'buscar_usuario':
            $usuarioId = $_GET['id'] ?? $_POST['id'] ?? '';
            
            if (empty($usuarioId)) {
                throw new \Exception('ID do usuário é obrigatório');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Buscar usuário na tabela usuarios primeiro
            $usuario = $db->fetch(
                "SELECT * FROM usuarios WHERE id = ? AND tenant_id = ?",
                [$usuarioId, $tenantId]
            );
            
            if (!$usuario) {
                // Se não encontrar na tabela usuarios, buscar em usuarios_globais
                $usuarioGlobal = $db->fetch(
                    "SELECT * FROM usuarios_globais WHERE id = ?",
                    [$usuarioId]
                );
                
                if ($usuarioGlobal) {
                    $usuario = [
                        'id' => $usuarioGlobal['id'],
                        'login' => $usuarioGlobal['nome'],
                        'nome' => $usuarioGlobal['nome'],
                        'telefone' => $usuarioGlobal['telefone'] ?? '',
                        'email' => $usuarioGlobal['email'] ?? ''
                    ];
                }
            }
            
            if (!$usuario) {
                throw new \Exception('Usuário não encontrado');
            }
            
            echo json_encode([
                'success' => true,
                'usuario' => $usuario
            ]);
            break;
            
        case 'atualizar_status':
            $pedidoId = $_POST['pedido_id'] ?? '';
            $novoStatus = $_POST['status'] ?? '';
            
            if (empty($pedidoId) || empty($novoStatus)) {
                throw new \Exception('ID do pedido e status são obrigatórios');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Buscar dados do pedido para obter a mesa
            $pedido = $db->fetch(
                "SELECT idmesa FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                [$pedidoId, $tenantId, $filialId]
            );
            
            if (!$pedido) {
                throw new \Exception('Pedido não encontrado');
            }
            
            // Atualizar status do pedido
            $db->update(
                'pedido',
                ['status' => $novoStatus],
                'idpedido = ? AND tenant_id = ? AND filial_id = ?',
                [$pedidoId, $tenantId, $filialId]
            );
            
            // Sincronizar status da mesa após atualização do pedido
            if ($pedido['idmesa'] && $pedido['idmesa'] !== '999') {
                // Verificar se há outros pedidos ativos para esta mesa
                $pedidosAtivos = $db->fetchAll(
                    "SELECT COUNT(*) as total FROM pedido WHERE idmesa::varchar = ? AND tenant_id = ? AND filial_id = ? AND status IN ('Pendente', 'Preparando', 'Pronto', 'Entregue')",
                    [$pedido['idmesa'], $tenantId, $filialId]
                );
                
                $novoStatusMesa = $pedidosAtivos[0]['total'] > 0 ? 'ocupada' : 'livre';
                
                // Atualizar status da mesa
                $db->update(
                    'mesas',
                    ['status' => $novoStatusMesa],
                    'id_mesa = ? AND tenant_id = ? AND filial_id = ?',
                    [$pedido['idmesa'], $tenantId, $filialId]
                );
            }
            
            echo json_encode([
                'success' => true,
                'message' => 'Status atualizado com sucesso!'
            ]);
            break;
            
        case 'buscar_pedido_simples':
            $pedidoId = $_GET['pedido_id'] ?? $_POST['pedido_id'] ?? '';
            
            if (empty($pedidoId)) {
                throw new \Exception('ID do pedido é obrigatório');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            
            // Se não há filial específica, usar filial padrão do tenant
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Buscar pedido
            $pedido = $db->fetch(
                "SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                [$pedidoId, $tenantId, $filialId]
            );
            
            if (!$pedido) {
                throw new \Exception('Pedido não encontrado');
            }
            
            echo json_encode([
                'success' => true,
                'pedido' => $pedido
            ]);
            break;
            
        case 'atualizar_pedido':
            $pedidoId = $_POST['id'] ?? '';
            $cliente = $_POST['cliente'] ?? '';
            $telefoneCliente = $_POST['telefone_cliente'] ?? '';
            $valorTotal = $_POST['valor_total'] ?? '';
            $status = $_POST['status'] ?? '';
            $statusPagamento = $_POST['status_pagamento'] ?? '';
            $observacao = $_POST['observacao'] ?? '';
            
            if (empty($pedidoId) || empty($cliente) || empty($valorTotal)) {
                throw new \Exception('Campos obrigatórios não preenchidos');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Verificar se pedido existe
            $pedidoAtual = $db->fetch(
                "SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                [$pedidoId, $tenantId, $filialId]
            );
            
            if (!$pedidoAtual) {
                throw new \Exception('Pedido não encontrado');
            }
            
            $valorTotal = (float) $valorTotal;
            if ($valorTotal <= 0) {
                throw new \Exception('Valor total deve ser maior que zero');
            }
            
            // Calcular saldo devedor baseado no novo valor total
            $valorPago = (float) ($pedidoAtual['valor_pago'] ?? 0);
            $novoSaldoDevedor = $valorTotal - $valorPago;
            
            // Tentar criar ou buscar cliente global se telefone for informado
            $usuarioGlobalId = $pedidoAtual['usuario_global_id'] ?? null;
            if (!empty($telefoneCliente)) {
                require_once __DIR__ . '/../../mvc/controller/ClienteController.php';
                $clienteController = new \MVC\Controller\ClienteController();
                $resultCliente = $clienteController->criarOuBuscarCliente([
                    'nome' => $cliente,
                    'telefone' => $telefoneCliente
                ]);
                if ($resultCliente['success'] && !empty($resultCliente['cliente'])) {
                    $usuarioGlobalId = $resultCliente['cliente']['id'];
                }
            }
            
            // Atualizar pedido
            $atualizado = $db->update('pedido', [
                'cliente' => $cliente,
                'usuario_global_id' => $usuarioGlobalId,
                'telefone_cliente' => $telefoneCliente,
                'valor_total' => $valorTotal,
                'saldo_devedor' => $novoSaldoDevedor,
                'status' => $status,
                'status_pagamento' => $statusPagamento,
                'observacao' => $observacao,
                'updated_at' => date('Y-m-d H:i:s')
            ], 'idpedido = ? AND tenant_id = ? AND filial_id = ?', [$pedidoId, $tenantId, $filialId]);
            
            if (!$atualizado) {
                throw new \Exception('Erro ao atualizar pedido');
            }
            
            echo json_encode([
                'success' => true,
                'message' => 'Pedido atualizado com sucesso!'
            ]);
            break;
            
        case 'excluir_pedido':
            $pedidoId = $_POST['pedido_id'] ?? '';
            
            if (empty($pedidoId)) {
                throw new \Exception('ID do pedido é obrigatório');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Verificar tipo de usuário
            $userType = $_SESSION['user_type'] ?? 'admin';
            
            // Buscar dados do pedido
            $pedido = $db->fetch(
                "SELECT idmesa, status FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                [$pedidoId, $tenantId, $filialId]
            );
            
            if (!$pedido) {
                throw new \Exception('Pedido não encontrado');
            }
            
            // Se for cozinha, apenas cancelar o pedido (não excluir)
            if ($userType === 'cozinha') {
                // Marcar pedido como cancelado
                $db->update(
                    'pedido',
                    [
                        'status' => 'Cancelado',
                        'updated_at' => date('Y-m-d H:i:s')
                    ],
                    'idpedido = ? AND tenant_id = ? AND filial_id = ?',
                    [$pedidoId, $tenantId, $filialId]
                );
                
                // Liberar mesa se existir
                if ($pedido['idmesa']) {
                    $db->update(
                        'mesas',
                        ['status' => '1'],
                        'id_mesa = ? AND tenant_id = ? AND filial_id = ?',
                        [$pedido['idmesa'], $tenantId, $filialId]
                    );
                }
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Pedido cancelado com sucesso!'
                ]);
            } else {
                // Para outros tipos de usuário, excluir o pedido
                // Excluir itens do pedido (cascade)
                $db->delete('pedido_itens', 'pedido_id = ? AND tenant_id = ?', [$pedidoId, $tenantId]);
                
                // Excluir pedido
                $db->delete('pedido', 'idpedido = ? AND tenant_id = ? AND filial_id = ?', [$pedidoId, $tenantId, $filialId]);
                
                // Liberar mesa se existir
                if ($pedido['idmesa']) {
                    $db->update(
                        'mesas',
                        ['status' => '1'],
                        'id_mesa = ? AND tenant_id = ? AND filial_id = ?',
                        [$pedido['idmesa'], $tenantId, $filialId]
                    );
                }
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Pedido excluído com sucesso!'
                ]);
            }
            break;
            
        case 'atualizar_observacao':
            $pedidoId = $_POST['pedido_id'] ?? '';
            $observacao = $_POST['observacao'] ?? '';
            
            if (empty($pedidoId)) {
                throw new \Exception('ID do pedido é obrigatório');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Atualizar observação do pedido
            $db->update(
                'pedido',
                ['observacao' => $observacao],
                'idpedido = ? AND tenant_id = ? AND filial_id = ?',
                [$pedidoId, $tenantId, $filialId]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Observação atualizada com sucesso!'
            ]);
            break;
            
        case 'alterar_quantidade':
            $pedidoId = $_POST['pedido_id'] ?? '';
            $itemId = $_POST['item_id'] ?? '';
            $quantidade = (int) ($_POST['quantidade'] ?? 0);
            
            if (empty($pedidoId) || empty($itemId) || $quantidade <= 0) {
                throw new \Exception('Dados inválidos para alterar quantidade');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId() ?? 1;
            
            // Buscar item do pedido
            $item = $db->fetch(
                "SELECT * FROM pedido_itens WHERE id = ? AND pedido_id = ? AND tenant_id = ?",
                [$itemId, $pedidoId, $tenantId]
            );
            
            if (!$item) {
                throw new \Exception('Item não encontrado');
            }
            
            $novoValorTotal = $item['valor_unitario'] * $quantidade;
            
            // Atualizar quantidade e valor total do item
            $db->update(
                'pedido_itens',
                [
                    'quantidade' => $quantidade,
                    'valor_total' => $novoValorTotal
                ],
                'id = ? AND pedido_id = ? AND tenant_id = ?',
                [$itemId, $pedidoId, $tenantId]
            );
            
            // Recalcular valor total do pedido
            $totalPedido = $db->fetch(
                "SELECT SUM(valor_total) as total FROM pedido_itens WHERE pedido_id = ? AND tenant_id = ?",
                [$pedidoId, $tenantId]
            );
            
            $novoValorTotal = (float) ($totalPedido['total'] ?? 0);
            
            // Buscar valor_pago atual do pedido para recalcular saldo_devedor
            $pedidoAtual = $db->fetch(
                "SELECT valor_pago FROM pedido WHERE idpedido = ? AND tenant_id = ?",
                [$pedidoId, $tenantId]
            );
            
            $valorPago = (float) ($pedidoAtual['valor_pago'] ?? 0);
            $novoSaldoDevedor = max(0, $novoValorTotal - $valorPago);
            
            $db->update(
                'pedido',
                [
                    'valor_total' => $novoValorTotal,
                    'saldo_devedor' => $novoSaldoDevedor
                ],
                'idpedido = ? AND tenant_id = ?',
                [$pedidoId, $tenantId]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Quantidade atualizada com sucesso!'
            ]);
            break;
            
        case 'remover_item':
            $pedidoId = $_POST['pedido_id'] ?? '';
            $itemId = $_POST['item_id'] ?? '';
            
            if (empty($pedidoId) || empty($itemId)) {
                throw new \Exception('ID do pedido e item são obrigatórios');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId() ?? 1;
            
            // Excluir item do pedido
            $db->delete(
                'pedido_itens',
                'id = ? AND pedido_id = ? AND tenant_id = ?',
                [$itemId, $pedidoId, $tenantId]
            );
            
            // Recalcular valor total do pedido
            $totalPedido = $db->fetch(
                "SELECT SUM(valor_total) as total FROM pedido_itens WHERE pedido_id = ? AND tenant_id = ?",
                [$pedidoId, $tenantId]
            );
            
            $novoTotal = (float) ($totalPedido['total'] ?? 0);
            
            // Buscar valor_pago atual do pedido para recalcular saldo_devedor
            $pedidoAtual = $db->fetch(
                "SELECT valor_pago FROM pedido WHERE idpedido = ? AND tenant_id = ?",
                [$pedidoId, $tenantId]
            );
            
            $valorPago = (float) ($pedidoAtual['valor_pago'] ?? 0);
            $novoSaldoDevedor = max(0, $novoTotal - $valorPago);
            
            $db->update(
                'pedido',
                [
                    'valor_total' => $novoTotal,
                    'saldo_devedor' => $novoSaldoDevedor
                ],
                'idpedido = ? AND tenant_id = ?',
                [$pedidoId, $tenantId]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Item removido com sucesso!'
            ]);
            break;
            
        case 'atualizar_pedido_completo':
            $pedidoId = $_POST['pedido_id'] ?? '';
            $mesaId = $_POST['mesa_id'] ?? '';
            $itens = json_decode($_POST['itens'] ?? '[]', true);
            $observacao = $_POST['observacao'] ?? '';
            
            // Debug: Log dos dados recebidos
            error_log("=== ATUALIZAR PEDIDO COMPLETO DEBUG ===");
            error_log("Pedido ID: " . $pedidoId);
            error_log("Mesa ID: " . $mesaId);
            error_log("Itens recebidos: " . json_encode($itens));
            error_log("Observação: " . $observacao);
            
            if (empty($pedidoId) || empty($mesaId) || empty($itens)) {
                throw new \Exception('Dados obrigatórios não fornecidos');
            }
            // nenhum item inválido pode chegar ao banco (evita apagar os itens antigos e falhar no meio)
            foreach ($itens as $i => $itemCheck) {
                if (!is_array($itemCheck) || !isset($itemCheck['id']) || !ctype_digit((string)$itemCheck['id']) || (int)$itemCheck['id'] <= 0) {
                    throw new \Exception('O item ' . ($i + 1) . ' do pedido está sem produto. Atualize a tela (F5), confira os produtos e salve de novo. Nada foi alterado.');
                }
                if (!isset($itemCheck['quantidade']) || (int)$itemCheck['quantidade'] <= 0 || !isset($itemCheck['preco']) || !is_numeric($itemCheck['preco'])) {
                    throw new \Exception('O item ' . ($i + 1) . ' do pedido tem quantidade ou preço inválido. Nada foi alterado.');
                }
            }
            
            // Para delivery, usar um ID especial
            if ($mesaId === 'delivery') {
                $mesaId = '999'; // ID especial para delivery
            } elseif (strpos($mesaId, ',') !== false) {
                // Múltiplas mesas - usar a primeira como principal
                $mesas = explode(',', $mesaId);
                $mesaId = trim($mesas[0]); // Usar primeira mesa como ID principal
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Buscar pedido atual para obter valor_pago e campos de delivery
            // Buscar TODOS os campos do pedido para preservar informações importantes
            $pedidoAtual = $db->fetch(
                "SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                [$pedidoId, $tenantId, $filialId]
            );
            
            if (!$pedidoAtual) {
                throw new \Exception('Pedido não encontrado');
            }
            
            // Calcular novo valor total
            $valorTotal = 0;
            foreach ($itens as $item) {
                $valorTotal += $item['preco'] * $item['quantidade'];
            }
            
            // Calcular novo saldo_devedor baseado no novo valor_total e valor_pago atual
            $valorPago = (float) ($pedidoAtual['valor_pago'] ?? 0);
            $novoSaldoDevedor = max(0, $valorTotal - $valorPago);
            
            // Buscar dados do usuário atual para atualizar no pedido
            $usuarioId = $session->getUserId() ?? 1;
            $usuarioData = $db->fetch("SELECT login FROM usuarios WHERE id = ?", [$usuarioId]);
            if (!$usuarioData) {
                // Se não encontrar na tabela usuarios, buscar em usuarios_globais
                $usuarioGlobal = $db->fetch("SELECT nome, telefone FROM usuarios_globais WHERE id = ?", [$usuarioId]);
                if ($usuarioGlobal) {
                    $usuarioData = [
                        'login' => $usuarioGlobal['nome'],
                        'telefone' => $usuarioGlobal['telefone'] ?? ''
                    ];
                }
            }
            
            // Se não tem telefone, tentar buscar de usuarios_globais pelo ID
            if (empty($usuarioData['telefone'])) {
                $telefoneUsuario = $db->fetch("SELECT telefone FROM usuarios_globais WHERE id = ?", [$usuarioId]);
                $usuarioData['telefone'] = $telefoneUsuario['telefone'] ?? '';
            }
            
            // Determinar se é delivery baseado na mesa selecionada
            $isDelivery = ($mesaId === '999');
            
            // Determinar tipo_entrega: preservar se existir, ou definir baseado em isDelivery
            $tipoEntrega = null;
            if ($isDelivery) {
                $tipoEntrega = 'delivery';
            } else if ($mesaId === '998') {
                $tipoEntrega = 'pickup';
            } else {
                $tipoEntrega = null;
            }
            
            // Preparar dados para atualização
            $updateData = [
                'idmesa' => $mesaId,
                'valor_total' => $valorTotal,
                'saldo_devedor' => $novoSaldoDevedor,
                'observacao' => $observacao,
                'usuario_id' => $usuarioId,
                'delivery' => $isDelivery ? 1 : 0,
                'tipo_entrega' => $tipoEntrega
            ];
            
            // Preservar TODOS os campos importantes de pedidos do cardápio online
            if (!empty($pedidoAtual['usuario_global_id'])) {
                // Preservar usuario_global_id (cliente do cardápio online)
                $updateData['usuario_global_id'] = $pedidoAtual['usuario_global_id'];
            }
            if (!empty($pedidoAtual['telefone_cliente'])) {
                // Preservar telefone_cliente
                $updateData['telefone_cliente'] = $pedidoAtual['telefone_cliente'];
            }
            if (!empty($pedidoAtual['cliente'])) {
                // Preservar nome do cliente
                $updateData['cliente'] = $pedidoAtual['cliente'];
            }
            // Preservar campos de pagamento Asaas se existirem
            if (!empty($pedidoAtual['asaas_payment_id'])) {
                $updateData['asaas_payment_id'] = $pedidoAtual['asaas_payment_id'];
            }
            if (!empty($pedidoAtual['asaas_payment_url'])) {
                $updateData['asaas_payment_url'] = $pedidoAtual['asaas_payment_url'];
            }
            // Preservar forma_pagamento se existir
            if (!empty($pedidoAtual['forma_pagamento'])) {
                $updateData['forma_pagamento'] = $pedidoAtual['forma_pagamento'];
            }
            
            // tudo ou nada: se qualquer item falhar, o pedido volta exatamente como estava
            $db->beginTransaction();
            try {
            // Atualizar dados do pedido incluindo saldo_devedor e campos preservados
            $db->update(
                'pedido',
                $updateData,
                'idpedido = ? AND tenant_id = ? AND filial_id = ?',
                [$pedidoId, $tenantId, $filialId]
            );
            
            // Remover itens antigos
            $db->delete('pedido_itens', 'pedido_id = ? AND tenant_id = ?', [$pedidoId, $tenantId]);
            
            // Adicionar novos itens
            foreach ($itens as $index => $item) {
                // Debug: Log do item
                error_log("Processando item $index: " . json_encode($item));
                
                // Preparar ingredientes
                $ingredientesCom = [];
                $ingredientesSem = [];
                
                if (isset($item['ingredientes_adicionados']) && is_array($item['ingredientes_adicionados'])) {
                    foreach ($item['ingredientes_adicionados'] as $ing) {
                        if (is_string($ing)) {
                            $ingredientesCom[] = $ing;
                        } elseif (is_array($ing) && isset($ing['nome'])) {
                            $ingredientesCom[] = $ing['nome'];
                        }
                    }
                }
                
                if (isset($item['ingredientes_removidos']) && is_array($item['ingredientes_removidos'])) {
                    foreach ($item['ingredientes_removidos'] as $ing) {
                        if (is_string($ing)) {
                            $ingredientesSem[] = $ing;
                        } elseif (is_array($ing) && isset($ing['nome'])) {
                            $ingredientesSem[] = $ing['nome'];
                        }
                    }
                }
                
                error_log("Ingredientes COM: " . implode(', ', $ingredientesCom));
                error_log("Ingredientes SEM: " . implode(', ', $ingredientesSem));
                
                $db->insert('pedido_itens', [
                    'pedido_id' => $pedidoId,
                    'produto_id' => $item['id'],
                    'quantidade' => $item['quantidade'],
                    'valor_unitario' => $item['preco'],
                    'valor_total' => $item['preco'] * $item['quantidade'],
                    'tamanho' => $item['tamanho'] ?? 'normal',
                    'observacao' => $item['observacao'] ?? '',
                    'ingredientes_com' => implode(', ', $ingredientesCom),
                    'ingredientes_sem' => implode(', ', $ingredientesSem),
                    'tenant_id' => $tenantId,
                    'filial_id' => $filialId
                ]);
            }
            
            $db->commit();
            } catch (\Throwable $erroSalvar) {
                $db->rollback();
                throw $erroSalvar;
            }

            // Buscar pedido atualizado para retornar
            $pedidoAtualizado = $db->fetch(
                "SELECT p.*, m.nome as mesa_nome
                 FROM pedido p
                 LEFT JOIN mesas m ON p.idmesa::varchar = m.id_mesa AND m.tenant_id = p.tenant_id AND m.filial_id = p.filial_id
                 WHERE p.idpedido = ? AND p.tenant_id = ? AND p.filial_id = ?",
                [$pedidoId, $tenantId, $filialId]
            );
            
            echo json_encode([
                'success' => true,
                'message' => 'Pedido atualizado com sucesso!',
                'pedido' => $pedidoAtualizado
            ]);
            break;
            
        case 'atualizar_mesa':
            $pedidoId = $_POST['pedido_id'] ?? '';
            $mesaId = $_POST['mesa_id'] ?? '';
            
            if (empty($pedidoId) || empty($mesaId)) {
                throw new \Exception('ID do pedido e mesa são obrigatórios');
            }
            
            // Para delivery, usar um ID especial
            if ($mesaId === '999') {
                // Já é delivery, manter
            } elseif (strpos($mesaId, ',') !== false) {
                // Múltiplas mesas - usar a primeira como principal
                $mesas = explode(',', $mesaId);
                $mesaId = trim($mesas[0]); // Usar primeira mesa como ID principal
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Determinar tipo_entrega baseado na nova mesa
            $isDelivery = ($mesaId === '999');
            $tipoEntrega = null;
            if ($isDelivery) {
                $tipoEntrega = 'delivery';
            } else if ($mesaId === '998') {
                $tipoEntrega = 'pickup';
            } else {
                $tipoEntrega = null; // Mesa ou comanda
            }

            // Atualizar mesa do pedido e tipo de entrega
            $db->update(
                'pedido',
                [
                    'idmesa' => $mesaId,
                    'delivery' => $isDelivery ? 1 : 0,
                    'tipo_entrega' => $tipoEntrega
                ],
                'idpedido = ? AND tenant_id = ? AND filial_id = ?',
                [$pedidoId, $tenantId, $filialId]
            );
            
        echo json_encode([
            'success' => true,
            'message' => 'Mesa do pedido atualizada com sucesso!'
        ]);
        break;

    case 'fechar_mesa':
        $mesaId = $_POST['mesa_id'] ?? '';
        
        if (empty($mesaId)) {
            throw new \Exception('ID da mesa é obrigatório');
        }
        
        $db = \System\Database::getInstance();
        $session = \System\Session::getInstance();
        $tenantId = $session->getTenantId();
        
        if (!$tenantId) {
            throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
        }
        
        $filialId = $session->getFilialId();
        
        // Se não há filial específica, usar filial padrão do tenant
        if ($filialId === null) {
            $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
            $filialId = $filial_padrao ? $filial_padrao['id'] : null;
        }
        
        // Buscar pedidos ativos da mesa (excluindo quitados)
        $pedidos = $db->fetchAll(
            "SELECT * FROM pedido WHERE idmesa::varchar = ? AND tenant_id = ? AND filial_id = ? AND status NOT IN ('Finalizado', 'Cancelado') AND status_pagamento != 'quitado'",
            [$mesaId, $tenantId, $filialId]
        );
        
        if (empty($pedidos)) {
            throw new \Exception('Nenhum pedido ativo encontrado para esta mesa');
        }
        
        // Atualizar status de todos os pedidos para 'Finalizado'
        foreach ($pedidos as $pedido) {
            $db->update(
                'pedido',
                ['status' => 'Finalizado'],
                'idpedido = ? AND tenant_id = ? AND filial_id = ?',
                [$pedido['idpedido'], $tenantId, $filialId]
            );
        }
        
        // Atualizar status da mesa para livre (se não for delivery)
        if ($mesaId !== '999') {
            $db->update(
                'mesas',
                ['status' => '1'],
                'id_mesa = ? AND tenant_id = ? AND filial_id = ?',
                [$mesaId, $tenantId, $filialId]
            );
        }
        
        echo json_encode([
            'success' => true,
            'message' => 'Mesa fechada com sucesso! ' . count($pedidos) . ' pedido(s) finalizado(s).'
        ]);
        break;

    case 'fechar_pedido':
        $pedidoId = $_POST['pedido_id'] ?? '';
        $formaPagamento = $_POST['forma_pagamento'] ?? '';
        $trocoPara = $_POST['troco_para'] ?? '';
        $observacaoFechamento = $_POST['observacao_fechamento'] ?? '';
        
        if (empty($pedidoId) || empty($formaPagamento)) {
            throw new \Exception('ID do pedido e forma de pagamento são obrigatórios');
        }
        
        $db = \System\Database::getInstance();
        $session = \System\Session::getInstance();
        $tenantId = $session->getTenantId();
        
        if (!$tenantId) {
            throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
        }
        
        $filialId = $session->getFilialId();
        
        // Se não há filial específica, usar filial padrão do tenant
        if ($filialId === null) {
            $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
            $filialId = $filial_padrao ? $filial_padrao['id'] : null;
        }
        
        // Buscar pedido
        $pedido = $db->fetch(
            "SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
            [$pedidoId, $tenantId, $filialId]
        );
        
        if (!$pedido) {
            // Debug: verificar se o pedido existe sem filtro de filial
            $pedido_debug = $db->fetch(
                "SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ?",
                [$pedidoId, $tenantId]
            );
            
            if ($pedido_debug) {
                error_log("Pedido encontrado mas com filial diferente: " . json_encode($pedido_debug));
                throw new \Exception('Pedido encontrado mas pertence a outra filial. Filial do pedido: ' . ($pedido_debug['filial_id'] ?? 'NULL') . ', Filial atual: ' . ($filialId ?? 'NULL'));
            } else {
                throw new \Exception('Pedido não encontrado para este tenant');
            }
        }
        
        // Atualizar pedido
        $db->update(
            'pedido',
            [
                'status' => 'Finalizado',
                'forma_pagamento' => $formaPagamento,
                'troco_para' => $trocoPara ?: null,
                'observacao' => $observacaoFechamento ? ($pedido['observacao'] . "\n\nFechamento: " . $observacaoFechamento) : $pedido['observacao']
            ],
            'idpedido = ? AND tenant_id = ? AND filial_id = ?',
            [$pedidoId, $tenantId, $filialId]
        );
        
        // Se não for delivery, liberar a mesa
        if ($pedido['idmesa'] !== '999') {
            $db->update(
                'mesas',
                ['status' => '1'],
                'id_mesa = ? AND tenant_id = ? AND filial_id = ?',
                [$pedido['idmesa'], $tenantId, $filialId]
            );
        }
        
        echo json_encode([
            'success' => true,
            'message' => 'Pedido fechado com sucesso!'
        ]);
        break;

    case 'fechar_pedido_delivery':
        $pedidoId = $_POST['pedido_id'] ?? '';
        $formaPagamento = $_POST['forma_pagamento'] ?? '';
        $trocoPara = $_POST['troco_para'] ?? '';
        $observacaoFechamento = $_POST['observacao_fechamento'] ?? '';

        if (empty($pedidoId) || empty($formaPagamento)) {
            throw new \Exception('ID do pedido e forma de pagamento são obrigatórios');
        }

        $db = \System\Database::getInstance();
        $session = \System\Session::getInstance();
        $tenantId = $session->getTenantId();
        
        if (!$tenantId) {
            throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
        }
        
        $filialId = $session->getFilialId();
        
        // Se não há filial específica, usar filial padrão do tenant
        if ($filialId === null) {
            $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
            $filialId = $filial_padrao ? $filial_padrao['id'] : null;
        }

        // Buscar pedido de delivery
        $pedido = $db->fetch(
            "SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ? AND delivery = true",
            [$pedidoId, $tenantId, $filialId]
        );

        if (!$pedido) {
            throw new \Exception('Pedido de delivery não encontrado');
        }

        if ($pedido['status'] === 'Finalizado' || $pedido['status'] === 'Cancelado') {
            throw new \Exception('Pedido já foi finalizado ou cancelado');
        }

        // Atualizar pedido de delivery
        $db->update(
            'pedido',
            [
                'status' => 'Finalizado',
                'forma_pagamento' => $formaPagamento,
                'troco_para' => $trocoPara ?: null,
                'observacao' => $observacaoFechamento ? ($pedido['observacao'] . "\n\nFechamento: " . $observacaoFechamento) : $pedido['observacao']
            ],
            'idpedido = ? AND tenant_id = ? AND filial_id = ?',
            [$pedidoId, $tenantId, $filialId]
        );

        // Não liberar mesa para delivery (mesmo que tenha mesa_id, é delivery)

        echo json_encode([
            'success' => true,
            'message' => 'Pedido de delivery fechado com sucesso!'
        ]);
        break;

        case 'consultar_pagamento_asaas':
            $pedidoId = $_GET['pedido_id'] ?? $_POST['pedido_id'] ?? '';
            
            if (empty($pedidoId)) {
                throw new \Exception('ID do pedido é obrigatório');
            }
            
            $db = \System\Database::getInstance();
            $session = \System\Session::getInstance();
            $tenantId = $session->getTenantId();
            
            if (!$tenantId) {
                throw new \Exception("Tenant ID não encontrado na sessão. Faça login novamente.");
            }
            
            $filialId = $session->getFilialId();
            if ($filialId === null) {
                $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
                $filialId = $filial_padrao ? $filial_padrao['id'] : null;
            }
            
            // Buscar pedido
            $pedido = $db->fetch(
                "SELECT asaas_payment_id, tenant_id, filial_id, valor_total FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                [$pedidoId, $tenantId, $filialId]
            );
            
            if (!$pedido || !$pedido['asaas_payment_id']) {
                throw new \Exception('Pedido não encontrado ou não possui pagamento Asaas');
            }
            
            // Get Asaas configuration
            require_once __DIR__ . '/../model/AsaasInvoice.php';
            $asaasInvoice = new AsaasInvoice();
            $asaasConfig = $asaasInvoice->getAsaasConfig($tenantId, $filialId);
            
            if (!$asaasConfig || !$asaasConfig['asaas_enabled'] || empty($asaasConfig['asaas_api_key'])) {
                throw new \Exception('Integração Asaas não configurada');
            }
            
            $api_url = $asaasConfig['asaas_api_url'] ?? 'https://sandbox.asaas.com/api/v3';
            $api_key = $asaasConfig['asaas_api_key'];
            
            // Consult payment status in Asaas
            $url = $api_url . '/payments/' . $pedido['asaas_payment_id'];
            $headers = [
                'access_token: ' . $api_key,
                'Content-Type: application/json',
                'User-Agent: DivinoSYS/2.0'
            ];
            
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            
            if ($httpCode !== 200) {
                throw new \Exception('Erro ao consultar pagamento no Asaas (HTTP ' . $httpCode . ')');
            }
            
            $paymentData = json_decode($response, true);
            
            if (!$paymentData || !isset($paymentData['status'])) {
                throw new \Exception('Resposta inválida do Asaas');
            }
            
            // Map Asaas status to internal status
            $statusMap = [
                'PENDING' => 'pendente',
                'CONFIRMED' => 'quitado',
                'RECEIVED' => 'quitado',
                'OVERDUE' => 'pendente',
                'REFUNDED' => 'cancelado',
                'RECEIVED_IN_CASH' => 'quitado',
                'REFUND_REQUESTED' => 'cancelado',
                'CHARGEBACK_REQUESTED' => 'cancelado',
                'CHARGEBACK_DISPUTE' => 'cancelado',
                'AWAITING_CHARGEBACK_REVERSAL' => 'cancelado',
                'DUNNING_REQUESTED' => 'pendente',
                'DUNNING_RECEIVED' => 'quitado',
                'AWAITING_RISK_ANALYSIS' => 'pendente'
            ];
            
            $asaasStatus = $paymentData['status'];
            $newStatusPagamento = $statusMap[$asaasStatus] ?? 'pendente';
            $valorPago = 0;
            $saldoDevedor = $pedido['valor_total'];
            
            // If payment confirmed/received, mark as paid
            if ($asaasStatus === 'CONFIRMED' || $asaasStatus === 'RECEIVED' || $asaasStatus === 'RECEIVED_IN_CASH') {
                $valorPago = floatval($paymentData['value'] ?? $pedido['valor_total']);
                $saldoDevedor = max(0, $pedido['valor_total'] - $valorPago);
            }
            
            // Update pedido with payment status
            $updateData = [
                'status_pagamento' => $newStatusPagamento,
                'valor_pago' => $valorPago,
                'saldo_devedor' => $saldoDevedor,
                'updated_at' => date('Y-m-d H:i:s')
            ];
            
            // If payment was confirmed, update order status to Finalizado
            if ($newStatusPagamento === 'quitado') {
                $updateData['status'] = 'Finalizado';
            }
            
            $db->update('pedido', $updateData, 'idpedido = ?', [$pedidoId]);
            
            echo json_encode([
                'success' => true,
                'message' => 'Status do pagamento atualizado',
                'status_pagamento' => $newStatusPagamento,
                'status_asaas' => $asaasStatus,
                'valor_pago' => $valorPago,
                'saldo_devedor' => $saldoDevedor
            ]);
            break;

        default:
            throw new \Exception('Ação não encontrada: ' . $action);
    }
    
} catch (\Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>