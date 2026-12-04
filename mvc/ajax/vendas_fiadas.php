<?php
session_start();
require_once __DIR__ . '/../../system/Config.php';
require_once __DIR__ . '/../../system/Database.php';

// Configurar headers para JSON
header('Content-Type: application/json');

// Verificar se o usuário está logado
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Usuário não autenticado']);
    exit;
}

$tenantId = $_SESSION['tenant_id'] ?? 1;
$filialId = $_SESSION['filial_id'] ?? 1;
$acao = $_POST['acao'] ?? '';

try {
    $db = \System\Database::getInstance();
    $pdo = $db->getConnection();
    
    switch ($acao) {
        case 'listar_vendas':
            listarVendasFiadas($pdo, $tenantId, $filialId);
            break;
            
        case 'listar_vendas_filtradas':
            listarVendasFiadasFiltradas($pdo, $tenantId, $filialId);
            break;
            
        case 'listar_produtos':
            listarProdutos($pdo, $tenantId);
            break;
            
        case 'criar_venda':
            criarVendaFiada($pdo, $tenantId, $filialId);
            break;
            
        case 'obter_detalhes_venda':
            obterDetalhesVenda($pdo, $tenantId);
            break;
            
        case 'obter_detalhes_completos':
            obterDetalhesCompletos($pdo, $tenantId);
            break;
            
        case 'registrar_pagamento':
            registrarPagamento($pdo, $tenantId, $filialId);
            break;
            
        case 'listar_vendas_pendentes_cliente':
            listarVendasPendentesCliente($pdo, $tenantId, $filialId);
            break;
            
        case 'pagamento_lote_cliente':
            pagamentoLoteCliente($pdo, $tenantId, $filialId);
            break;
            
        default:
            echo json_encode(['success' => false, 'message' => 'Ação não reconhecida']);
    }
    
} catch (Exception $e) {
    error_log("Erro em vendas_fiadas.php: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Erro interno do servidor']);
}

function listarVendasFiadas($pdo, $tenantId, $filialId) {
    $sql = "
        SELECT 
            vf.id,
            vf.data_venda,
            vf.data_vencimento,
            vf.valor_total,
            vf.valor_pago,
            vf.saldo_devedor,
            vf.status,
            vf.observacoes,
            cf.nome as cliente_nome,
            cf.telefone as cliente_telefone
        FROM vendas_fiadas vf
        JOIN clientes_fiado cf ON vf.cliente_id = cf.id
        WHERE vf.tenant_id = ? AND vf.filial_id = ?
        ORDER BY vf.data_venda DESC
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$tenantId, $filialId]);
    $vendas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['success' => true, 'vendas' => $vendas]);
}

function listarVendasFiadasFiltradas($pdo, $tenantId, $filialId) {
    $status = $_POST['status'] ?? '';
    $cliente = $_POST['cliente'] ?? '';
    $dataInicio = $_POST['data_inicio'] ?? '';
    $dataFim = $_POST['data_fim'] ?? '';
    
    $sql = "
        SELECT 
            vf.id,
            vf.data_venda,
            vf.data_vencimento,
            vf.valor_total,
            vf.valor_pago,
            vf.saldo_devedor,
            vf.status,
            vf.observacoes,
            cf.nome as cliente_nome,
            cf.telefone as cliente_telefone
        FROM vendas_fiadas vf
        JOIN clientes_fiado cf ON vf.cliente_id = cf.id
        WHERE vf.tenant_id = ? AND vf.filial_id = ?
    ";
    
    $params = [$tenantId, $filialId];
    
    if (!empty($status)) {
        $sql .= " AND vf.status = ?";
        $params[] = $status;
    }
    
    if (!empty($cliente)) {
        $sql .= " AND vf.cliente_id = ?";
        $params[] = $cliente;
    }
    
    if (!empty($dataInicio)) {
        $sql .= " AND vf.data_venda >= ?";
        $params[] = $dataInicio;
    }
    
    if (!empty($dataFim)) {
        $sql .= " AND vf.data_venda <= ?";
        $params[] = $dataFim;
    }
    
    $sql .= " ORDER BY vf.data_venda DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $vendas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['success' => true, 'vendas' => $vendas]);
}

function listarProdutos($pdo, $tenantId) {
    $sql = "
        SELECT id, nome, preco, categoria_id
        FROM produtos 
        WHERE tenant_id = ? AND ativo = true
        ORDER BY nome
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$tenantId]);
    $produtos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['success' => true, 'produtos' => $produtos]);
}

function criarVendaFiada($pdo, $tenantId, $filialId) {
    $clienteId = $_POST['cliente_id'] ?? '';
    $dataVencimento = $_POST['data_vencimento'] ?? '';
    $valorTotal = floatval($_POST['valor_total'] ?? 0);
    $desconto = floatval($_POST['desconto'] ?? 0);
    $observacoes = $_POST['observacoes'] ?? '';
    
    // Validar dados obrigatórios
    if (empty($clienteId) || empty($dataVencimento) || $valorTotal <= 0) {
        echo json_encode(['success' => false, 'message' => 'Dados obrigatórios não preenchidos']);
        return;
    }
    
    $pdo->beginTransaction();
    
    try {
        // Calcular valor final com desconto
        $valorFinal = $valorTotal - $desconto;
        
        // Inserir venda fiada
        $sqlVenda = "
            INSERT INTO vendas_fiadas (
                tenant_id, filial_id, cliente_id, data_venda, data_vencimento,
                valor_total, valor_desconto, valor_final, valor_pago, saldo_devedor,
                status, observacoes, created_at
            ) VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, 0, ?, 'pendente', ?, NOW())
        ";
        
        $stmt = $pdo->prepare($sqlVenda);
        $stmt->execute([
            $tenantId, $filialId, $clienteId, $dataVencimento,
            $valorTotal, $desconto, $valorFinal, $valorFinal, $observacoes
        ]);
        
        $vendaId = $pdo->lastInsertId();
        
        // Processar produtos se fornecidos
        if (isset($_POST['produto_id']) && is_array($_POST['produto_id'])) {
            $produtoIds = $_POST['produto_id'];
            $quantidades = $_POST['quantidade'] ?? [];
            $precosUnitarios = $_POST['preco_unitario'] ?? [];
            
            for ($i = 0; $i < count($produtoIds); $i++) {
                if (!empty($produtoIds[$i])) {
                    $sqlItem = "
                        INSERT INTO vendas_fiadas_itens (
                            venda_id, produto_id, quantidade, preco_unitario, 
                            subtotal, created_at
                        ) VALUES (?, ?, ?, ?, ?, NOW())
                    ";
                    
                    $quantidade = floatval($quantidades[$i] ?? 1);
                    $precoUnitario = floatval($precosUnitarios[$i] ?? 0);
                    $subtotal = $quantidade * $precoUnitario;
                    
                    $stmt = $pdo->prepare($sqlItem);
                    $stmt->execute([
                        $vendaId, $produtoIds[$i], $quantidade, $precoUnitario, $subtotal
                    ]);
                }
            }
        }
        
        // Registrar movimentação financeira
        $sqlMovimentacao = "
            INSERT INTO movimentacoes_financeiras (
                tenant_id, filial_id, tipo, categoria_id, conta_id, descricao,
                valor, data_movimentacao, created_at
            ) VALUES (?, ?, 'entrada', 1, 1, ?, ?, NOW(), NOW())
        ";

        $descricao = "Venda fiada - Cliente ID: $clienteId";
        $stmt = $pdo->prepare($sqlMovimentacao);
        $stmt->execute([$tenantId, $filialId, $descricao, $valorFinal]);
        
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Venda fiada criada com sucesso', 'venda_id' => $vendaId]);
        
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function obterDetalhesVenda($pdo, $tenantId) {
    $vendaId = $_POST['venda_id'] ?? '';
    
    if (empty($vendaId)) {
        echo json_encode(['success' => false, 'message' => 'ID da venda não fornecido']);
        return;
    }
    
    $sql = "
        SELECT 
            vf.*,
            cf.nome as cliente_nome,
            cf.telefone as cliente_telefone,
            cf.email as cliente_email
        FROM vendas_fiadas vf
        JOIN clientes_fiado cf ON vf.cliente_id = cf.id
        WHERE vf.id = ? AND vf.tenant_id = ?
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$vendaId, $tenantId]);
    $venda = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$venda) {
        echo json_encode(['success' => false, 'message' => 'Venda não encontrada']);
        return;
    }
    
    echo json_encode(['success' => true, 'venda' => $venda]);
}

function obterDetalhesCompletos($pdo, $tenantId) {
    $vendaId = $_POST['venda_id'] ?? '';
    
    if (empty($vendaId)) {
        echo json_encode(['success' => false, 'message' => 'ID da venda não fornecido']);
        return;
    }
    
    // Obter dados da venda
    $sqlVenda = "
        SELECT 
            vf.*,
            cf.nome as cliente_nome,
            cf.telefone as cliente_telefone,
            cf.email as cliente_email,
            cf.endereco as cliente_endereco
        FROM vendas_fiadas vf
        JOIN clientes_fiado cf ON vf.cliente_id = cf.id
        WHERE vf.id = ? AND vf.tenant_id = ?
    ";
    
    $stmt = $pdo->prepare($sqlVenda);
    $stmt->execute([$vendaId, $tenantId]);
    $venda = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$venda) {
        echo json_encode(['success' => false, 'message' => 'Venda não encontrada']);
        return;
    }
    
    // Obter itens da venda
    $sqlItens = "
        SELECT 
            vfi.*,
            p.nome as produto_nome,
            p.descricao as produto_descricao
        FROM vendas_fiadas_itens vfi
        LEFT JOIN produtos p ON vfi.produto_id = p.id
        WHERE vfi.venda_id = ?
        ORDER BY vfi.id
    ";
    
    $stmt = $pdo->prepare($sqlItens);
    $stmt->execute([$vendaId]);
    $itens = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Obter histórico de pagamentos
    $sqlPagamentos = "
        SELECT *
        FROM pagamentos_fiado
        WHERE venda_fiada_id = ?
        ORDER BY data_pagamento DESC
    ";
    
    $stmt = $pdo->prepare($sqlPagamentos);
    $stmt->execute([$vendaId]);
    $pagamentos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Gerar HTML dos detalhes
    $html = gerarHtmlDetalhesVenda($venda, $itens, $pagamentos);
    
    echo json_encode(['success' => true, 'html' => $html]);
}

function registrarPagamento($pdo, $tenantId, $filialId) {
    $vendaId = $_POST['venda_id'] ?? '';
    $valorPagamento = floatval($_POST['valor_pagamento'] ?? 0);
    $formaPagamento = $_POST['forma_pagamento'] ?? '';
    $observacoes = $_POST['observacoes_pagamento'] ?? '';
    
    if (empty($vendaId) || $valorPagamento <= 0 || empty($formaPagamento)) {
        echo json_encode(['success' => false, 'message' => 'Dados obrigatórios não preenchidos']);
        return;
    }
    
    $pdo->beginTransaction();
    
    try {
        // Obter dados atuais da venda
        $sqlVenda = "SELECT * FROM vendas_fiadas WHERE id = ? AND tenant_id = ?";
        $stmt = $pdo->prepare($sqlVenda);
        $stmt->execute([$vendaId, $tenantId]);
        $venda = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$venda) {
            throw new Exception('Venda não encontrada');
        }
        
        // Verificar se o valor do pagamento não excede o saldo devedor
        if ($valorPagamento > $venda['saldo_devedor']) {
            throw new Exception('Valor do pagamento excede o saldo devedor');
        }
        
        // Inserir pagamento
        $sqlPagamento = "
            INSERT INTO pagamentos_fiado (
                venda_fiada_id, valor_pago, forma_pagamento, data_pagamento,
                observacoes, tenant_id, filial_id, created_at
            ) VALUES (?, ?, ?, NOW(), ?, ?, ?, NOW())
        ";
        
        $stmt = $pdo->prepare($sqlPagamento);
        $stmt->execute([$vendaId, $valorPagamento, $formaPagamento, $observacoes, $tenantId, $filialId]);
        
        // Atualizar venda
        $novoValorPago = $venda['valor_pago'] + $valorPagamento;
        $novoSaldoDevedor = $venda['saldo_devedor'] - $valorPagamento;
        $novoStatus = $novoSaldoDevedor <= 0 ? 'pago' : 'parcial';
        
        $sqlUpdateVenda = "
            UPDATE vendas_fiadas 
            SET valor_pago = ?, saldo_devedor = ?, status = ?, updated_at = NOW()
            WHERE id = ?
        ";
        
        $stmt = $pdo->prepare($sqlUpdateVenda);
        $stmt->execute([$novoValorPago, $novoSaldoDevedor, $novoStatus, $vendaId]);
        
        // Registrar movimentação financeira
        $sqlMovimentacao = "
            INSERT INTO movimentacoes_financeiras (
                tenant_id, filial_id, tipo, categoria_id, conta_id, descricao,
                valor, data_movimentacao, created_at
            ) VALUES (?, ?, 'entrada', 2, 1, ?, ?, NOW(), NOW())
        ";

        $descricao = "Pagamento fiado - Venda ID: $vendaId - $formaPagamento";
        $stmt = $pdo->prepare($sqlMovimentacao);
        $stmt->execute([$tenantId, $filialId, $descricao, $valorPagamento]);
        
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'Pagamento registrado com sucesso']);
        
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function gerarHtmlDetalhesVenda($venda, $itens, $pagamentos) {
    $statusClass = '';
    $statusText = '';
    
    switch($venda['status']) {
        case 'pendente':
            $statusClass = 'bg-warning';
            $statusText = 'Pendente';
            break;
        case 'parcial':
            $statusClass = 'bg-info';
            $statusText = 'Pago Parcial';
            break;
        case 'pago':
            $statusClass = 'bg-success';
            $statusText = 'Pago';
            break;
        case 'vencido':
            $statusClass = 'bg-danger';
            $statusText = 'Vencido';
            break;
    }
    
    $html = "
        <div class='row'>
            <div class='col-md-6'>
                <h5>Informações da Venda</h5>
                <table class='table table-sm'>
                    <tr><td><strong>ID:</strong></td><td>{$venda['id']}</td></tr>
                    <tr><td><strong>Data:</strong></td><td>" . date('d/m/Y H:i', strtotime($venda['data_venda'])) . "</td></tr>
                    <tr><td><strong>Vencimento:</strong></td><td>" . date('d/m/Y', strtotime($venda['data_vencimento'])) . "</td></tr>
                    <tr><td><strong>Status:</strong></td><td><span class='badge $statusClass'>$statusText</span></td></tr>
                </table>
            </div>
            <div class='col-md-6'>
                <h5>Informações do Cliente</h5>
                <table class='table table-sm'>
                    <tr><td><strong>Nome:</strong></td><td>{$venda['cliente_nome']}</td></tr>
                    <tr><td><strong>Telefone:</strong></td><td>{$venda['cliente_telefone']}</td></tr>
                    <tr><td><strong>Email:</strong></td><td>{$venda['cliente_email']}</td></tr>
                </table>
            </div>
        </div>
        
        <div class='row mt-3'>
            <div class='col-md-6'>
                <h5>Valores</h5>
                <table class='table table-sm'>
                    <tr><td><strong>Valor Total:</strong></td><td>R$ " . number_format($venda['valor_total'], 2, ',', '.') . "</td></tr>
                    <tr><td><strong>Desconto:</strong></td><td>R$ " . number_format($venda['valor_desconto'], 2, ',', '.') . "</td></tr>
                    <tr><td><strong>Valor Final:</strong></td><td>R$ " . number_format($venda['valor_final'], 2, ',', '.') . "</td></tr>
                    <tr><td><strong>Valor Pago:</strong></td><td>R$ " . number_format($venda['valor_pago'], 2, ',', '.') . "</td></tr>
                    <tr><td><strong>Saldo Devedor:</strong></td><td><strong>R$ " . number_format($venda['saldo_devedor'], 2, ',', '.') . "</strong></td></tr>
                </table>
            </div>
        </div>
    ";
    
    if (!empty($itens)) {
        $html .= "
            <div class='row mt-3'>
                <div class='col-12'>
                    <h5>Itens da Venda</h5>
                    <table class='table table-sm'>
                        <thead>
                            <tr>
                                <th>Produto</th>
                                <th>Quantidade</th>
                                <th>Preço Unitário</th>
                                <th>Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
        ";
        
        foreach ($itens as $item) {
            $html .= "
                <tr>
                    <td>{$item['produto_nome']}</td>
                    <td>{$item['quantidade']}</td>
                    <td>R$ " . number_format($item['preco_unitario'], 2, ',', '.') . "</td>
                    <td>R$ " . number_format($item['subtotal'], 2, ',', '.') . "</td>
                </tr>
            ";
        }
        
        $html .= "
                        </tbody>
                    </table>
                </div>
            </div>
        ";
    }
    
    if (!empty($pagamentos)) {
        $html .= "
            <div class='row mt-3'>
                <div class='col-12'>
                    <h5>Histórico de Pagamentos</h5>
                    <table class='table table-sm'>
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>Valor</th>
                                <th>Forma de Pagamento</th>
                                <th>Observações</th>
                            </tr>
                        </thead>
                        <tbody>
        ";
        
        foreach ($pagamentos as $pagamento) {
            $html .= "
                <tr>
                    <td>" . date('d/m/Y H:i', strtotime($pagamento['data_pagamento'])) . "</td>
                    <td>R$ " . number_format($pagamento['valor_pago'], 2, ',', '.') . "</td>
                    <td>{$pagamento['forma_pagamento']}</td>
                    <td>{$pagamento['observacoes']}</td>
                </tr>
            ";
        }
        
        $html .= "
                        </tbody>
                    </table>
                </div>
            </div>
        ";
    }
    
    if (!empty($venda['observacoes'])) {
        $html .= "
            <div class='row mt-3'>
                <div class='col-12'>
                    <h5>Observações</h5>
                    <p>{$venda['observacoes']}</p>
                </div>
            </div>
        ";
    }
    
    return $html;
}

function listarVendasPendentesCliente($pdo, $tenantId, $filialId) {
    $clienteId = $_POST['cliente_id'] ?? '';
    $origem = $_POST['origem'] ?? 'clientes_fiado';
    if (empty($clienteId)) {
        echo json_encode(['success' => false, 'message' => 'Cliente não informado']);
        return;
    }

    if ($origem === 'pedido') {
        $sql = "
            SELECT 
                p.idpedido as id,
                COALESCE(p.created_at, p.data::timestamp) as data_venda,
                p.valor_total,
                COALESCE(p.valor_pago, 0) as valor_pago,
                p.saldo_devedor,
                CASE WHEN p.saldo_devedor >= p.valor_total THEN 'pendente' ELSE 'parcial' END as status
            FROM pedido p
            WHERE p.usuario_global_id = ?
              AND p.tenant_id = ?
              AND p.filial_id = ?
              AND p.saldo_devedor > 0
            ORDER BY COALESCE(p.created_at, p.data::timestamp) ASC, p.idpedido ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$clienteId, $tenantId, $filialId]);
    } else {
        $sql = "
            SELECT 
                id,
                pedido_id,
                COALESCE((SELECT COALESCE(pp.created_at, pp.data::timestamp) FROM pedido pp WHERE pp.idpedido = vendas_fiadas.pedido_id), vendas_fiadas.data_vencimento::timestamp, vendas_fiadas.created_at) as data_venda,
                valor_total,
                COALESCE(valor_pago, 0) as valor_pago,
                (valor_total - COALESCE(valor_pago, 0)) as saldo_devedor,
                status
            FROM vendas_fiadas 
            WHERE cliente_id = ?
              AND tenant_id = ?
              AND status IN ('pendente', 'vencido')
              AND (valor_total - COALESCE(valor_pago, 0)) > 0.01
              AND NOT (COALESCE((SELECT SUM(pf.valor_pago) FROM pagamentos_pedido pf WHERE pf.pedido_id = vendas_fiadas.pedido_id AND pf.tenant_id = vendas_fiadas.tenant_id AND UPPER(pf.forma_pagamento) NOT IN ('FIADO', 'DESCONTO') AND pf.descricao ILIKE 'Pagamento de pedido fiado%'), 0) >= vendas_fiadas.valor_total - 0.01 OR EXISTS (SELECT 1 FROM pedido pq WHERE pq.idpedido = vendas_fiadas.pedido_id AND pq.valor_total > 0 AND (SELECT COALESCE(SUM(pp.valor_pago), 0) FROM pagamentos_pedido pp WHERE pp.pedido_id = vendas_fiadas.pedido_id AND pp.tenant_id = vendas_fiadas.tenant_id AND UPPER(pp.forma_pagamento) NOT IN ('FIADO', 'DESCONTO')) + COALESCE((SELECT SUM(da.valor_desconto) FROM descontos_aplicados da WHERE da.pedido_id = pq.idpedido AND da.tenant_id = vendas_fiadas.tenant_id), 0) >= pq.valor_total - 0.01))
            ORDER BY data_venda ASC, id ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$clienteId, $tenantId]);
    }

    $vendas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode(['success' => true, 'vendas' => $vendas]);
}

function pagamentoLoteCliente($pdo, $tenantId, $filialId) {
    $clienteId = $_POST['cliente_id'] ?? '';
    $valorPagamento = floatval($_POST['valor_pagamento'] ?? 0);
    $formaPagamento = $_POST['forma_pagamento'] ?? '';
    $origem = $_POST['origem'] ?? 'clientes_fiado';
    
    if (empty($clienteId) || $valorPagamento <= 0 || empty($formaPagamento)) {
        echo json_encode(['success' => false, 'message' => 'Dados obrigatórios não preenchidos (Valor, Forma de Pagamento)']);
        return;
    }
    
    $pdo->beginTransaction();
    
    try {
        if ($origem === 'pedido') {
            $sqlVendas = "
                SELECT 
                    idpedido as id,
                    valor_total,
                    COALESCE(valor_pago, 0) as valor_pago,
                    saldo_devedor
                FROM pedido 
                WHERE usuario_global_id = ? AND tenant_id = ? AND filial_id = ?
                  AND saldo_devedor > 0.01
                ORDER BY COALESCE(created_at, data::timestamp) ASC, idpedido ASC FOR UPDATE
            ";
            $stmt = $pdo->prepare($sqlVendas);
            $stmt->execute([$clienteId, $tenantId, $filialId]);
        } else {
            // Obter vendas não pagas do cliente_fiado
            $sqlVendas = "
                SELECT 
                    id,
                    valor_total,
                    COALESCE(valor_pago, 0) as valor_pago,
                    (valor_total - COALESCE(valor_pago, 0)) as saldo_devedor,
                    status,
                    CASE WHEN (COALESCE((SELECT SUM(pf.valor_pago) FROM pagamentos_pedido pf WHERE pf.pedido_id = vendas_fiadas.pedido_id AND pf.tenant_id = vendas_fiadas.tenant_id AND UPPER(pf.forma_pagamento) NOT IN ('FIADO', 'DESCONTO') AND pf.descricao ILIKE 'Pagamento de pedido fiado%'), 0) >= vendas_fiadas.valor_total - 0.01 OR EXISTS (SELECT 1 FROM pedido pq WHERE pq.idpedido = vendas_fiadas.pedido_id AND pq.valor_total > 0 AND (SELECT COALESCE(SUM(pp.valor_pago), 0) FROM pagamentos_pedido pp WHERE pp.pedido_id = vendas_fiadas.pedido_id AND pp.tenant_id = vendas_fiadas.tenant_id AND UPPER(pp.forma_pagamento) NOT IN ('FIADO', 'DESCONTO')) + COALESCE((SELECT SUM(da.valor_desconto) FROM descontos_aplicados da WHERE da.pedido_id = pq.idpedido AND da.tenant_id = vendas_fiadas.tenant_id), 0) >= pq.valor_total - 0.01)) THEN 1 ELSE 0 END AS ja_quitado_no_pedido
                FROM vendas_fiadas 
                WHERE cliente_id = ? AND tenant_id = ? AND status IN ('pendente', 'vencido')
                  AND (valor_total - COALESCE(valor_pago, 0)) > 0.01
                ORDER BY COALESCE((SELECT COALESCE(pp.created_at, pp.data::timestamp) FROM pedido pp WHERE pp.idpedido = vendas_fiadas.pedido_id), vendas_fiadas.data_vencimento::timestamp, vendas_fiadas.created_at) ASC, id ASC FOR UPDATE
            ";
            $stmt = $pdo->prepare($sqlVendas);
            $stmt->execute([$clienteId, $tenantId]);
        }
        $vendas = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Pedidos que já foram pagos na tela do pedido (PIX, dinheiro...) mas continuavam "pendentes" aqui: não são dívida.
        // Dá baixa neles (sem registrar recebimento, o dinheiro já entrou pelo pedido) e não aplica o valor recebido neles.
        if ($origem !== 'pedido') {
            $abertas = [];
            foreach ($vendas as $v) {
                if ((int)($v['ja_quitado_no_pedido'] ?? 0) === 1) {
                    $stmtJa = $pdo->prepare("UPDATE vendas_fiadas SET valor_pago = valor_total, status = 'pago', observacoes = TRIM(COALESCE(observacoes, '') || ' [Já pago na tela do pedido - baixa automática ' || to_char(NOW(), 'DD/MM/YYYY') || ']'), updated_at = NOW() WHERE id = ? AND tenant_id = ?");
                    $stmtJa->execute([$v['id'], $tenantId]);
                } else {
                    $abertas[] = $v;
                }
            }
            $vendas = $abertas;
        }

        // modo: "antigos" quita os pedidos mais antigos primeiro; "proporcional" divide o valor entre todos, na proporção do saldo de cada um
        $modo = (($_POST['modo'] ?? 'antigos') === 'proporcional') ? 'proporcional' : 'antigos';
        $totalAberto = 0.0;
        foreach ($vendas as $v) {
            $totalAberto += floatval($v['saldo_devedor']);
        }
        $totalAberto = round($totalAberto, 2);
        if (!$vendas || $totalAberto <= 0.01) {
            throw new Exception('Este cliente não tem pedidos em aberto para receber.');
        }
        if ($valorPagamento > $totalAberto + 0.009) {
            throw new Exception('O valor informado (R$ ' . number_format($valorPagamento, 2, ',', '.') . ') é maior que o total em aberto (R$ ' . number_format($totalAberto, 2, ',', '.') . ').');
        }
        $alocacao = alocarPagamentoFiado($vendas, $valorPagamento, $modo);
        $totalAplicado = 0.0;

        foreach ($vendas as $indice => $venda) {
            $valorPagarNestaVenda = $alocacao[$indice] ?? 0.0;
            if ($valorPagarNestaVenda <= 0) continue;
            $totalAplicado += $valorPagarNestaVenda;

            if ($origem === 'pedido') {
                $sqlPagamento = "
                    INSERT INTO pagamentos_pedido (
                        pedido_id, valor_pago, forma_pagamento,
                        descricao, tenant_id, filial_id, created_at, usuario_id, usuario_global_id
                    ) VALUES (?, ?, ?, 'Pagamento Fiado em Lote', ?, ?, NOW(), ?, ?)
                ";
                $stmtPagamento = $pdo->prepare($sqlPagamento);
                $stmtPagamento->execute([$venda['id'], $valorPagarNestaVenda, $formaPagamento, $tenantId, $filialId, $_SESSION['user_id'] ?? 1, $clienteId]);

                $novoValorPago = floatval($venda['valor_pago']) + $valorPagarNestaVenda;
                $novoSaldoDevedor = floatval($venda['saldo_devedor']) - $valorPagarNestaVenda;
                $novoStatus = $novoSaldoDevedor <= 0.01 ? 'concluido' : 'parcial';

                $sqlUpdateVenda = "
                    UPDATE pedido 
                    SET valor_pago = ?, saldo_devedor = ?, status_pagamento = ?, updated_at = NOW()
                    WHERE idpedido = ?
                ";
                $stmtUpdateVenda = $pdo->prepare($sqlUpdateVenda);
                $stmtUpdateVenda->execute([$novoValorPago, $novoSaldoDevedor, $novoStatus, $venda['id']]);
            } else {
                // Inserir pagamento fiado
                $sqlPagamento = "
                    INSERT INTO pagamentos_fiado (
                        venda_fiada_id, valor_pago, forma_pagamento, data_pagamento,
                        observacoes, tenant_id, filial_id, created_at
                    ) VALUES (?, ?, ?, NOW(), 'Pagamento em Lote', ?, ?, NOW())
                ";
                $stmtPagamento = $pdo->prepare($sqlPagamento);
                $stmtPagamento->execute([$venda['id'], $valorPagarNestaVenda, $formaPagamento, $tenantId, $filialId]);
                
                // Atualizar venda fiada
                $novoValorPago = floatval($venda['valor_pago']) + $valorPagarNestaVenda;
                $novoSaldoDevedor = floatval($venda['valor_total']) - $novoValorPago;
                $novoStatus = $novoSaldoDevedor <= 0.01 ? 'pago' : ($venda['status'] ?? 'pendente');
                
                $sqlUpdateVenda = "
                    UPDATE vendas_fiadas 
                    SET valor_pago = ?, status = ?, updated_at = NOW()
                    WHERE id = ?
                ";
                $stmtUpdateVenda = $pdo->prepare($sqlUpdateVenda);
                $stmtUpdateVenda->execute([$novoValorPago, $novoStatus, $venda['id']]);
            }
        }

        // Uma movimentação financeira para o recebimento inteiro
        $sqlMovimentacao = "
            INSERT INTO movimentacoes_financeiras (
                tenant_id, filial_id, tipo, categoria_id, conta_id, descricao,
                valor, data_movimentacao, created_at
            ) VALUES (?, ?, 'entrada', 2, 1, ?, ?, NOW(), NOW())
        ";
        $descricao = "Recebimento de fiado (" . ($modo === 'proporcional' ? 'rateio proporcional' : 'mais antigos primeiro') . ") - Cliente ID: {$clienteId} - $formaPagamento";
        $pdo->prepare($sqlMovimentacao)->execute([$tenantId, $filialId, $descricao, $totalAplicado]);
        
        // Atualizar saldo total do cliente fiado apenas se for origem de fiado
        if ($origem !== 'pedido') {
            $sqlUpdateCliente = "
                UPDATE clientes_fiado 
                SET saldo_devedor = COALESCE((SELECT SUM(valor_total - COALESCE(valor_pago, 0)) FROM vendas_fiadas
                        WHERE cliente_id = clientes_fiado.id AND status <> 'pago'), 0), updated_at = NOW()
                WHERE id = ? AND tenant_id = ?
            ";
            // recalcula em vez de subtrair: cobre também os pedidos baixados por já estarem pagos
            $stmtUpdateCliente = $pdo->prepare($sqlUpdateCliente);
            $stmtUpdateCliente->execute([$clienteId, $tenantId]);
        }
        
        $pdo->commit();
        $quitados = 0; $parciais = 0;
        foreach ($vendas as $indice => $venda) {
            $aplicado = $alocacao[$indice] ?? 0.0;
            if ($aplicado <= 0) continue;
            if ($aplicado >= floatval($venda['saldo_devedor']) - 0.005) $quitados++; else $parciais++;
        }
        $partes = [];
        if ($quitados) $partes[] = $quitados . ($quitados === 1 ? ' pedido quitado' : ' pedidos quitados');
        if ($parciais) $partes[] = $parciais . ($parciais === 1 ? ' pedido abatido em parte' : ' pedidos abatidos em parte');
        echo json_encode(['success' => true, 'message' => 'Recebimento de R$ ' . number_format($totalAplicado, 2, ',', '.') . ' registrado: ' . implode(' e ', $partes) . '.', 'quitados' => $quitados, 'parciais' => $parciais]);
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Erro em pagamentoLoteCliente: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Erro ao processar pagamento: ' . $e->getMessage()]);
    }
}

/** Divide o valor recebido entre os pedidos em aberto (em centavos, sem sobra nem falta). */
function alocarPagamentoFiado(array $vendas, float $valor, string $modo): array {
    $centavos = (int) round($valor * 100);
    $saldos = [];
    foreach ($vendas as $i => $v) {
        $saldos[$i] = max(0, (int) round(floatval($v['saldo_devedor']) * 100));
    }
    $total = array_sum($saldos);
    $aloc = array_fill_keys(array_keys($saldos), 0);
    if ($modo === 'proporcional' && $total > 0) {
        $distribuido = 0;
        foreach ($saldos as $i => $saldo) {
            $aloc[$i] = intdiv($centavos * $saldo, $total);
            $distribuido += $aloc[$i];
        }
        $resto = $centavos - $distribuido;      // centavos que sobraram da divisão: vão para os mais antigos
        foreach ($saldos as $i => $saldo) {
            if ($resto <= 0) break;
            $cabe = $saldo - $aloc[$i];
            $add = min($resto, $cabe);
            $aloc[$i] += $add;
            $resto -= $add;
        }
    } else {
        $resto = $centavos;
        foreach ($saldos as $i => $saldo) {
            if ($resto <= 0) break;
            $add = min($resto, $saldo);
            $aloc[$i] = $add;
            $resto -= $add;
        }
    }
    return array_map(fn($c) => $c / 100, $aloc);
}
