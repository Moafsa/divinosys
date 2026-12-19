<?php
$config = \System\Config::getInstance();
$session = \System\Session::getInstance();
$router = \System\Router::getInstance();
$db = \System\Database::getInstance();

// Ensure tenant and filial context
$context = \System\TenantHelper::ensureTenantContext();
$tenant = $context['tenant'];
$filial = $context['filial'];
$user = $session->getUser();

// Get tenant and filial from user session
if (!$tenant && $user) {
    $tenantId = $user['tenant_id'] ?? null;
    if ($tenantId) {
        $tenant = $db->fetch("SELECT * FROM tenants WHERE id = ?", [$tenantId]);
        if ($tenant) {
            $session->setTenant($tenant);
        }
    }
}

if (!$filial && $user) {
    $filialId = $user['filial_id'] ?? null;
    if ($filialId) {
        $filial = $db->fetch("SELECT * FROM filiais WHERE id = ?", [$filialId]);
        if ($filial) {
            $session->setFilial($filial);
        }
    }
}

// If no filial but we have tenant, use tenant as default filial
if (!$filial && $tenant) {
    $filial = [
        'id' => $tenant['id'],
        'tenant_id' => $tenant['id'],
        'nome' => $tenant['nome'],
        'endereco' => $tenant['endereco'],
        'telefone' => $tenant['telefone'],
        'email' => $tenant['email'],
        'cnpj' => $tenant['cnpj'],
        'logo_url' => $tenant['logo_url'],
        'status' => $tenant['status']
    ];
    $session->setFilial($filial);
    error_log("Financeiro: Using tenant as default filial for user {$user['id']}");
}

if (!$tenant || !$filial) {
    error_log("Financeiro: User {$user['id']} has no valid tenant/filial context");
    header('Location: index.php?view=login');
    exit;
}

// Filtros
$dataInicio = $_GET['data_inicio'] ?? date('Y-m-01');
$dataFim = $_GET['data_fim'] ?? date('Y-m-t');
$tipoFiltro = $_GET['tipo'] ?? 'todos';
$categoriaId = $_GET['categoria_id'] ?? '';
$contaId = $_GET['conta_id'] ?? '';
$statusFiltro = $_GET['status'] ?? 'todos';
// busca pelo número do pedido (na lista de Pedidos Quitados); procura em qualquer data, ignorando o período
$buscaPedido = preg_replace('/\D/', '', (string)($_GET['busca_pedido'] ?? ''));

// Buscar dados financeiros
$lancamentos = [];
$pedidosFinanceiros = [];
$resumoFinanceiro = [];

if ($tenant && $filial) {
    // Buscar lançamentos financeiros
    $whereConditions = ["l.tenant_id = ?", "l.filial_id = ?"];
    $params = [$tenant['id'], $filial['id']];
    
    if ($dataInicio && $dataFim) {
        $whereConditions[] = "COALESCE(l.data_lancamento::timestamp, l.created_at) BETWEEN ? AND ?";
        $params[] = $dataInicio . ' 00:00:00';
        $params[] = $dataFim . ' 23:59:59';
    }
    
    if ($tipoFiltro !== 'todos') {
        $whereConditions[] = "l.tipo_lancamento = ?";
        $params[] = $tipoFiltro;
    }
    
    if ($categoriaId) {
        $whereConditions[] = "l.categoria_id = ?";
        $params[] = $categoriaId;
    }
    
    if ($contaId) {
        $whereConditions[] = "l.conta_id = ?";
        $params[] = $contaId;
    }
    
    if ($statusFiltro !== 'todos') {
        $whereConditions[] = "l.status = ?";
        $params[] = $statusFiltro;
    }
    
    try {
        $lancamentos = $db->fetchAll(
            "SELECT l.*, l.tipo_lancamento as tipo, c.nome as categoria_nome, c.cor as categoria_cor, c.icone as categoria_icone,
                    cf.nome as conta_nome, cf.tipo as conta_tipo, cf.cor as conta_cor,
                    u.login as usuario_nome
             FROM lancamentos_financeiros l
             LEFT JOIN categorias_financeiras c ON l.categoria_id = c.id
             LEFT JOIN contas_financeiras cf ON l.conta_id = cf.id
             LEFT JOIN usuarios u ON l.usuario_id = u.id
             WHERE " . implode(' AND ', $whereConditions) . "
             ORDER BY COALESCE(l.data_lancamento::timestamp, l.created_at) DESC, l.created_at DESC",
            $params
        );
    } catch (Exception $e) {
        error_log("Erro ao buscar lançamentos financeiros: " . $e->getMessage());
        $lancamentos = [];
    }
    
    // Buscar TODOS os pedidos quitados (com e sem pagamentos fiado, considerando descontos)
    $pedidosFinanceiros = $db->fetchAll(
        "SELECT p.*, 
                COALESCE((SELECT SUM(da.valor_desconto) FROM descontos_aplicados da WHERE da.pedido_id = p.idpedido AND da.tenant_id = p.tenant_id AND da.filial_id = p.filial_id), 0) as total_descontos,
                COALESCE(SUM(CASE WHEN pp.forma_pagamento != 'FIADO' AND pp.forma_pagamento != 'DESCONTO' THEN pp.valor_pago ELSE 0 END), 0) as total_pago,
                COUNT(CASE WHEN pp.forma_pagamento != 'FIADO' AND pp.forma_pagamento != 'DESCONTO' THEN pp.id END) as qtd_pagamentos,
                STRING_AGG(DISTINCT CASE WHEN pp.forma_pagamento != 'FIADO' AND pp.forma_pagamento != 'DESCONTO' THEN pp.forma_pagamento END, ', ') as formas_pagamento,
                m.nome as mesa_nome,
                u.login as usuario_nome,
                t.nome as tenant_nome,
                f.nome as filial_nome
         FROM pedido p
         LEFT JOIN pagamentos_pedido pp ON p.idpedido = pp.pedido_id AND pp.tenant_id = p.tenant_id AND pp.filial_id = p.filial_id
         LEFT JOIN mesas m ON p.idmesa::varchar = m.id_mesa AND m.tenant_id = p.tenant_id AND m.filial_id = p.filial_id
         LEFT JOIN usuarios u ON p.usuario_id = u.id AND u.tenant_id = p.tenant_id
         LEFT JOIN tenants t ON p.tenant_id = t.id
         LEFT JOIN filiais f ON p.filial_id = f.id
         WHERE p.tenant_id = ? AND p.filial_id = ?
         " . ($buscaPedido !== '' ? "AND p.idpedido = ?" : "AND p.data BETWEEN ? AND ?") . "
         AND p.status_pagamento = 'quitado'
         GROUP BY p.idpedido, m.nome, u.login, t.nome, f.nome
         ORDER BY p.data DESC, p.hora_pedido DESC",
        $buscaPedido !== '' ? [$tenant['id'], $filial['id'], (int)$buscaPedido] : [$tenant['id'], $filial['id'], $dataInicio, $dataFim]
    );
    
    // A lista de pedidos quitados é paginada: cada pedido vira um bloco de HTML, e um período de meses (milhares de pedidos)
    // passava de 100 MB e derrubava a página. Os totais continuam calculados sobre TODOS os pedidos do período.
    $totalPedidosPeriodo = count($pedidosFinanceiros);
    $pedidosPorPagina = 100;
    $totalPaginasPedidos = max(1, (int)ceil($totalPedidosPeriodo / $pedidosPorPagina));
    $paginaPedidos = min($totalPaginasPedidos, max(1, (int)($_GET['pag_pedidos'] ?? 1)));
    $inicioPedidos = ($paginaPedidos - 1) * $pedidosPorPagina;
    if ($totalPedidosPeriodo > $pedidosPorPagina) {
        // mantém as posições originais (usadas nos ids do acordeão)
        $pedidosFinanceiros = array_slice($pedidosFinanceiros, $inicioPedidos, $pedidosPorPagina, true);
    }

    // Calcular resumo financeiro incluindo pedidos quitados
    try {
        $resumoFinanceiro = $db->fetch(
            "SELECT 
                COALESCE(SUM(CASE WHEN tipo_lancamento = 'receita' THEN valor ELSE 0 END), 0) as total_receitas,
                COALESCE(SUM(CASE WHEN tipo_lancamento = 'despesa' THEN valor ELSE 0 END), 0) as total_despesas,
                COALESCE(SUM(CASE WHEN tipo_lancamento = 'receita' THEN valor ELSE 0 END), 0) - 
                COALESCE(SUM(CASE WHEN tipo_lancamento = 'despesa' THEN valor ELSE 0 END), 0) as saldo_liquido,
                COUNT(*) as total_lancamentos
             FROM lancamentos_financeiros 
             WHERE tenant_id = ? AND filial_id = ?
             AND COALESCE(data_lancamento::timestamp, created_at) BETWEEN ? AND ?",
            [$tenant['id'], $filial['id'], $dataInicio . ' 00:00:00', $dataFim . ' 23:59:59']
        );
    } catch (Exception $e) {
        error_log("Erro ao calcular resumo financeiro: " . $e->getMessage());
        $resumoFinanceiro = [
            'total_receitas' => 0,
            'total_despesas' => 0,
            'saldo_liquido' => 0,
            'total_lancamentos' => 0
        ];
    }
    
    // Buscar valores dos pedidos quitados (considerando descontos aplicados)
    $receitasPedidos = $db->fetch(
        "SELECT 
            COALESCE(SUM(p.valor_total - COALESCE((SELECT SUM(da.valor_desconto) FROM descontos_aplicados da WHERE da.pedido_id = p.idpedido AND da.tenant_id = p.tenant_id AND da.filial_id = p.filial_id), 0)), 0) as total_faturamento,
            COALESCE(SUM((SELECT SUM(CASE WHEN pp.forma_pagamento != 'DESCONTO' THEN pp.valor_pago ELSE 0 END) FROM pagamentos_pedido pp WHERE pp.pedido_id = p.idpedido AND pp.tenant_id = p.tenant_id AND pp.filial_id = p.filial_id)), 0) as total_pago_real,
            COUNT(DISTINCT p.idpedido) as total_pedidos_quitados,
            COALESCE(SUM((SELECT SUM(da.valor_desconto) FROM descontos_aplicados da WHERE da.pedido_id = p.idpedido AND da.tenant_id = p.tenant_id AND da.filial_id = p.filial_id)), 0) as total_descontos
         FROM pedido p
         WHERE p.tenant_id = ? AND p.filial_id = ?
         AND p.data BETWEEN ? AND ?
         AND p.status_pagamento = 'quitado'",
        [$tenant['id'], $filial['id'], $dataInicio, $dataFim]
    );
    
    // Faturamento = valor_total dos pedidos menos descontos aplicados
    $resumoFinanceiro['total_receitas'] += $receitasPedidos['total_faturamento'];
    
    // Saldo Líquido = (Receitas de lançamentos + Faturamento líquido de pedidos) - Despesas
    // O faturamento já considera descontos aplicados
    $totalReceitasCompleto = $resumoFinanceiro['total_receitas'];
    $resumoFinanceiro['saldo_liquido'] = $totalReceitasCompleto - $resumoFinanceiro['total_despesas'];
    
    $resumoFinanceiro['total_lancamentos'] += $receitasPedidos['total_pedidos_quitados'];
}

// Resumo do topo da tela (mesmas definições da tela Relatórios):
//  faturado = vendas quitadas (já descontado o desconto) | caixa = dinheiro que realmente entrou | fiado = ainda a receber
$resumoTopo = ['faturado' => 0.0, 'entrou' => 0.0, 'despesas' => 0.0, 'resultado' => 0.0, 'fiado' => 0.0, 'fiado_clientes' => 0];
try {
    $tid = (int)$tenant['id'];
    $fid = (int)$filial['id'];
    $ts = $dataInicio . ' 00:00:00';
    $te = $dataFim . ' 23:59:59';
    $resumoTopo['faturado'] = (float)($db->fetch(
        "SELECT COALESCE(SUM(COALESCE((SELECT SUM(pp.valor_pago) FROM pagamentos_pedido pp
                                        WHERE pp.pedido_id = p.idpedido AND pp.tenant_id = p.tenant_id AND pp.filial_id = p.filial_id
                                          AND UPPER(pp.forma_pagamento) <> 'DESCONTO'), p.valor_total)), 0) AS v
           FROM pedido p WHERE p.tenant_id = ? AND p.filial_id = ? AND p.data BETWEEN ? AND ? AND p.status_pagamento = 'quitado'",
        [$tid, $fid, $dataInicio, $dataFim]
    )['v'] ?? 0);
    $entPed = (float)($db->fetch(
        "SELECT COALESCE(SUM(valor_pago), 0) AS v FROM pagamentos_pedido
          WHERE tenant_id = ? AND filial_id = ? AND created_at BETWEEN ? AND ? AND UPPER(forma_pagamento) NOT IN ('FIADO', 'DESCONTO')",
        [$tid, $fid, $ts, $te]
    )['v'] ?? 0);
    $entFiado = (float)($db->fetch(
        "SELECT COALESCE(SUM(valor_pago), 0) AS v FROM pagamentos_fiado
          WHERE tenant_id = ? AND filial_id = ? AND COALESCE(data_pagamento, created_at) BETWEEN ? AND ?",
        [$tid, $fid, $ts, $te]
    )['v'] ?? 0);
    $lanc = $db->fetch(
        "SELECT COALESCE(SUM(valor) FILTER (WHERE tipo_lancamento = 'receita'), 0) AS rec, COALESCE(SUM(valor) FILTER (WHERE tipo_lancamento = 'despesa'), 0) AS des
           FROM lancamentos_financeiros WHERE tenant_id = ? AND filial_id = ? AND COALESCE(data_lancamento::timestamp, created_at) BETWEEN ? AND ?",
        [$tid, $fid, $ts, $te]
    );
    $resumoTopo['entrou'] = $entPed + $entFiado + (float)($lanc['rec'] ?? 0);
    $resumoTopo['despesas'] = (float)($lanc['des'] ?? 0);
    $resumoTopo['resultado'] = $resumoTopo['entrou'] - $resumoTopo['despesas'];
    $fi = $db->fetch(
        "SELECT COALESCE(SUM(valor_total - COALESCE(valor_pago, 0)), 0) AS v, COUNT(DISTINCT cliente_id) AS c FROM vendas_fiadas
          WHERE tenant_id = ? AND status <> 'pago' AND (valor_total - COALESCE(valor_pago, 0)) > 0.01",
        [$tid]
    );
    $resumoTopo['fiado'] = (float)($fi['v'] ?? 0);
    $resumoTopo['fiado_clientes'] = (int)($fi['c'] ?? 0);
} catch (\Throwable $e) {
    error_log('Financeiro: resumo do topo - ' . $e->getMessage());
}

// Buscar categorias e contas para filtros
$categorias = $db->fetchAll(
    "SELECT * FROM categorias_financeiras WHERE tenant_id = ? AND filial_id = ? AND ativo = true ORDER BY nome",
    [$tenant['id'], $filial['id']]
);

$contas = $db->fetchAll(
    "SELECT * FROM contas_financeiras WHERE tenant_id = ? AND filial_id = ? AND ativo = true ORDER BY nome",
    [$tenant['id'], $filial['id']]
);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Financeiro - Divino Delivery</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="assets/css/sidebar.css" rel="stylesheet">
    <link href="assets/css/responsive-fix.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: <?php echo $tenant['cor_primaria'] ?? '#007bff'; ?>;
            --primary-light: <?php echo $tenant['cor_primaria'] ?? '#007bff'; ?>20;
        }
        .financial-card {
            border: none;
            border-radius: 15px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
            transition: transform 0.2s;
        }
        
        .financial-card:hover {
            transform: translateY(-2px);
        }
        
        .summary-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        
        .receita-card {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
        }
        
        .despesa-card {
            background: linear-gradient(135deg, #fc466b 0%, #3f5efb 100%);
            color: white;
        }
        
        .saldo-card {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            color: white;
        }
        
        .accordion-button:not(.collapsed) {
            background-color: #f8f9fa;
            border-color: #dee2e6;
        }
        
        .order-item {
            border-left: 4px solid #007bff;
            transition: all 0.3s ease;
        }
        
        .order-item:hover {
            border-left-color: #0056b3;
            background-color: #f8f9fa;
        }
        
        .status-badge {
            font-size: 0.75rem;
            padding: 0.25rem 0.5rem;
        }
        
        .filter-section {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 1.5rem;
            margin-bottom: 2rem;
        }
        
        .btn-action {
            padding: 0.25rem 0.5rem;
            font-size: 0.875rem;
            margin: 0.125rem;
        }
        
        .financial-table {
            font-size: 0.9rem;
        }
        
        .financial-table th {
            background-color: #f8f9fa;
            border-top: none;
            font-weight: 600;
        }
        
        .valor-positivo {
            color: #28a745;
            font-weight: 600;
        }
        
        .valor-negativo {
            color: #dc3545;
            font-weight: 600;
        }
        
        .loading {
            display: none;
        }
        
        .loading.show {
            display: block;
        }
        
        /* Responsividade */
        .main-content {
            margin-left: 60px;
            transition: margin-left 0.3s ease;
            min-height: 100vh;
            overflow-x: auto;
        }
        
        .sidebar.expanded + .main-content {
            margin-left: 250px;
        }
        
        @media (max-width: 768px) {
            .main-content {
                margin-left: 0;
            }
            
            .sidebar.expanded + .main-content {
                margin-left: 0;
            }
            
            .card {
                margin-bottom: 1rem;
            }
            
            .table-responsive {
                font-size: 0.875rem;
            }
        }
        

        /* ===== Celular ===== */
        @media (max-width: 768px) {
            .main-content { overflow-x: hidden; }
            .main-content > .p-4 { padding: 4.2rem .9rem 1.5rem !important; } /* espaço para o botão do menu */

            /* cabeçalho: título em cima, ações em grade de 2 colunas */
            .fin-head { flex-direction: column; align-items: stretch !important; gap: .9rem; }
            .fin-head h2 { font-size: 1.45rem; }
            .fin-acoes { display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; width: 100%; }
            .fin-acoes > .btn, .fin-acoes > .btn-group > .btn { width: 100%; margin: 0 !important; white-space: normal; padding: .55rem .4rem; font-size: .9rem; }
            .fin-acoes > .btn-group { display: block; margin: 0 !important; }
            .fin-acoes > .btn-group .dropdown-menu { width: 100%; }

            /* cartões do resumo: uma lista compacta (nome à esquerda, valor à direita) */
            .row.g-3.mb-4 > [class*="col"] { flex: 0 0 100%; max-width: 100%; }
            .row.g-3.mb-4 .card-body { display: grid; grid-template-columns: 1fr auto; grid-template-areas: "t n" "s n"; align-items: center; text-align: left !important; column-gap: .8rem; padding: .75rem 1rem; }
            .row.g-3.mb-4 .card-body > i { display: none; }
            .row.g-3.mb-4 .card-body > .card-title { grid-area: t; margin: 0; font-size: .85rem; }
            .row.g-3.mb-4 .card-body > small { grid-area: s; font-size: .72rem; line-height: 1.25; }
            .row.g-3.mb-4 .card-body > h3 { grid-area: n; font-size: 1.25rem; white-space: nowrap; margin: 0; }

            /* filtros e pesquisa: campos curtos lado a lado, em vez de uma coluna enorme */
            .filter-section { padding: .9rem; }
            .filter-section .row > [class*="col-md-"], .card.mb-4 .row.g-3 > .col-md-3 { flex: 0 0 50%; max-width: 50%; }
            .filter-section .row > .col-md-12, .filter-section .row > .col-12 { flex: 0 0 100%; max-width: 100%; }
            .filter-section .form-control, .filter-section .form-select { padding: .45rem .5rem; font-size: .9rem; }
            .card.mb-4 > .card-header h5 { font-size: 1rem; }

            /* abas: uma linha que rola de lado */
            #financeiroTabs { flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; -webkit-overflow-scrolling: touch; scrollbar-width: none; }
            #financeiroTabs::-webkit-scrollbar { display: none; }
            #financeiroTabs .nav-link { white-space: nowrap; padding: .6rem .8rem; font-size: .9rem; }

            /* cabeçalhos dos cartões das abas */
            .tab-pane > .card > .card-header { flex-wrap: wrap; gap: .6rem; align-items: flex-start !important; }
            .tab-pane > .card > .card-header > div:first-child { flex: 1 1 100%; }
            .tab-pane > .card > .card-header form { width: 100%; margin: 0 !important; }
            .tab-pane > .card > .card-header form .form-control { flex: 1 1 auto; width: auto !important; }
            .tab-pane > .card > .card-header .input-group { width: 100% !important; }
            .tab-pane > .card > .card-header h5 { font-size: 1.05rem; }
            .tab-pane > .card > .card-header small { display: block; }
            .tab-pane > .card > .card-body { padding: .75rem !important; }

            /* tabelas viram cartões (lançamentos e pedidos fiado) */
            .financial-table thead, #tabelaPedidosFiado thead { display: none; }
            .financial-table, .financial-table tbody, .financial-table tr, .financial-table td,
            #tabelaPedidosFiado, #tabelaPedidosFiado tbody, #tabelaPedidosFiado tr, #tabelaPedidosFiado td { display: block; width: 100%; }
            .financial-table tr, #tabelaPedidosFiado tr { border: 1px solid var(--ds-line, #ece5dc); border-radius: 12px; margin: 0 0 .7rem; padding: .35rem 0; background: var(--ds-surface, #fff); }
            .financial-table td, #tabelaPedidosFiado td { border: 0 !important; display: flex; justify-content: space-between; align-items: center; gap: .6rem; text-align: right; padding: .14rem .85rem; font-size: .9rem; }
            .financial-table td:nth-child(8) .btn, #tabelaPedidosFiado td:nth-child(8) .btn { padding: .25rem .55rem; }
            #tabelaPedidosFiado td:nth-child(8) { gap: .4rem; }
            .financial-table td::before, #tabelaPedidosFiado td::before { color: var(--ds-muted, #7a6f66); font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; flex: 0 0 auto; text-align: left; }
            .financial-table td:nth-child(1)::before { content: 'Data'; }
            .financial-table td:nth-child(2)::before { content: 'Tipo'; }
            .financial-table td:nth-child(3)::before { content: none; }
            .financial-table td:nth-child(3) { text-align: left; justify-content: flex-start; }
            .financial-table td:nth-child(4)::before { content: 'Categoria'; }
            .financial-table td:nth-child(5)::before { content: 'Conta'; }
            .financial-table td:nth-child(6)::before { content: 'Valor'; }
            .financial-table td:nth-child(7)::before { content: 'Status'; }
            .financial-table td:nth-child(8) { justify-content: flex-end; padding-top: .5rem; }
            .financial-table td:nth-child(8)::before { content: none; }
            #tabelaPedidosFiado td:nth-child(1)::before { content: 'Pedido'; }
            #tabelaPedidosFiado td:nth-child(2)::before { content: 'Data/Hora'; }
            #tabelaPedidosFiado td:nth-child(3)::before { content: 'Cliente'; }
            #tabelaPedidosFiado td:nth-child(4)::before { content: 'Telefone'; }
            #tabelaPedidosFiado td:nth-child(5)::before { content: 'Origem'; }
            #tabelaPedidosFiado td:nth-child(6)::before { content: 'Valor'; }
            #tabelaPedidosFiado td:nth-child(7)::before { content: 'Situação'; }
            #tabelaPedidosFiado td:nth-child(8) { justify-content: flex-end; padding-top: .5rem; flex-wrap: wrap; }
            #tabelaPedidosFiado td:nth-child(8)::before { content: none; }
            #tabelaPedidosFiado td[colspan] { display: block; text-align: center; }
            #tabelaPedidosFiado td[colspan]::before { content: none; }

            /* fiado: a célula do valor tem 3 linhas, empilha à direita */
            #tabelaPedidosFiado td:nth-child(6) { display: block; text-align: right; }
            #tabelaPedidosFiado td:nth-child(6)::before { display: block; text-align: left; margin-bottom: .15rem; }
            #tabelaPedidosFiado td:nth-child(6) > * { display: block; margin-left: 0 !important; }

            /* pedidos quitados (acordeão) */
            #pedidosAccordion .accordion-body .row { margin: 0; }
            #pedidosAccordion .accordion-body [class*="col-"] { padding: 0; }
            #pedidosAccordion .table td, #pedidosAccordion .table th { word-break: break-word; padding: .4rem .3rem; }
            #nfce-financeiro .row > [class*="col"] { margin-bottom: .5rem; }
            #nfce-financeiro .row .card { margin-bottom: 0; }
            #pedidosAccordion .accordion-button { padding: .75rem .8rem; }
            #pedidosAccordion .accordion-button > div { margin-right: .4rem !important; flex-wrap: wrap; gap: .3rem; }
            #pedidosAccordion .accordion-body { padding: .8rem; }
            #pedidosAccordion .accordion-body .col-md-6 { margin-bottom: .6rem; }
            #pedidosAccordion table { font-size: .85rem; }
            #pedidos nav .pagination { flex-wrap: wrap; justify-content: center; }
            #pedidos nav { justify-content: center !important; text-align: center; }

            /* NFC-e: os cartões de resumo mantinham o fundo roxo cheio e o texto sumia */
            #nfce-financeiro .card.bg-opacity-10.bg-primary { background: rgba(var(--ds-brand-rgb, 111, 66, 193), .08) !important; }
            #nfce-financeiro .card.bg-opacity-10.bg-success { background: rgba(25, 135, 84, .10) !important; }
            #nfce-financeiro .card.bg-opacity-10.bg-danger { background: rgba(220, 53, 69, .10) !important; }
            #nfce-financeiro .table-responsive { font-size: .8rem; }
        }
        /* o cartão "Total notas" também ficava ilegível no computador */
        #nfce-financeiro .card.bg-opacity-10.bg-primary { background: rgba(var(--ds-brand-rgb, 111, 66, 193), .08) !important; }

        @media (max-width: 576px) {
            .p-4 {
                padding: 1rem !important;
            }
            
            .btn-group-vertical .btn {
                font-size: 0.8rem;
                padding: 0.375rem 0.75rem;
            }
        }
    </style>
</head>
<body class="bg-light">
    <div class="container-fluid">
        <div class="row">
            <?php include __DIR__ . '/components/sidebar.php'; ?>
            
            <!-- Main Content -->
            <div class="main-content" id="mainContent">
                <div class="p-4">
                <!-- Header -->
            <div class="d-flex justify-content-between align-items-center mb-4 fin-head">
                <div>
                    <h2 class="mb-1">
                        <i class="fas fa-chart-line text-primary me-2"></i>
                        Sistema Financeiro
                            </h2>
                    <p class="text-muted mb-0">Gestão completa de receitas, despesas e relatórios</p>
                        </div>
                <div class="fin-acoes">
                    <a href="<?php echo $router->url('novo_lancamento'); ?>" class="btn btn-primary me-2">
                        <i class="fas fa-plus me-1"></i>
                        Novo Lançamento
                    </a>
                    <button class="btn btn-success me-2" onclick="abrirModalPagamentoFuncionario()">
                        <i class="fas fa-money-bill-wave me-1"></i>
                        Pagar Funcionário
                    </button>
                    <a href="<?php echo $router->url('relatorios'); ?>" class="btn btn-outline-primary me-2">
                        <i class="fas fa-chart-bar me-1"></i>
                        Relatórios
                    </a>
                    <div class="btn-group" role="group">
                        <button class="btn btn-outline-info dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="fas fa-download me-1"></i>
                            Exportar
                        </button>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="#" onclick="exportarDados('financial')">
                                <i class="fas fa-list me-2"></i>Lançamentos (período filtrado)
                            </a></li>
                            <li><a class="dropdown-item" href="#" onclick="exportarDados('orders')">
                                <i class="fas fa-shopping-cart me-2"></i>Todos os Pedidos (período)
                            </a></li>
                            <li><a class="dropdown-item" href="#" onclick="exportarDados('paid_orders')">
                                <i class="fas fa-check-circle me-2"></i>Pedidos Quitados (período)
                            </a></li>
                            <li><a class="dropdown-item" href="#" onclick="exportarDados('credit_orders')">
                                <i class="fas fa-credit-card me-2"></i>Fiado em aberto (hoje)
                            </a></li>
                        </ul>
                    </div>
                    <button class="btn btn-outline-warning ms-2" onclick="abrirModalImportacao()">
                        <i class="fas fa-upload me-1"></i>
                        Importar
                    </button>
                    </div>
                </div>

            <!-- Pesquisa de Produtos Vendidos -->
            <div class="card mb-4">
                <div class="card-header bg-primary text-white">
                    <h5 class="mb-0"><i class="fas fa-search me-2"></i>Pesquisa de Produtos Vendidos</h5>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Nome do Produto</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="pesquisaProduto" placeholder="Digite o nome do produto...">
                                <button class="btn btn-primary" type="button" onclick="pesquisarProduto()">
                                    <i class="fas fa-search me-1"></i>Pesquisar
                                </button>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Data Início</label>
                            <input type="date" class="form-control" id="dataInicioProduto" value="<?= date('Y-m-01') ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Data Fim</label>
                            <input type="date" class="form-control" id="dataFimProduto" value="<?= date('Y-m-t') ?>">
                        </div>
                    </div>
                    <div id="resultadoProduto" class="mt-3" style="display: none;">
                        <div class="alert alert-info">
                            <h6><i class="fas fa-info-circle me-2"></i>Resultado da Pesquisa</h6>
                            <div id="detalhesProduto"></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Filtros -->
            <div class="filter-section">
                <form method="GET" id="filtroForm">
                    <input type="hidden" name="view" value="financeiro">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label">Data Início</label>
                            <input type="date" class="form-control" name="data_inicio" value="<?= $dataInicio ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Data Fim</label>
                            <input type="date" class="form-control" name="data_fim" value="<?= $dataFim ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Tipo</label>
                            <select class="form-select" name="tipo">
                                <option value="todos" <?= $tipoFiltro === 'todos' ? 'selected' : '' ?>>Todos</option>
                                <option value="receita" <?= $tipoFiltro === 'receita' ? 'selected' : '' ?>>Receitas</option>
                                <option value="despesa" <?= $tipoFiltro === 'despesa' ? 'selected' : '' ?>>Despesas</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Categoria</label>
                            <select class="form-select" name="categoria_id">
                                <option value="">Todas</option>
                                <?php foreach ($categorias as $categoria): ?>
                                    <option value="<?= $categoria['id'] ?>" <?= $categoriaId == $categoria['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($categoria['nome']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Conta</label>
                            <select class="form-select" name="conta_id">
                                <option value="">Todas</option>
                                <?php foreach ($contas as $conta): ?>
                                    <option value="<?= $conta['id'] ?>" <?= $contaId == $conta['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($conta['nome']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row mt-3">
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-filter me-1"></i>
                                Aplicar Filtros
                            </button>
                            <a href="index.php?view=financeiro" class="btn btn-outline-secondary ms-2">
                                <i class="fas fa-times me-1"></i>
                                Limpar
                            </a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Resumo Financeiro: cada número tem uma definição só (as mesmas da tela Relatórios) -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg">
                    <div class="card h-100"><div class="card-body text-center">
                        <i class="fas fa-receipt fa-2x mb-2 text-primary"></i>
                        <h5 class="card-title">Faturado no período</h5>
                        <h3 class="mb-0">R$ <?= number_format($resumoTopo['faturado'], 2, ',', '.') ?></h3>
                        <small class="text-muted">Vendas quitadas, com descontos abatidos</small>
                    </div></div>
                </div>
                <div class="col-6 col-lg">
                    <div class="card h-100"><div class="card-body text-center">
                        <i class="fas fa-hand-holding-dollar fa-2x mb-2 text-success"></i>
                        <h5 class="card-title">Entrou no caixa</h5>
                        <h3 class="mb-0 valor-positivo">R$ <?= number_format($resumoTopo['entrou'], 2, ',', '.') ?></h3>
                        <small class="text-muted">Dinheiro, cartão, PIX e fiado recebido</small>
                    </div></div>
                </div>
                <div class="col-6 col-lg">
                    <div class="card h-100"><div class="card-body text-center">
                        <i class="fas fa-arrow-trend-down fa-2x mb-2 text-danger"></i>
                        <h5 class="card-title">Despesas</h5>
                        <h3 class="mb-0 valor-negativo">R$ <?= number_format($resumoTopo['despesas'], 2, ',', '.') ?></h3>
                        <small class="text-muted"><?= (int)($resumoFinanceiro['total_lancamentos'] ?? 0) > 0 ? 'Lançamentos do período' : 'Sem lançamentos' ?></small>
                    </div></div>
                </div>
                <div class="col-6 col-lg">
                    <div class="card h-100"><div class="card-body text-center">
                        <i class="fas fa-scale-balanced fa-2x mb-2"></i>
                        <h5 class="card-title">Resultado do caixa</h5>
                        <h3 class="mb-0 <?= $resumoTopo['resultado'] >= 0 ? 'valor-positivo' : 'valor-negativo' ?>">R$ <?= number_format($resumoTopo['resultado'], 2, ',', '.') ?></h3>
                        <small class="text-muted">Entrou − despesas</small>
                    </div></div>
                </div>
                <div class="col-12 col-lg">
                    <div class="card h-100"><div class="card-body text-center">
                        <i class="fas fa-credit-card fa-2x mb-2 text-warning"></i>
                        <h5 class="card-title">Fiado a receber</h5>
                        <h3 class="mb-0" id="totalFiadoResumo">R$ <?= number_format($resumoTopo['fiado'], 2, ',', '.') ?></h3>
                        <small class="text-muted"><?= (int)$resumoTopo['fiado_clientes'] ?> clientes · total geral, não só o período</small>
                        <span id="totalFiado" class="d-none"></span>
                    </div></div>
                </div>
            </div>
            <div class="text-end mb-3" style="margin-top:-.5rem">
                <a class="small" href="index.php?view=relatorios&aba=caixa&data_inicio=<?= htmlspecialchars($dataInicio) ?>&data_fim=<?= htmlspecialchars($dataFim) ?>"><i class="fas fa-chart-line me-1"></i>Ver análise completa do período em Relatórios</a>
            </div>

            <!-- Tabs -->
            <ul class="nav nav-tabs" id="financeiroTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="lancamentos-tab" data-bs-toggle="tab" data-bs-target="#lancamentos" type="button" role="tab">
                        <i class="fas fa-list me-1"></i>
                        Lançamentos
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="pedidos-tab" data-bs-toggle="tab" data-bs-target="#pedidos" type="button" role="tab">
                        <i class="fas fa-shopping-cart me-1"></i>
                        Pedidos Quitados
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="pedidos-fiado-tab" data-bs-toggle="tab" data-bs-target="#pedidos-fiado" type="button" role="tab">
                        <i class="fas fa-credit-card me-1"></i>
                        Pedidos Fiado
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="nfce-tab" data-bs-toggle="tab" data-bs-target="#nfce-financeiro" type="button" role="tab" onclick="carregarNotasFiscaisFinanceiro()">
                        <i class="fas fa-receipt me-1"></i>
                        NFC-e
                    </button>
                </li>
            </ul>

            <div class="tab-content" id="financeiroTabsContent">
                <!-- Tab Lançamentos -->
                <div class="tab-pane fade show active" id="lancamentos" role="tabpanel">
                    <div class="card mt-3">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h5 class="mb-0">
                                <i class="fas fa-list me-2"></i>
                                Lançamentos Financeiros
                        </h5>
                            <span class="badge bg-primary"><?= count($lancamentos) ?> registros</span>
                        </div>
                        <div class="card-body p-0">
                            <?php if (empty($lancamentos)): ?>
                                <div class="text-center py-5">
                                    <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                                    <h5 class="text-muted">Nenhum lançamento encontrado</h5>
                                    <p class="text-muted">Use os filtros acima ou crie um novo lançamento.</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover financial-table mb-0">
                                        <thead>
                                            <tr>
                                                <th>Data</th>
                                                <th>Tipo</th>
                                                <th>Descrição</th>
                                                <th>Categoria</th>
                                                <th>Conta</th>
                                                <th>Valor</th>
                                                <th>Status</th>
                                                <th>Ações</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($lancamentos as $lancamento): ?>
                                                <tr>
                                                    <td>
                                                        <small class="text-muted">
                                                            <?= date('d/m/Y', strtotime($lancamento['data_lancamento'] ?: $lancamento['created_at'])) ?>
                                                        </small>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-<?= $lancamento['tipo'] === 'receita' ? 'success' : 'danger' ?>">
                                                            <?= ucfirst($lancamento['tipo']) ?>
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <div>
                                                            <strong><?= htmlspecialchars($lancamento['descricao']) ?></strong>
                                                            <?php if (!empty($lancamento['pedido_id'])): ?>
                                                                <br><small class="text-muted">Pedido: #<?= (int)$lancamento['pedido_id'] ?></small>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <?php if ($lancamento['categoria_nome']): ?>
                                                            <span class="badge" style="background-color: <?= $lancamento['categoria_cor'] ?>">
                                                                <i class="<?= $lancamento['categoria_icone'] ?> me-1"></i>
                                                                <?= htmlspecialchars($lancamento['categoria_nome']) ?>
                                                            </span>
                                                        <?php else: ?>
                                                            <span class="text-muted">-</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <?php if ($lancamento['conta_nome']): ?>
                                                            <span class="badge" style="background-color: <?= $lancamento['conta_cor'] ?>">
                                                                <?= htmlspecialchars($lancamento['conta_nome']) ?>
                                                            </span>
                                                        <?php else: ?>
                                                            <span class="text-muted">-</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="<?= $lancamento['tipo'] === 'receita' ? 'valor-positivo' : 'valor-negativo' ?>">
                                                            <?= $lancamento['tipo'] === 'receita' ? '+' : '-' ?>R$ <?= number_format($lancamento['valor'], 2, ',', '.') ?>
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-<?= $lancamento['status'] === 'confirmado' ? 'success' : ($lancamento['status'] === 'pendente' ? 'warning' : 'secondary') ?>">
                                                            <?= ucfirst($lancamento['status']) ?>
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <div class="btn-group" role="group">
                                                            <button class="btn btn-sm btn-outline-primary" onclick="editarLancamento(<?= $lancamento['id'] ?>)" title="Editar">
                                                                <i class="fas fa-edit"></i>
                                                            </button>
                                                            <button class="btn btn-sm btn-outline-danger" onclick="excluirLancamento(<?= $lancamento['id'] ?>)" title="Excluir">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                                    </div>
                                </div>
                </div>

                <!-- Tab Pedidos -->
                <div class="tab-pane fade" id="pedidos" role="tabpanel">
                    <div class="card mt-3">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <div>
                                <h5 class="mb-0">
                                    <i class="fas fa-shopping-cart me-2"></i>
                                    Pedidos Quitados
                                </h5>
                                <small class="text-muted">Mostra apenas pedidos quitados com pagamentos reais (sem fiado)</small>
                                <?php if ($buscaPedido !== ''): ?><br><small class="text-primary"><i class="fas fa-search"></i> Buscando o pedido #<?= htmlspecialchars($buscaPedido) ?> (em qualquer data; os totais acima continuam do período filtrado)</small><?php endif; ?>
                            </div>
                            <form method="get" class="d-flex gap-2 align-items-center ms-auto me-3">
                                <?php foreach ($_GET as $chave => $valor): if (in_array($chave, ['busca_pedido', 'pag_pedidos'], true) || is_array($valor)) continue; ?>
                                    <input type="hidden" name="<?= htmlspecialchars($chave) ?>" value="<?= htmlspecialchars($valor) ?>">
                                <?php endforeach; ?>
                                <?php if (empty($_GET['view'])): ?><input type="hidden" name="view" value="financeiro"><?php endif; ?>
                                <input type="hidden" name="pag_pedidos" value="1">
                                <input type="text" inputmode="numeric" name="busca_pedido" value="<?= htmlspecialchars($buscaPedido) ?>" class="form-control form-control-sm" placeholder="Nº do pedido" style="width:140px">
                                <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-search"></i></button>
                                <?php if ($buscaPedido !== ''): ?>
                                    <?php $qsLimpa = $_GET; unset($qsLimpa['busca_pedido'], $qsLimpa['pag_pedidos']); ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="?<?= htmlspecialchars(http_build_query($qsLimpa)) ?>#pedidos" title="Limpar busca"><i class="fas fa-times"></i></a>
                                <?php endif; ?>
                            </form>
                            <span class="badge bg-success"><?= number_format($totalPedidosPeriodo ?? count($pedidosFinanceiros), 0, ',', '.') ?> pedidos<?= (($totalPaginasPedidos ?? 1) > 1) ? ' · página ' . $paginaPedidos . ' de ' . $totalPaginasPedidos : '' ?></span>
                        </div>
                        <div class="card-body p-0">
                            <?php if (empty($pedidosFinanceiros)): ?>
                                <div class="text-center py-5">
                                    <i class="fas fa-shopping-cart fa-3x text-muted mb-3"></i>
                                    <h5 class="text-muted">Nenhum pedido quitado encontrado</h5>
                                    <p class="text-muted"><?= $buscaPedido !== '' ? 'O pedido #' . htmlspecialchars($buscaPedido) . ' não existe ou não está quitado.' : 'Os pedidos quitados aparecerão aqui automaticamente.' ?></p>
                                </div>
                            <?php else: ?>
                                <div class="accordion" id="pedidosAccordion">
                                    <?php foreach ($pedidosFinanceiros as $index => $pedido): ?>
                                        <div class="accordion-item">
                                            <h2 class="accordion-header" id="heading<?= $index ?>">
                                                <button class="accordion-button <?= $index > 0 ? 'collapsed' : '' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#collapse<?= $index ?>">
                                                    <div class="d-flex justify-content-between align-items-center w-100 me-3">
                                                        <div>
                                                            <strong>Pedido #<?= $pedido['idpedido'] ?></strong>
                                                            <span class="badge bg-success ms-2">Quitado</span>
                                                            <?php if ($pedido['mesa_nome']): ?>
                                                                <span class="badge bg-info ms-1"><?= htmlspecialchars($pedido['mesa_nome']) ?></span>
                                                            <?php else: ?>
                                                                <span class="badge bg-warning ms-1">Delivery</span>
                                                            <?php endif; ?>
                                                            <?php if (!empty($pedido['tenant_nome'])): ?>
                                                                <span class="badge bg-secondary ms-1" title="Estabelecimento">
                                                                    <i class="fas fa-building me-1"></i>
                                                                    <?= htmlspecialchars($pedido['tenant_nome']) ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="text-end">
                                                            <?php 
                                                            $valorLiquido = $pedido['valor_total'] - ($pedido['total_descontos'] ?? 0);
                                                            ?>
                                                            <div class="h5 mb-0">R$ <?= number_format($valorLiquido, 2, ',', '.') ?></div>
                                                            <?php if (($pedido['total_descontos'] ?? 0) > 0): ?>
                                                                <small class="text-muted text-decoration-line-through">R$ <?= number_format($pedido['valor_total'], 2, ',', '.') ?></small>
                                                                <small class="text-warning ms-1">(-R$ <?= number_format($pedido['total_descontos'], 2, ',', '.') ?>)</small>
                                                            <?php endif; ?>
                                                            <br><small class="text-muted"><?= date('d/m/Y H:i', strtotime($pedido['data'] . ' ' . $pedido['hora_pedido'])) ?></small>
                                                        </div>
                                                    </div>
                                                </button>
                                            </h2>
                                            <div id="collapse<?= $index ?>" class="accordion-collapse collapse <?= $index === 0 ? 'show' : '' ?>" data-bs-parent="#pedidosAccordion">
                                                <div class="accordion-body">
                                                    <div class="row">
                                                        <div class="col-md-6">
                                                            <h6>Informações do Pedido</h6>
                                                            <table class="table table-sm">
                                                                <tr>
                                                                    <td><strong>Cliente:</strong></td>
                                                                    <td><?= htmlspecialchars($pedido['cliente']) ?></td>
                                                                </tr>
                                                                <tr>
                                                                    <td><strong>Data/Hora:</strong></td>
                                                                    <td><?= date('d/m/Y H:i', strtotime($pedido['data'] . ' ' . $pedido['hora_pedido'])) ?></td>
                                                                </tr>
                                                                <tr>
                                                                    <td><strong>Valor Total:</strong></td>
                                                                    <td class="valor-positivo">
                                                                        <?php 
                                                                        $valorLiquido = $pedido['valor_total'] - ($pedido['total_descontos'] ?? 0);
                                                                        ?>
                                                                        R$ <?= number_format($valorLiquido, 2, ',', '.') ?>
                                                                        <?php if (($pedido['total_descontos'] ?? 0) > 0): ?>
                                                                            <br><small class="text-muted text-decoration-line-through">R$ <?= number_format($pedido['valor_total'], 2, ',', '.') ?></small>
                                                                            <small class="text-warning">(-R$ <?= number_format($pedido['total_descontos'], 2, ',', '.') ?> desconto)</small>
                                                                        <?php endif; ?>
                                                                    </td>
                                                                </tr>
                                                                <tr>
                                                                    <td><strong>Total Pago:</strong></td>
                                                                    <td class="valor-positivo">R$ <?= number_format($pedido['total_pago'], 2, ',', '.') ?></td>
                                                                </tr>
                                                                <?php if (($pedido['total_descontos'] ?? 0) > 0): ?>
                                                                <tr>
                                                                    <td><strong>Descontos Aplicados:</strong></td>
                                                                    <td class="text-warning">-R$ <?= number_format($pedido['total_descontos'], 2, ',', '.') ?></td>
                                                                </tr>
                                                                <?php endif; ?>
                                                                <tr>
                                                                    <td><strong>Qtd Pagamentos:</strong></td>
                                                                    <td><?= $pedido['qtd_pagamentos'] ?></td>
                                                                </tr>
                                                                <tr>
                                                                    <td><strong>Formas de Pagamento:</strong></td>
                                                                    <td><?= htmlspecialchars($pedido['formas_pagamento'] ?? '') ?></td>
                                                                </tr>
                                                                <?php if (!empty($pedido['usuario_nome'])): ?>
                                                                <tr>
                                                                    <td><strong>Atendente:</strong></td>
                                                                    <td>
                                                                        <i class="fas fa-user me-1"></i>
                                                                        <?= htmlspecialchars($pedido['usuario_nome']) ?>
                                                                    </td>
                                                                </tr>
                                                                <?php endif; ?>
                                                                <?php if (!empty($pedido['tenant_nome']) || !empty($pedido['filial_nome'])): ?>
                                                                <tr>
                                                                    <td><strong>Estabelecimento:</strong></td>
                                                                    <td>
                                                                        <i class="fas fa-building me-1"></i>
                                                                        <?= htmlspecialchars($pedido['tenant_nome'] ?? 'N/A') ?>
                                                                        <?php if (!empty($pedido['filial_nome'])): ?>
                                                                            <br><small class="text-muted">
                                                                                <i class="fas fa-map-marker-alt me-1"></i>
                                                                                Filial: <?= htmlspecialchars($pedido['filial_nome']) ?>
                                                                            </small>
                                                                        <?php endif; ?>
                                                                    </td>
                                                                </tr>
                                                                <?php endif; ?>
                                                            </table>
                            </div>
                            <div class="col-md-6">
                                                            <h6>Ações</h6>
                                                            <div class="d-grid gap-2">
                                                                <button class="btn btn-outline-primary" onclick="verDetalhesPedido(<?= $pedido['idpedido'] ?>)">
                                                                    <i class="fas fa-eye me-1"></i>
                                                                    Ver Detalhes
                                                                </button>
                                                                <button class="btn btn-outline-success" onclick="imprimirPedido(<?= $pedido['idpedido'] ?>)">
                                                                    <i class="fas fa-print me-1"></i>
                                                                    Imprimir
                                                                </button>
                                                                <button class="btn btn-outline-info" onclick="exportarPedido(<?= $pedido['idpedido'] ?>)">
                                                                    <i class="fas fa-download me-1"></i>
                                                                    Exportar
                                                                </button>
                                                                <button class="btn btn-outline-warning" onclick="editarPedido(<?= $pedido['idpedido'] ?>)">
                                                                    <i class="fas fa-edit me-1"></i>
                                                                    Editar Pedido
                                                                </button>
                                                                <button class="btn btn-outline-danger" onclick="excluirPedido(<?= $pedido['idpedido'] ?>)">
                                                                    <i class="fas fa-trash me-1"></i>
                                                                    Excluir Pedido
                                                                </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div>
                                    <?php endforeach; ?>
                    </div>
                    <?php if (($totalPaginasPedidos ?? 1) > 1):
                        $qsBase = $_GET; unset($qsBase['pag_pedidos']);
                        $linkPag = function ($n) use ($qsBase) { return '?' . htmlspecialchars(http_build_query($qsBase + ['pag_pedidos' => $n])) . '#pedidos'; };
                        $de = $inicioPedidos + 1; $ate = min($totalPedidosPeriodo, $inicioPedidos + $pedidosPorPagina);
                        $janelaIni = max(1, $paginaPedidos - 2); $janelaFim = min($totalPaginasPedidos, $paginaPedidos + 2);
                    ?>
                        <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3 border-top" aria-label="Paginação dos pedidos quitados">
                            <small class="text-muted">Pedidos <?= number_format($de, 0, ',', '.') ?> a <?= number_format($ate, 0, ',', '.') ?> de <?= number_format($totalPedidosPeriodo, 0, ',', '.') ?></small>
                            <ul class="pagination pagination-sm mb-0">
                                <li class="page-item <?= $paginaPedidos <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= $linkPag(1) ?>">«</a></li>
                                <li class="page-item <?= $paginaPedidos <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= $linkPag(max(1, $paginaPedidos - 1)) ?>">‹</a></li>
                                <?php for ($n = $janelaIni; $n <= $janelaFim; $n++): ?>
                                    <li class="page-item <?= $n === $paginaPedidos ? 'active' : '' ?>"><a class="page-link" href="<?= $linkPag($n) ?>"><?= $n ?></a></li>
                                <?php endfor; ?>
                                <li class="page-item <?= $paginaPedidos >= $totalPaginasPedidos ? 'disabled' : '' ?>"><a class="page-link" href="<?= $linkPag(min($totalPaginasPedidos, $paginaPedidos + 1)) ?>">›</a></li>
                                <li class="page-item <?= $paginaPedidos >= $totalPaginasPedidos ? 'disabled' : '' ?>"><a class="page-link" href="<?= $linkPag($totalPaginasPedidos) ?>">»</a></li>
                            </ul>
                        </nav>
                    <?php endif; ?>
                    <?php if (isset($_GET['pag_pedidos']) || $buscaPedido !== ''): ?>
                        <script>
                            // voltou de uma página da lista: abre direto a aba "Pedidos Quitados"
                            window.addEventListener('load', function () {
                                var aba = document.getElementById('pedidos-tab');
                                if (aba && window.bootstrap) { bootstrap.Tab.getOrCreateInstance(aba).show(); document.getElementById('pedidos').scrollIntoView(); }
                            });
                        </script>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
                </div>

                <!-- Tab Pedidos Fiado -->
                <div class="tab-pane fade" id="pedidos-fiado" role="tabpanel">
                    <div class="card mt-3">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <div>
                                <h5 class="mb-0">
                                    <i class="fas fa-credit-card me-2"></i>
                                    Pedidos Fiado
                                </h5>
                                <small class="text-muted">Mostra todos os pedidos com pagamentos fiado (quitados e pendentes)</small>
                            </div>
                            <div class="d-flex flex-wrap gap-2 align-items-center justify-content-end">
                                <div class="input-group input-group-sm" style="width:190px">
                                    <input type="text" inputmode="numeric" id="buscaPedidoFiado" class="form-control" placeholder="Nº do pedido"
                                           onkeydown="if (event.key === 'Enter') { event.preventDefault(); atualizarPedidosFiado(); }">
                                    <button class="btn btn-primary" type="button" onclick="atualizarPedidosFiado()" title="Buscar pelo número do pedido"><i class="fas fa-search"></i></button>
                                    <button class="btn btn-outline-secondary" type="button" onclick="limparBuscaPedidoFiado()" title="Limpar busca"><i class="fas fa-times"></i></button>
                                </div>
                                <button class="btn btn-primary btn-sm" onclick="atualizarPedidosFiado()">
                                    <i class="fas fa-sync-alt me-1"></i>
                                    Atualizar
                                </button>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table table-hover" id="tabelaPedidosFiado">
                                    <thead>
                                        <tr>
                                            <th>ID</th>
                                            <th>Data/Hora</th>
                                            <th>Cliente</th>
                                            <th>Telefone</th>
                                            <th>Mesa</th>
                                            <th>Valor</th>
                                            <th>Status</th>
                                            <th>Ações</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <!-- Conteúdo será carregado via AJAX -->
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                </div>

                <!-- Tab NFC-e -->
                <div class="tab-pane fade" id="nfce-financeiro" role="tabpanel">
                    <div class="card mt-3">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h5 class="mb-0"><i class="fas fa-receipt me-2 text-success"></i> Notas Fiscais Eletrônicas (NFC-e)</h5>
                            <div class="d-flex gap-2 flex-wrap">
                                <button class="btn btn-sm btn-outline-primary" onclick="abrirModalExportarNfce()" title="Exportar CSV/ZIP ou enviar por e-mail para o contador, por período">
                                    <i class="fas fa-file-export me-1"></i> Exportar / Enviar
                                </button>
                                <a href="index.php?view=notas_fiscais" class="btn btn-sm btn-outline-success">
                                    <i class="fas fa-external-link-alt me-1"></i> Ver todas
                                </a>
                            </div>
                        </div>
                        <div class="card-body">
                            <!-- Resumo cards -->
                            <div class="row g-3 mb-3" id="nfce-resumo-cards">
                                <div class="col-4 text-center"><div class="spinner-border spinner-border-sm text-success"></div></div>
                            </div>
                            <!-- Tabela -->
                            <div id="nfce-financeiro-tabela">
                                <div class="text-center py-3"><div class="spinner-border text-success"></div></div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery@3.6.0/dist/jquery.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="assets/js/sidebar.js"></script>
    
    <!-- Mobile Menu Component -->
    <?php include __DIR__ . '/components/mobile_menu.php'; ?>
    <script src="assets/js/financeiro.js"></script>
    <script>
        // Inicializar Select2
        $(document).ready(function() {
            // (os filtros continuam como seletores nativos: o Select2 sem o tema do Bootstrap 5 deixava as caixas sem borda)
            
            // Carregar pedidos fiado quando a aba for ativada
            $('#pedidos-fiado-tab').on('shown.bs.tab', function () {
                console.log('🔍 Aba Pedidos Fiado ativada!');
                atualizarPedidosFiado();
            });
            
            // Também carregar quando clicar diretamente na aba
            $('#pedidos-fiado-tab').on('click', function () {
                console.log('🖱️ Clique na aba Pedidos Fiado!');
                setTimeout(() => {
                    atualizarPedidosFiado();
                }, 100);
            });
        });

        // Funções para lançamentos
        function abrirModalLancamento() {
            window.location.href = 'index.php?view=novo_lancamento';
        }

        function editarLancamento(id) {
            // Mostrar loading
            Swal.fire({
                title: 'Carregando...',
                text: 'Buscando dados do lançamento...',
                icon: 'info',
                allowOutsideClick: false,
                showConfirmButton: false
            });
            
            // Buscar dados do lançamento
            fetch(`mvc/ajax/lancamentos.php?action=buscar_lancamento&id=${id}`)
            .then(async response => {
                // Verificar se a resposta está ok
                if (!response.ok) {
                    const text = await response.text();
                    throw new Error(`HTTP ${response.status}: ${text.substring(0, 100)}`);
                }
                
                // Verificar se há conteúdo
                const text = await response.text();
                if (!text || text.trim() === '') {
                    throw new Error('Resposta vazia do servidor');
                }
                
                // Tentar fazer parse do JSON
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Erro ao fazer parse do JSON:', e);
                    console.error('Resposta recebida:', text.substring(0, 500));
                    throw new Error('Resposta inválida do servidor: ' + text.substring(0, 100));
                }
            })
            .then(data => {
                if (data.success) {
                    const lancamento = data.lancamento;
                    
                    // Format date for datetime-local input (YYYY-MM-DDTHH:mm)
                    const dataLancamento = lancamento.data_lancamento ? 
                        new Date(lancamento.data_lancamento + 'T00:00:00').toISOString().slice(0, 16) : 
                        new Date().toISOString().slice(0, 16);
                    
                    Swal.fire({
                        title: 'Editar Lançamento',
                        html: `
                            <div class="mb-3">
                                <label class="form-label">Tipo de Lançamento <span class="text-danger">*</span></label>
                                <select class="form-select" id="editTipoLancamento" required>
                                    <option value="">Selecione o tipo</option>
                                    <option value="receita" ${lancamento.tipo_lancamento === 'receita' ? 'selected' : ''}>Receita</option>
                                    <option value="despesa" ${lancamento.tipo_lancamento === 'despesa' ? 'selected' : ''}>Despesa</option>
                                    <option value="transferencia" ${lancamento.tipo_lancamento === 'transferencia' ? 'selected' : ''}>Transferência</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Descrição <span class="text-danger">*</span></label>
                                <textarea class="form-control" id="editDescricao" rows="3" required>${lancamento.descricao || ''}</textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Valor <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text">R$</span>
                                    <input type="number" class="form-control" id="editValor" value="${parseFloat(lancamento.valor || 0).toFixed(2)}" step="0.01" min="0" required>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Data <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="editDataLancamento" value="${lancamento.data_lancamento || ''}" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Categoria</label>
                                <select class="form-select" id="editCategoria">
                                    <option value="">Selecione uma categoria</option>
                                    <?php foreach ($categorias as $categoria): ?>
                                        <option value="<?= $categoria['id'] ?>" data-tipo="<?= $categoria['tipo'] ?>" ${lancamento.categoria_id == <?= $categoria['id'] ?> ? 'selected' : ''}>
                                            <?= htmlspecialchars($categoria['nome']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Conta <span class="text-danger">*</span></label>
                                <select class="form-select" id="editConta" required>
                                    <option value="">Selecione uma conta</option>
                                    <?php foreach ($contas as $conta): ?>
                                        <option value="<?= $conta['id'] ?>" data-tipo="<?= $conta['tipo'] ?>" ${lancamento.conta_id == <?= $conta['id'] ?> ? 'selected' : ''}>
                                            <?= htmlspecialchars($conta['nome']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3" id="editContaDestinoSection" style="display: ${lancamento.tipo_lancamento === 'transferencia' ? 'block' : 'none'};">
                                <label class="form-label">Conta Destino</label>
                                <select class="form-select" id="editContaDestino">
                                    <option value="">Selecione a conta destino</option>
                                    <?php foreach ($contas as $conta): ?>
                                        <option value="<?= $conta['id'] ?>" ${lancamento.conta_destino_id == <?= $conta['id'] ?> ? 'selected' : ''}>
                                            <?= htmlspecialchars($conta['nome']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Data de Vencimento</label>
                                <input type="date" class="form-control" id="editDataVencimento" value="${lancamento.data_vencimento || ''}">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Data de Pagamento</label>
                                <input type="date" class="form-control" id="editDataPagamento" value="${lancamento.data_pagamento || ''}">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Status</label>
                                <select class="form-select" id="editStatus">
                                    <option value="confirmado" ${(lancamento.status === 'confirmado' || lancamento.status === 'pago') ? 'selected' : ''}>Confirmado</option>
                                    <option value="pendente" ${lancamento.status === 'pendente' ? 'selected' : ''}>Pendente</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Forma de Pagamento</label>
                                <select class="form-select" id="editFormaPagamento">
                                    <option value="">Selecione a forma</option>
                                    <option value="dinheiro" ${lancamento.forma_pagamento === 'dinheiro' ? 'selected' : ''}>Dinheiro</option>
                                    <option value="cartao_debito" ${lancamento.forma_pagamento === 'cartao_debito' ? 'selected' : ''}>Cartão de Débito</option>
                                    <option value="cartao_credito" ${lancamento.forma_pagamento === 'cartao_credito' ? 'selected' : ''}>Cartão de Crédito</option>
                                    <option value="pix" ${lancamento.forma_pagamento === 'pix' ? 'selected' : ''}>PIX</option>
                                    <option value="transferencia" ${lancamento.forma_pagamento === 'transferencia' ? 'selected' : ''}>Transferência</option>
                                    <option value="cheque" ${lancamento.forma_pagamento === 'cheque' ? 'selected' : ''}>Cheque</option>
                                    <option value="outros" ${lancamento.forma_pagamento === 'outros' ? 'selected' : ''}>Outros</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Recorrência</label>
                                <select class="form-select" id="editRecorrencia">
                                    <option value="nenhuma" ${(lancamento.recorrencia === 'nenhuma' || !lancamento.recorrencia) ? 'selected' : ''}>Nenhuma</option>
                                    <option value="diaria" ${lancamento.recorrencia === 'diaria' ? 'selected' : ''}>Diária</option>
                                    <option value="semanal" ${lancamento.recorrencia === 'semanal' ? 'selected' : ''}>Semanal</option>
                                    <option value="mensal" ${lancamento.recorrencia === 'mensal' ? 'selected' : ''}>Mensal</option>
                                    <option value="anual" ${lancamento.recorrencia === 'anual' ? 'selected' : ''}>Anual</option>
                                </select>
                            </div>
                            <div class="mb-3" id="editFimRecorrenciaSection" style="display: ${(lancamento.recorrencia && lancamento.recorrencia !== 'nenhuma') ? 'block' : 'none'};">
                                <label class="form-label">Data Fim da Recorrência</label>
                                <input type="date" class="form-control" id="editDataFimRecorrencia" value="${lancamento.data_fim_recorrencia || ''}">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Observações</label>
                                <textarea class="form-control" id="editObservacoes" rows="3">${lancamento.observacoes || ''}</textarea>
                            </div>
                        `,
                        showCancelButton: true,
                        confirmButtonText: 'Salvar',
                        cancelButtonText: 'Cancelar',
                        width: '800px',
                        didOpen: () => {
                            // Show/hide conta destino based on tipo
                            const tipoSelect = document.getElementById('editTipoLancamento');
                            const contaDestinoSection = document.getElementById('editContaDestinoSection');
                            
                            tipoSelect.addEventListener('change', function() {
                                if (this.value === 'transferencia') {
                                    contaDestinoSection.style.display = 'block';
                                } else {
                                    contaDestinoSection.style.display = 'none';
                                }
                            });
                            
                            // Show/hide fim recorrência based on recorrência
                            const recorrenciaSelect = document.getElementById('editRecorrencia');
                            const fimRecorrenciaSection = document.getElementById('editFimRecorrenciaSection');
                            
                            recorrenciaSelect.addEventListener('change', function() {
                                if (this.value && this.value !== 'nenhuma') {
                                    fimRecorrenciaSection.style.display = 'block';
                                } else {
                                    fimRecorrenciaSection.style.display = 'none';
                                }
                            });
                        },
                        preConfirm: () => {
                            const tipo = document.getElementById('editTipoLancamento').value;
                            const descricao = document.getElementById('editDescricao').value;
                            const valor = document.getElementById('editValor').value;
                            const data = document.getElementById('editDataLancamento').value;
                            const categoria = document.getElementById('editCategoria').value;
                            const conta = document.getElementById('editConta').value;
                            const contaDestino = document.getElementById('editContaDestino').value;
                            const dataVencimento = document.getElementById('editDataVencimento').value;
                            const dataPagamento = document.getElementById('editDataPagamento').value;
                            const status = document.getElementById('editStatus').value;
                            const formaPagamento = document.getElementById('editFormaPagamento').value;
                            const recorrencia = document.getElementById('editRecorrencia').value;
                            const dataFimRecorrencia = document.getElementById('editDataFimRecorrencia').value;
                            const observacoes = document.getElementById('editObservacoes').value;
                            
                            if (!tipo || !descricao || !valor || !data || !conta) {
                                Swal.showValidationMessage('Todos os campos obrigatórios devem ser preenchidos');
                                return false;
                            }
                            
                            if (tipo === 'transferencia' && !contaDestino) {
                                Swal.showValidationMessage('Para transferências, a conta destino é obrigatória');
                                return false;
                            }
                            
                            if (parseFloat(valor) <= 0) {
                                Swal.showValidationMessage('O valor deve ser maior que zero');
                                return false;
                            }
                            
                            return {
                                id: id,
                                tipo_lancamento: tipo,
                                descricao: descricao,
                                valor: valor,
                                data_lancamento: data,
                                categoria_id: categoria || null,
                                conta_id: conta,
                                conta_destino_id: contaDestino || null,
                                data_vencimento: dataVencimento || null,
                                data_pagamento: dataPagamento || null,
                                status: status,
                                forma_pagamento: formaPagamento || null,
                                recorrencia: recorrencia || 'nenhuma',
                                data_fim_recorrencia: dataFimRecorrencia || null,
                                observacoes: observacoes || null
                            };
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            atualizarLancamento(result.value);
                        }
                    });
                } else {
                    Swal.fire('Erro!', data.message || 'Erro ao buscar lançamento', 'error');
                }
            })
            .catch(error => {
                console.error('Erro ao buscar lançamento:', error);
                Swal.fire({
                    title: 'Erro!',
                    text: error.message || 'Erro ao processar solicitação',
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            });
        }

        // Function to update financial entry
        function atualizarLancamento(dados) {
            // Mostrar loading
            Swal.fire({
                title: 'Salvando...',
                text: 'Atualizando lançamento...',
                icon: 'info',
                allowOutsideClick: false,
                showConfirmButton: false
            });
            
            const formData = new URLSearchParams();
            formData.append('action', 'atualizar_lancamento');
            
            // Filtrar valores null/undefined e strings vazias para campos opcionais
            Object.keys(dados).forEach(key => {
                const value = dados[key];
                // Não enviar campos null, undefined, ou string "null"
                if (value !== null && value !== undefined && value !== 'null' && value !== '') {
                    formData.append(key, value);
                } else if (key === 'id' || key === 'tipo_lancamento' || key === 'descricao' || key === 'valor' || key === 'data_lancamento' || key === 'conta_id') {
                    // Campos obrigatórios sempre devem ser enviados
                    formData.append(key, value || '');
                }
                // Campos opcionais não são enviados se forem null/undefined/vazio
            });
            
            console.log('Enviando dados para atualizar:', Object.fromEntries(formData));
            
            fetch('mvc/ajax/lancamentos.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: formData
            })
            .then(async response => {
                // Verificar se a resposta está ok
                if (!response.ok) {
                    const text = await response.text();
                    throw new Error(`HTTP ${response.status}: ${text.substring(0, 100)}`);
                }
                
                // Verificar se há conteúdo
                const text = await response.text();
                if (!text || text.trim() === '') {
                    throw new Error('Resposta vazia do servidor');
                }
                
                // Tentar fazer parse do JSON
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Erro ao fazer parse do JSON:', e);
                    console.error('Resposta recebida:', text.substring(0, 500));
                    throw new Error('Resposta inválida do servidor: ' + text.substring(0, 100));
                }
            })
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso!', 'Lançamento atualizado com sucesso!', 'success')
                        .then(() => {
                            // Reload page to refresh data
                            window.location.reload();
                        });
                } else {
                    Swal.fire('Erro!', data.message || 'Erro ao atualizar lançamento', 'error');
                }
            })
            .catch(error => {
                console.error('Erro ao atualizar lançamento:', error);
                Swal.fire({
                    title: 'Erro!',
                    text: error.message || 'Erro ao processar solicitação',
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            });
        }

        function excluirLancamento(id) {
            Swal.fire({
                title: 'Excluir Lançamento',
                text: 'Tem certeza que deseja excluir este lançamento?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar'
            }).then((result) => {
                if (result.isConfirmed) {
                    // Mostrar loading
                    Swal.fire({
                        title: 'Excluindo...',
                        text: 'Excluindo lançamento...',
                        icon: 'info',
                        allowOutsideClick: false,
                        showConfirmButton: false
                    });
                    
                    // Fazer requisição para excluir
                    const formData = new URLSearchParams();
                    formData.append('action', 'excluir_lancamento');
                    formData.append('id', id);
                    
                    fetch('mvc/ajax/lancamentos.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                        },
                        body: formData
                    })
                    .then(async response => {
                        // Verificar se a resposta está ok
                        if (!response.ok) {
                            const text = await response.text();
                            throw new Error(`HTTP ${response.status}: ${text.substring(0, 100)}`);
                        }
                        
                        // Verificar se há conteúdo
                        const text = await response.text();
                        if (!text || text.trim() === '') {
                            throw new Error('Resposta vazia do servidor');
                        }
                        
                        // Tentar fazer parse do JSON
                        try {
                            return JSON.parse(text);
                        } catch (e) {
                            console.error('Erro ao fazer parse do JSON:', e);
                            console.error('Resposta recebida:', text.substring(0, 500));
                            throw new Error('Resposta inválida do servidor: ' + text.substring(0, 100));
                        }
                    })
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Sucesso!', 'Lançamento excluído com sucesso!', 'success')
                                .then(() => {
                                    // Reload page to refresh data
                                    window.location.reload();
                                });
                        } else {
                            Swal.fire('Erro!', data.message || 'Erro ao excluir lançamento', 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro ao excluir lançamento:', error);
                        Swal.fire({
                            title: 'Erro!',
                            text: error.message || 'Erro ao processar solicitação',
                            icon: 'error',
                            confirmButtonText: 'OK'
                        });
                    });
                }
            });
        }

        // Funções para pedidos
        function verDetalhesPedido(id) {
            window.location.href = `index.php?view=fechar_pedido&pedido_id=${id}`;
        }

        function imprimirPedido(id) {
            console.log('Imprimindo pedido:', id);
            
            // Create a new window for printing
            const printWindow = window.open('', '_blank', 'width=800,height=600');
            
            // Fetch pedido data
            fetch(`mvc/ajax/pedidos.php?buscar_pedido=1&pedido_id=${id}`, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const pedido = data.pedido;
                    const itens = data.itens || [];
                    
                    // Generate print HTML using the same format as gerar_pedido.php
                    let printHtml = `
                        <!DOCTYPE html>
                        <html>
                        <head>
                            <meta charset="UTF-8">
                            <title>Cupom Fiscal - Pedido #${pedido.idpedido}</title>
                            <style>
                                body { font-family: 'Courier New', monospace; font-size: 11px; margin: 0; padding: 8px; }
                                .header { text-align: center; border-bottom: 1px dashed #000; padding-bottom: 8px; margin-bottom: 8px; }
                                .empresa { font-weight: bold; font-size: 13px; }
                                .endereco { font-size: 9px; }
                                .pedido-info { margin: 8px 0; font-size: 10px; }
                                .item { margin: 3px 0; }
                                .item-nome { font-weight: bold; font-size: 11px; }
                                .item-detalhes { font-size: 10px; margin-left: 8px; }
                                .modificacoes { margin-left: 15px; font-size: 10px; }
                                .adicionado { color: green; }
                                .removido { color: red; }
                                .total { border-top: 1px dashed #000; padding-top: 8px; margin-top: 8px; font-weight: bold; font-size: 12px; }
                                .footer { text-align: center; margin-top: 15px; font-size: 9px; }
                                @media print { body { margin: 0; padding: 5px; font-size: 10px; } }
                            </style>
                        </head>
                        <body>
                            <div class="header">
                                <div class="empresa"><?php echo htmlspecialchars(mb_strtoupper($filial['nome'] ?? ($tenant['nome'] ?? ''))); ?></div>
                                <div class="endereco"><?php echo htmlspecialchars($filial['endereco'] ?? ''); ?></div>
                                <div class="endereco"><?php echo !empty($filial['telefone']) ? 'Tel: ' . htmlspecialchars($filial['telefone']) : ''; ?></div>
                            </div>
                            
                            <div class="pedido-info">
                                <strong>PEDIDO #${pedido.idpedido}</strong><br>
                                Data/Hora: ${pedido.data} ${pedido.hora_pedido}<br>
                                ${pedido.idmesa && pedido.idmesa !== '999' ? `Mesa: ${pedido.idmesa}` : 'DELIVERY'}<br>
                                ${pedido.cliente ? `Cliente: ${pedido.cliente}` : ''}
                                ${pedido.telefone_cliente ? `<br>Telefone: ${pedido.telefone_cliente}` : ''}
                                ${pedido.usuario_nome ? `<br>Atendente: ${pedido.usuario_nome}` : ''}
                            </div>
                            
                            <div class="itens">
                                <strong>ITENS DO PEDIDO:</strong><br>`;
                    
                    itens.forEach(item => {
                        printHtml += `
                            <div class="item">
                                <div class="item-nome">${item.quantidade}x ${item.nome_produto || 'Produto'}</div>
                                <div class="item-detalhes">R$ ${parseFloat(item.valor_unitario).toFixed(2).replace('.', ',')}</div>`;
                        
                        if (item.ingredientes_com && item.ingredientes_com.length > 0) {
                            printHtml += `<div class="modificacoes">`;
                            item.ingredientes_com.forEach(ing => {
                                printHtml += `<div class="adicionado">+ ${ing}</div>`;
                            });
                            printHtml += `</div>`;
                        }
                        
                        if (item.ingredientes_sem && item.ingredientes_sem.length > 0) {
                            printHtml += `<div class="modificacoes">`;
                            item.ingredientes_sem.forEach(ing => {
                                printHtml += `<div class="removido">- ${ing}</div>`;
                            });
                            printHtml += `</div>`;
                        }
                        
                        if (item.observacao) {
                            printHtml += `<div class="item-detalhes">Obs: ${item.observacao}</div>`;
                        }
                        
                        printHtml += `</div>`;
                    });
                    
                    const totalDescontos = parseFloat(pedido.total_descontos || 0) || 0;
                    const valorLiquido = parseFloat(pedido.valor_total) - totalDescontos;
                    
                    printHtml += `
                            </div>
                            
                            <div class="total">
                                <strong>TOTAL: R$ ${valorLiquido.toFixed(2).replace('.', ',')}</strong>
                                ${totalDescontos > 0 ? `<br><small style="text-decoration: line-through;">R$ ${parseFloat(pedido.valor_total).toFixed(2).replace('.', ',')}</small> <small style="color: #856404;">(-R$ ${totalDescontos.toFixed(2).replace('.', ',')} desconto)</small>` : ''}
                            </div>
                            
                            ${pedido.observacao ? `<div class="pedido-info"><strong>Observação:</strong> ${pedido.observacao}</div>` : ''}
                            
                            <div class="footer">
                                Obrigado pela preferência!<br>
                                Volte sempre!<br>
                                Impresso em: ${new Date().toLocaleString('pt-BR')}
                            </div>
                        </body>
                        </html>`;
                    
                    // Write content to print window
                    printWindow.document.write(printHtml);
                    printWindow.document.close();
                    
                    // Print after content loads
                    printWindow.onload = function() {
                        printWindow.print();
                        printWindow.close();
                    };
                    
                } else {
                    Swal.fire('Erro', 'Erro ao carregar dados do pedido para impressão', 'error');
                }
            })
            .catch(error => {
                console.error('Erro ao imprimir pedido:', error);
                Swal.fire('Erro', 'Erro ao imprimir pedido', 'error');
            });
        }

        // número digitado na busca da aba "Pedidos Fiado" (só dígitos); vazio = sem busca
        function buscaPedidoFiadoAtual() {
            const campo = document.getElementById('buscaPedidoFiado');
            return campo ? campo.value.replace(/\D/g, '') : '';
        }

        function limparBuscaPedidoFiado() {
            const campo = document.getElementById('buscaPedidoFiado');
            if (campo) campo.value = '';
            atualizarPedidosFiado();
        }

        function atualizarPedidosFiado() {
            console.log('🔄 Iniciando atualização de pedidos fiado...');
            
            // Verificar se a tabela existe antes de tentar atualizar
            const tabela = document.querySelector('#tabelaPedidosFiado');
            if (!tabela) {
                console.log('⚠️ Tabela de pedidos fiado não encontrada ainda, aguardando...');
                return;
            }
            
            console.log('📋 Iniciando atualização de pedidos fiado...');
            
            // Mostrar indicador de carregamento
            const tbody = tabela.querySelector('tbody');
            if (tbody) {
                tbody.innerHTML = '<tr><td colspan="8" class="text-center"><i class="fas fa-spinner fa-spin me-2"></i>Carregando pedidos fiado...</td></tr>';
            }
            
            // Obter filtros de data do formulário
            const dataInicio = document.querySelector('input[name="data_inicio"]')?.value || '';
            const dataFim = document.querySelector('input[name="data_fim"]')?.value || '';
            
            // Construir URL com parâmetros de data
            let url = 'mvc/ajax/financeiro.php?action=buscar_pedidos_fiado';
            if (dataInicio) url += '&data_inicio=' + encodeURIComponent(dataInicio);
            if (dataFim) url += '&data_fim=' + encodeURIComponent(dataFim);
            if (buscaPedidoFiadoAtual()) url += '&busca_pedido=' + buscaPedidoFiadoAtual();
            
            console.log('🌐 Fazendo requisição para: ' + url);
            
            fetch(url, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/json'
                }
            })
            .then(response => {
                console.log('📡 Resposta recebida:', response.status);
                return response.json();
            })
            .then(data => {
                console.log('📊 Dados recebidos:', data);
                if (data.success) {
                    console.log('✅ Sucesso! Processando', data.pedidos.length, 'pedidos');
                    const tbody = document.querySelector('#tabelaPedidosFiado tbody');
                    
                    // Verificar se há pedidos
                    if (data.pedidos.length === 0) {
                        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted"><i class="fas fa-info-circle me-2"></i>Nenhum pedido fiado encontrado</td></tr>';
                        document.getElementById('totalFiado').textContent = 'R$ 0,00';
                        return;
                    }
                    
                    tbody.innerHTML = '';
                    let totalRecebiveis = 0;
                    
                    data.pedidos.forEach(pedido => {
                        const row = document.createElement('tr');
                        const saldoFiadoPendente = parseFloat(pedido.saldo_fiado_pendente) || 0;
                        const totalPagoNaoFiado = parseFloat(pedido.total_pago_nao_fiado) || 0;
                        const totalDescontos = parseFloat(pedido.total_descontos || 0) || 0;
                        const valorLiquido = parseFloat(pedido.valor_total) - totalDescontos;
                        
                        const statusBadge = saldoFiadoPendente <= 0.01 ? 'bg-success' : 'bg-warning';
                        const statusText = saldoFiadoPendente <= 0.01 ? 'Quitado' : 'Pendente';
                        
                        if (saldoFiadoPendente > 0.01) {
                            totalRecebiveis += saldoFiadoPendente;
                        }
                        
                        row.innerHTML = `
                            <td>#${pedido.idpedido}</td>
                            <td>${pedido.data} ${pedido.hora_pedido}</td>
                            <td>${pedido.cliente || 'N/A'}</td>
                            <td>${pedido.telefone_cliente || 'N/A'}</td>
                            <td>${pedido.idmesa == '999' ? 'Delivery' : `Mesa ${pedido.idmesa}`}</td>
                            <td>
                                <div>Total: R$ ${valorLiquido.toFixed(2).replace('.', ',')}</div>
                                ${totalDescontos > 0 ? `<small class="text-muted text-decoration-line-through">R$ ${parseFloat(pedido.valor_total).toFixed(2).replace('.', ',')}</small><br><small class="text-warning">(-R$ ${totalDescontos.toFixed(2).replace('.', ',')} desconto)</small><br>` : ''}
                                <small class="text-success">Pago Real: R$ ${totalPagoNaoFiado.toFixed(2).replace('.', ',')}</small>
                                ${saldoFiadoPendente > 0.01 ? `<small class="text-warning">Fiado: R$ ${saldoFiadoPendente.toFixed(2).replace('.', ',')}</small>` : ''}
                            </td>
                            <td><span class="badge ${statusBadge}">${statusText}</span></td>
                            <td>
                                <button class="btn btn-outline-primary btn-sm" onclick="verDetalhesPedido(${pedido.idpedido})" title="Ver Detalhes">
                                    <i class="fas fa-eye"></i>
                                </button>
                                ${saldoFiadoPendente > 0.01 ? 
                                    `<button class="btn btn-outline-success btn-sm" onclick="quitarPedidoFiado(${pedido.idpedido})" title="Quitar Fiado">
                                        <i class="fas fa-check me-1"></i>Quitar
                                    </button>` : 
                                    `<button class="btn btn-outline-secondary btn-sm" disabled title="Fiado j?? quitado">
                                        <i class="fas fa-check-circle me-1"></i>Quitado
                                    </button>`
                                }
                                <button class="btn btn-outline-info btn-sm" onclick="imprimirPedido(${pedido.idpedido})" title="Imprimir">
                                    <i class="fas fa-print"></i>
                                </button>
                                <button class="btn btn-outline-danger btn-sm" onclick="excluirPedidoFiado(${pedido.idpedido})" title="Excluir Pedido">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </td>
                        `;
                        tbody.appendChild(row);
                    });
                    
                    // Atualizar o card de recebíveis fiado
                    console.log('💰 Total recebíveis calculado:', totalRecebiveis);
                    document.getElementById('totalFiado').textContent = `R$ ${totalRecebiveis.toFixed(2).replace('.', ',')}`;
                    console.log('✅ Tabela atualizada com sucesso!');
                    
                } else {
                    console.error('❌ Erro na resposta:', data);
                    Swal.fire('Erro', 'Erro ao carregar pedidos fiado', 'error');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire('Erro', 'Erro ao carregar pedidos fiado', 'error');
            });
        }

        function carregarTotalRecebiveisFiado() {
            console.log('🔄 Carregando total de recebíveis fiado...');
            
            // Verificar se o elemento existe
            const elemento = document.getElementById('totalFiado');
            if (!elemento) {
                console.error('❌ Elemento totalFiado não encontrado!');
                return;
            }
            
            console.log('🌐 Fazendo requisição para: mvc/ajax/financeiro.php?action=buscar_total_recebiveis_fiado');
            
            fetch('mvc/ajax/financeiro.php?action=buscar_total_recebiveis_fiado', {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/json'
                }
            })
            .then(response => {
                console.log('📡 Resposta recebíveis:', response.status);
                if (!response.ok) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }
                return response.json();
            })
            .then(data => {
                console.log('💰 Dados recebíveis recebidos:', data);
                if (data.success) {
                    const total = parseFloat(data.total_recebiveis || 0).toFixed(2).replace('.', ',');
                    console.log('💰 Atualizando card com total:', total);
                    elemento.textContent = `R$ ${total}`;
                    console.log('✅ Card atualizado com sucesso!');
                } else {
                    console.error('❌ Erro ao carregar recebíveis:', data);
                    elemento.textContent = 'R$ 0,00';
                }
            })
            .catch(error => {
                console.error('❌ Erro na requisição recebíveis:', error);
                elemento.textContent = 'R$ 0,00';
            });
        }

        function quitarPedidoFiado(pedidoId) {
            // Obter filtros de data do formulário
            const dataInicio = document.querySelector('input[name="data_inicio"]')?.value || '';
            const dataFim = document.querySelector('input[name="data_fim"]')?.value || '';
            
            // Construir URL com parâmetros de data
            let url = 'mvc/ajax/financeiro.php?action=buscar_pedidos_fiado';
            if (dataInicio) url += '&data_inicio=' + encodeURIComponent(dataInicio);
            if (dataFim) url += '&data_fim=' + encodeURIComponent(dataFim);
            if (buscaPedidoFiadoAtual()) url += '&busca_pedido=' + buscaPedidoFiadoAtual();
            
            // Buscar dados do pedido usando o endpoint que já funciona
            fetch(url, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Encontrar o pedido específico
                    const pedido = data.pedidos.find(p => p.idpedido == pedidoId);
                    
                    if (!pedido) {
                        Swal.fire('Erro', 'Pedido não encontrado', 'error');
                        return;
                    }
                    
                    const saldoFiado = parseFloat(pedido.saldo_fiado_pendente) || 0;
                    
                    // Verificar se há saldo fiado para quitar
                    if (saldoFiado <= 0.01) {
                        Swal.fire('Aviso', 'Este pedido não possui valores fiado para quitar!', 'info');
                        return;
                    }
                    
                    abrirModalQuitarFiado(pedidoId, saldoFiado, pedido);
                } else {
                    Swal.fire('Erro', 'Erro ao buscar dados do pedido', 'error');
                }
            })
            .catch(error => {
                console.error('Erro ao buscar pedido:', error);
                Swal.fire('Erro', 'Erro ao buscar dados do pedido', 'error');
            });
        }

        function abrirModalQuitarFiado(pedidoId, saldoDevedor, pedido) {
            const totalDescontos = parseFloat(pedido.total_descontos || 0) || 0;
            const valorLiquido = parseFloat(pedido.valor_total) - totalDescontos;
            
            Swal.fire({
                title: 'Quitar Pedido Fiado',
                html: `
                    <div class="mb-3">
                        <p><strong>Pedido:</strong> #${pedidoId}</p>
                        <p><strong>Cliente:</strong> ${pedido.cliente || 'N/A'}</p>
                        <p><strong>Valor Total:</strong> R$ ${valorLiquido.toFixed(2).replace('.', ',')}
                        ${totalDescontos > 0 ? `<br><small class="text-muted text-decoration-line-through">R$ ${parseFloat(pedido.valor_total).toFixed(2).replace('.', ',')}</small> <small class="text-warning">(-R$ ${totalDescontos.toFixed(2).replace('.', ',')} desconto)</small>` : ''}
                        </p>
                        <p><strong>Pago (não fiado):</strong> R$ ${parseFloat(pedido.total_pago_nao_fiado || 0).toFixed(2).replace('.', ',')}</p>
                        <p><strong>Valor Fiado:</strong> R$ ${parseFloat(pedido.total_pago_fiado || 0).toFixed(2).replace('.', ',')}</p>
                        <p class="text-warning"><strong>Saldo Fiado a Quitar:</strong> R$ ${saldoDevedor.toFixed(2).replace('.', ',')}</p>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Forma de Pagamento</label>
                        <select class="form-select" id="formaPagamento" required>
                            <option value="">Selecione a forma de pagamento</option>
                            <option value="Dinheiro">Dinheiro</option>
                            <option value="Cartão Débito">Cartão Débito</option>
                            <option value="Cartão Crédito">Cartão Crédito</option>
                            <option value="PIX">PIX</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Valor a Pagar</label>
                        <input type="number" class="form-control" id="valorPagar" step="0.01" min="0.01" max="${saldoDevedor}" value="${saldoDevedor}" required>
                        <small class="form-text text-muted">Você pode pagar parcialmente ou o valor total do saldo</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Descrição (Opcional)</label>
                        <input type="text" class="form-control" id="descricao" placeholder="Ex: Pagamento parcial do pedido fiado">
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Registrar Pagamento',
                cancelButtonText: 'Cancelar',
                width: '500px',
                didOpen: () => {
                    setTimeout(() => {
                        const valorInput = document.getElementById('valorPagar');
                        if (valorInput) {
                            valorInput.focus();
                            valorInput.select();
                        }
                    }, 300);
                },
                preConfirm: () => {
                    const formaPagamento = document.getElementById('formaPagamento').value;
                    const valorPagar = parseFloat(document.getElementById('valorPagar').value) || 0;
                    const descricao = document.getElementById('descricao').value;
                    
                    if (!formaPagamento) {
                        Swal.showValidationMessage('Forma de pagamento é obrigatória');
                        return false;
                    }
                    
                    if (valorPagar <= 0) {
                        Swal.showValidationMessage('Valor deve ser maior que zero');
                        return false;
                    }
                    
                    // Limitar valor ao saldo devedor
                    if (valorPagar > saldoDevedor + 0.01) {
                        Swal.showValidationMessage('Valor não pode ser maior que o saldo devedor');
                        return false;
                    }
                    
                    return {
                        formaPagamento: formaPagamento,
                        valorPagar: valorPagar,
                        descricao: descricao
                    };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    registrarPagamentoFiado(pedidoId, result.value);
                }
            });
        }

        function registrarPagamentoFiado(pedidoId, dados) {
            const formData = new URLSearchParams();
            formData.append('action', 'registrar_pagamento_fiado');
            formData.append('pedido_id', pedidoId);
            formData.append('forma_pagamento', dados.formaPagamento);
            formData.append('valor_pago', dados.valorPagar);
            formData.append('descricao', dados.descricao);
            
            fetch('mvc/ajax/financeiro.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin',
                body: formData.toString()
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso', 'Pagamento registrado com sucesso!', 'success');
                    
                    // Atualizar dados
                    atualizarPedidosFiado();
                    carregarTotalRecebiveisFiado();
                    
                    // Recarregar página para atualizar todas as abas
                    setTimeout(() => {
                        window.location.reload();
                    }, 1500);
                } else {
                    Swal.fire('Erro', data.message, 'error');
                }
            })
            .catch(error => {
                console.error('Erro ao registrar pagamento:', error);
                Swal.fire('Erro', 'Erro ao registrar pagamento', 'error');
            });
        }

        function exportarPedido(id) {
            // Implementar exportação
            Swal.fire({
                title: 'Exportar Pedido',
                text: 'Funcionalidade em desenvolvimento',
                icon: 'info'
            });
        }

        // Função para excluir pedido fiado
        function excluirPedidoFiado(pedidoId) {
            Swal.fire({
                title: 'Excluir Pedido',
                text: `Tem certeza que deseja excluir o pedido #${pedidoId}? Esta ação não pode ser desfeita!`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                cancelButtonColor: '#3085d6',
                confirmButtonText: 'Sim, excluir!',
                cancelButtonText: 'Cancelar'
            }).then((result) => {
                if (result.isConfirmed) {
                    // Fazer requisição para excluir
                    fetch('mvc/ajax/financeiro.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: `action=excluir_pedido_fiado&pedido_id=${pedidoId}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Sucesso', 'Pedido excluído com sucesso!', 'success');
                            
                            // Atualizar dados
                            atualizarPedidosFiado();
                            carregarTotalRecebiveisFiado();
                            
                            // Recarregar página para atualizar todas as abas
                            setTimeout(() => {
                                window.location.reload();
                            }, 1500);
                        } else {
                            Swal.fire('Erro', data.message || 'Erro ao excluir pedido', 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro ao excluir pedido:', error);
                        Swal.fire('Erro', 'Erro ao excluir pedido', 'error');
                    });
                }
            });
        }

        function forcarCarregamentoFiado() {
            console.log('🚀 FORÇANDO CARREGAMENTO FIADO...');
            
            // Carregar recebíveis
            fetch('mvc/ajax/financeiro.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: 'action=buscar_total_recebiveis_fiado'
            })
            .then(response => response.json())
            .then(data => {
                console.log('💰 Dados recebíveis:', data);
                if (data.success) {
                    const elemento = document.getElementById('totalFiado');
                    if (elemento) {
                        const total = parseFloat(data.total_recebiveis || 0).toFixed(2).replace('.', ',');
                        elemento.textContent = `R$ ${total}`;
                        console.log('✅ Card atualizado: R$ ' + total);
                    }
                }
            });
            
            // Obter filtros de data do formulário
            const dataInicio = document.querySelector('input[name="data_inicio"]')?.value || '';
            const dataFim = document.querySelector('input[name="data_fim"]')?.value || '';
            
            // Carregar pedidos
            const formData = new URLSearchParams();
            formData.append('action', 'buscar_pedidos_fiado');
            if (dataInicio) formData.append('data_inicio', dataInicio);
            if (dataFim) formData.append('data_fim', dataFim);
            if (buscaPedidoFiadoAtual()) formData.append('busca_pedido', buscaPedidoFiadoAtual());
            
            fetch('mvc/ajax/financeiro.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: formData.toString()
            })
            .then(response => response.json())
            .then(data => {
                console.log('📋 Dados pedidos:', data);
                if (data.success) {
                    const tabela = document.querySelector('#tabelaPedidosFiado tbody');
                    if (tabela) {
                        if (data.pedidos.length === 0) {
                            tabela.innerHTML = '<tr><td colspan="8" class="text-center text-muted"><i class="fas fa-info-circle me-2"></i>Nenhum pedido fiado encontrado</td></tr>';
                        } else {
                            tabela.innerHTML = '';
                            data.pedidos.forEach(pedido => {
                                const saldoDevedorReal = parseFloat(pedido.saldo_fiado_pendente) || 0;
                                const totalFiado = parseFloat(pedido.total_pago_fiado) || 0;
                                const totalDescontos = parseFloat(pedido.total_descontos || 0) || 0;
                                const valorLiquido = parseFloat(pedido.valor_total) - totalDescontos;
                                
                                const row = `
                                    <tr>
                                        <td><strong>#${pedido.idpedido}</strong></td>
                                        <td>${pedido.data} ${pedido.hora_pedido}</td>
                                        <td>${pedido.cliente || 'N/A'}</td>
                                        <td>${pedido.telefone_cliente || 'N/A'}</td>
                                        <td>Mesa ${pedido.idmesa}</td>
                                        <td>
                                            <strong>R$ ${valorLiquido.toFixed(2).replace('.', ',')}</strong>
                                            ${totalDescontos > 0 ? `<br><small class="text-muted text-decoration-line-through">R$ ${parseFloat(pedido.valor_total).toFixed(2).replace('.', ',')}</small> <small class="text-warning">(-R$ ${totalDescontos.toFixed(2).replace('.', ',')})</small>` : ''}
                                            ${saldoDevedorReal > 0.01 ? `<br><small class="text-warning">Fiado: R$ ${saldoDevedorReal.toFixed(2).replace('.', ',')}</small>` : ''}
                                        </td>
                                        <td>
                                            <span class="badge bg-${pedido.status_pagamento === 'quitado' ? 'success' : 'warning'}">
                                                ${pedido.status_pagamento === 'quitado' ? 'Quitado' : 'Pendente'}
                                            </span>
                                        </td>
                                        <td>
                                            <button class="btn btn-outline-success btn-sm" onclick="quitarPedidoFiado(${pedido.idpedido})" title="Quitar Saldo Fiado">
                                                <i class="fas fa-check me-1"></i>Quitar
                                            </button>
                                            <button class="btn btn-outline-danger btn-sm" onclick="excluirPedidoFiado(${pedido.idpedido})" title="Excluir Pedido">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                `;
                                tabela.innerHTML += row;
                            });
                            console.log('✅ Tabela atualizada com ' + data.pedidos.length + ' pedidos');
                        }
                    }
                }
            });
        }

        function editarPedido(id) {
            // Buscar dados do pedido
            fetch(`mvc/ajax/pedidos.php?action=buscar_pedido&pedido_id=${id}`)
            .then(response => response.json())
            .then(data => {
                if (data.success && data.pedido) {
                    const pedido = data.pedido;
                    
                    Swal.fire({
                        title: 'Editar Pedido',
                        html: `
                            <div class="mb-3">
                                <label class="form-label">Cliente</label>
                                <input type="text" class="form-control" id="editCliente" value="${pedido.cliente || ''}" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Telefone</label>
                                <input type="text" class="form-control" id="editTelefone" value="${pedido.telefone_cliente || ''}" placeholder="(11) 99999-9999">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Valor Total</label>
                                <div class="input-group">
                                    <span class="input-group-text">R$</span>
                                    <input type="number" class="form-control" id="editValorTotal" value="${pedido.valor_total}" step="0.01" min="0" required>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Status do Pedido</label>
                                <select class="form-select" id="editStatus">
                                    <option value="Pendente" ${pedido.status === 'Pendente' ? 'selected' : ''}>Pendente</option>
                                    <option value="Em Preparo" ${pedido.status === 'Em Preparo' ? 'selected' : ''}>Em Preparo</option>
                                    <option value="Pronto" ${pedido.status === 'Pronto' ? 'selected' : ''}>Pronto</option>
                                    <option value="Entregue" ${pedido.status === 'Entregue' ? 'selected' : ''}>Entregue</option>
                                    <option value="Finalizado" ${pedido.status === 'Finalizado' ? 'selected' : ''}>Finalizado</option>
                                    <option value="Cancelado" ${pedido.status === 'Cancelado' ? 'selected' : ''}>Cancelado</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Status do Pagamento</label>
                                <select class="form-select" id="editStatusPagamento">
                                    <option value="pendente" ${pedido.status_pagamento === 'pendente' ? 'selected' : ''}>Pendente</option>
                                    <option value="parcial" ${pedido.status_pagamento === 'parcial' ? 'selected' : ''}>Parcial</option>
                                    <option value="quitado" ${pedido.status_pagamento === 'quitado' ? 'selected' : ''}>Quitado</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Observações</label>
                                <textarea class="form-control" id="editObservacoes" rows="3" placeholder="Observações sobre o pedido...">${pedido.observacao || ''}</textarea>
                            </div>
                        `,
                        showCancelButton: true,
                        confirmButtonText: 'Salvar',
                        cancelButtonText: 'Cancelar',
                        width: '600px',
                        preConfirm: () => {
                            const cliente = document.getElementById('editCliente').value;
                            const telefone = document.getElementById('editTelefone').value;
                            const valorTotal = document.getElementById('editValorTotal').value;
                            const status = document.getElementById('editStatus').value;
                            const statusPagamento = document.getElementById('editStatusPagamento').value;
                            const observacoes = document.getElementById('editObservacoes').value;
                            
                            if (!cliente || !valorTotal) {
                                Swal.showValidationMessage('Cliente e valor total são obrigatórios');
                                return false;
                            }
                            
                            return {
                                id: id,
                                cliente: cliente,
                                telefone_cliente: telefone,
                                valor_total: valorTotal,
                                status: status,
                                status_pagamento: statusPagamento,
                                observacao: observacoes
                            };
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            atualizarPedido(result.value);
                        }
                    });
                } else {
                    Swal.fire('Erro!', data.message || 'Erro ao buscar pedido', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro!', 'Erro ao processar solicitação', 'error');
            });
        }

        function atualizarPedido(dados) {
            const formData = new URLSearchParams();
            formData.append('action', 'atualizar_pedido');
            Object.keys(dados).forEach(key => {
                formData.append(key, dados[key]);
            });
            
            fetch('mvc/ajax/pedidos.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso!', 'Pedido atualizado com sucesso!', 'success').then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire('Erro!', data.message || 'Erro ao atualizar pedido', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro!', 'Erro ao processar solicitação', 'error');
            });
        }

        function excluirPedido(id) {
            Swal.fire({
                title: 'Excluir Pedido',
                text: 'Tem certeza que deseja excluir este pedido? Esta ação não pode ser desfeita.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#dc3545'
            }).then((result) => {
                if (result.isConfirmed) {
                    // Fazer requisição AJAX para excluir
                    fetch('mvc/ajax/pedidos.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                        },
                        body: `action=excluir_pedido&pedido_id=${id}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                title: 'Excluído!',
                                text: 'Pedido excluído com sucesso.',
                                icon: 'success'
                            }).then(() => {
                                location.reload();
                            });
                        } else {
                            Swal.fire({
                                title: 'Erro!',
                                text: data.message || 'Erro ao excluir pedido',
                                icon: 'error'
                            });
                        }
                    })
                    .catch(error => {
                        console.error('Erro:', error);
                        Swal.fire({
                            title: 'Erro!',
                            text: 'Erro ao processar solicitação',
                            icon: 'error'
                        });
                    });
                }
            });
        }

        // Funções para relatórios
        function abrirModalRelatorio() {
            window.location.href = 'index.php?view=relatorios';
        }

        function gerarRelatorio(tipo) {
            Swal.fire({
                title: 'Gerando Relatório',
                text: 'Aguarde enquanto processamos os dados...',
                icon: 'info',
                allowOutsideClick: false,
                showConfirmButton: false
            });
            
            // Simular geração de relatório
            setTimeout(() => {
                Swal.fire({
                    title: 'Relatório Gerado!',
                    text: 'O relatório foi gerado com sucesso.',
                    icon: 'success'
                });
            }, 2000);
        }
    </script>

    <!-- CARREGAMENTO AUTOMÁTICO - EXECUTA APÓS TODO HTML ESTAR PRONTO -->
    <script>
        console.log('🚀 INICIANDO CARREGAMENTO AUTOMÁTICO...');
        
        // Aguardar um pouco para garantir que tudo esteja carregado
        setTimeout(function() {
            console.log('💰 Carregando card recebíveis fiado automaticamente...');
            
            // Carregar card recebíveis fiado
            fetch('mvc/ajax/financeiro.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: 'action=buscar_total_recebiveis_fiado'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const elemento = document.getElementById('totalFiado');
                    if (elemento) {
                        const total = parseFloat(data.total_recebiveis || 0).toFixed(2).replace('.', ',');
                        elemento.textContent = `R$ ${total}`;
                        console.log('✅ Card recebíveis fiado atualizado: R$ ' + total);
                    }
                }
            })
            .catch(error => {
                console.error('❌ Erro ao carregar recebíveis:', error);
            });
            
            // Obter filtros de data do formulário
            const dataInicio = document.querySelector('input[name="data_inicio"]')?.value || '';
            const dataFim = document.querySelector('input[name="data_fim"]')?.value || '';
            
            // Carregar pedidos fiado automaticamente
            console.log('📋 Carregando pedidos fiado automaticamente...');
            const formData = new URLSearchParams();
            formData.append('action', 'buscar_pedidos_fiado');
            if (dataInicio) formData.append('data_inicio', dataInicio);
            if (dataFim) formData.append('data_fim', dataFim);
            if (buscaPedidoFiadoAtual()) formData.append('busca_pedido', buscaPedidoFiadoAtual());
            
            fetch('mvc/ajax/financeiro.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: formData.toString()
            })
            .then(response => response.json())
            .then(data => {
                console.log('📦 Resposta recebida:', data);
                console.log('📦 Total de pedidos:', data.pedidos?.length || 0);
                
                if (data.success) {
                    const tabela = document.querySelector('#tabelaPedidosFiado tbody');
                    console.log('📋 Tabela encontrada?', !!tabela);
                    
                    if (tabela) {
                        if (data.pedidos.length === 0) {
                            console.log('⚠️ Nenhum pedido fiado encontrado');
                            tabela.innerHTML = '<tr><td colspan="8" class="text-center text-muted"><i class="fas fa-info-circle me-2"></i>Nenhum pedido fiado encontrado</td></tr>';
                        } else {
                            console.log('✅ Renderizando ' + data.pedidos.length + ' pedidos');
                            tabela.innerHTML = '';
                            let totalRecebiveis = 0;
                            
                            data.pedidos.forEach(pedido => {
                                const row = document.createElement('tr');
                                const saldoFiadoPendente = parseFloat(pedido.saldo_fiado_pendente) || 0;
                                const totalPagoNaoFiado = parseFloat(pedido.total_pago_nao_fiado) || 0;
                                const totalPagoFiado = parseFloat(pedido.total_pago_fiado) || 0;
                                const totalDescontos = parseFloat(pedido.total_descontos || 0) || 0;
                                const valorLiquido = parseFloat(pedido.valor_total) - totalDescontos;
                                
                                // Status baseado no status_pagamento do pedido
                                const statusBadge = pedido.status_pagamento === 'quitado' ? 'bg-success' : 'bg-warning';
                                const statusText = pedido.status_pagamento === 'quitado' ? 'Quitado' : 'Pendente';
                                
                                // Somar apenas valores FIADO pendentes ao total de recebíveis
                                if (saldoFiadoPendente > 0.01) {
                                    totalRecebiveis += saldoFiadoPendente;
                                }
                                
                                row.innerHTML = `
                                    <td>#${pedido.idpedido}</td>
                                    <td>${pedido.data} ${pedido.hora_pedido}</td>
                                    <td>${pedido.cliente || 'N/A'}</td>
                                    <td>-</td>
                                    <td>${pedido.idmesa == '999' ? 'Delivery' : `Mesa ${pedido.idmesa}`}</td>
                                    <td>
                                        <div>Total: R$ ${valorLiquido.toFixed(2).replace('.', ',')}</div>
                                        ${totalDescontos > 0 ? `<small class="text-muted text-decoration-line-through">R$ ${parseFloat(pedido.valor_total).toFixed(2).replace('.', ',')}</small><br><small class="text-warning">(-R$ ${totalDescontos.toFixed(2).replace('.', ',')} desconto)</small><br>` : ''}
                                        <small class="text-success">Pago Real: R$ ${totalPagoNaoFiado.toFixed(2).replace('.', ',')}</small>
                                        ${saldoFiadoPendente > 0.01 ? `<small class="text-warning">Fiado: R$ ${saldoFiadoPendente.toFixed(2).replace('.', ',')}</small>` : ''}
                                    </td>
                                    <td><span class="badge ${statusBadge}">${statusText}</span></td>
                                    <td>
                                        <button class="btn btn-outline-primary btn-sm" onclick="verDetalhesPedido(${pedido.idpedido})" title="Ver Detalhes">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                        ${saldoFiadoPendente > 0.01 ? 
                                            `<button class="btn btn-outline-success btn-sm" onclick="quitarPedidoFiado(${pedido.idpedido})" title="Quitar Fiado">
                                                <i class="fas fa-check me-1"></i>Quitar
                                            </button>` : 
                                            `<button class="btn btn-outline-secondary btn-sm" disabled title="Fiado já quitado">
                                                <i class="fas fa-check-circle me-1"></i>Quitado
                                            </button>`
                                        }
                                            <button class="btn btn-outline-info btn-sm" onclick="imprimirPedido(${pedido.idpedido})" title="Imprimir">
                                                <i class="fas fa-print"></i>
                                            </button>
                                            <button class="btn btn-outline-danger btn-sm" onclick="excluirPedidoFiado(${pedido.idpedido})" title="Excluir Pedido">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </td>
                                    `;
                                tabela.appendChild(row);
                            });
                            
                            // Atualizar o card de recebíveis fiado com valores pendentes
                            const elemento = document.getElementById('totalFiado');
                            if (elemento) {
                                elemento.textContent = `R$ ${totalRecebiveis.toFixed(2).replace('.', ',')}`;
                            }
                        }
                        
                        console.log('✅ Pedidos fiado carregados automaticamente: ' + data.pedidos.length + ' pedidos');
                    }
                }
            })
            .catch(error => {
                console.error('❌ Erro ao carregar pedidos fiado:', error);
                const tabela = document.querySelector('#tabelaPedidosFiado tbody');
                if (tabela) {
                    tabela.innerHTML = '<tr><td colspan="8" class="text-center text-danger"><i class="fas fa-exclamation-triangle me-2"></i>Erro ao carregar: ' + error.message + '</td></tr>';
                }
            });
        }, 3000); // Aguardar 3 segundos para garantir que tudo esteja carregado
        
        console.log('✅ Script de carregamento automático configurado!');
        
        // Pesquisa de produtos vendidos
        function pesquisarProduto() {
            const nomeProduto = document.getElementById('pesquisaProduto').value.trim();
            const dataInicio = document.getElementById('dataInicioProduto').value;
            const dataFim = document.getElementById('dataFimProduto').value;
            
            if (!nomeProduto) {
                Swal.fire('Atenção!', 'Digite o nome do produto para pesquisar', 'warning');
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'pesquisar_produto_vendido');
            formData.append('nome_produto', nomeProduto);
            
            fetch('mvc/ajax/financeiro.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const resultadoDiv = document.getElementById('resultadoProduto');
                    const detalhesDiv = document.getElementById('detalhesProduto');
                    
                    if (data.produtos && data.produtos.length > 0) {
                        // Mostrar lista de produtos encontrados
                        let produtosHtml = '<h6 class="mb-3"><i class="fas fa-list me-2"></i>Produtos Encontrados (' + data.produtos.length + '):</h6>';
                        produtosHtml += '<div class="list-group mb-3">';
                        
                        data.produtos.forEach(produto => {
                            produtosHtml += `
                                <a href="#" class="list-group-item list-group-item-action" 
                                   onclick="buscarEstatisticasProduto(${produto.id}, '${produto.nome}', '${dataInicio}', '${dataFim}'); return false;">
                                    <i class="fas fa-box me-2"></i>${produto.nome}
                                </a>
                            `;
                        });
                        
                        produtosHtml += '</div>';
                        produtosHtml += '<div id="estatisticasProduto" style="display: none;"></div>';
                        
                        detalhesDiv.innerHTML = produtosHtml;
                    } else {
                        detalhesDiv.innerHTML = '<p class="text-muted">Nenhum produto encontrado com este nome.</p>';
                    }
                    
                    resultadoDiv.style.display = 'block';
                } else {
                    Swal.fire('Erro!', data.message || 'Erro ao pesquisar produto', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro!', 'Erro ao processar pesquisa', 'error');
            });
        }
        
        // Buscar estatísticas de um produto específico
        function buscarEstatisticasProduto(produtoId, produtoNome, dataInicio, dataFim) {
            const formData = new FormData();
            formData.append('action', 'buscar_estatisticas_produto');
            formData.append('produto_id', produtoId);
            formData.append('data_inicio', dataInicio);
            formData.append('data_fim', dataFim);
            
            // Mostrar loading
            const estatisticasDiv = document.getElementById('estatisticasProduto');
            estatisticasDiv.style.display = 'block';
            estatisticasDiv.innerHTML = '<div class="text-center"><i class="fas fa-spinner fa-spin me-2"></i>Carregando estatísticas...</div>';
            
            fetch('mvc/ajax/financeiro.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success && data.produto) {
                    const produto = data.produto;
                    estatisticasDiv.innerHTML = `
                        <div class="alert alert-success">
                            <h6><i class="fas fa-chart-line me-2"></i>Estatísticas do Produto: <strong>${produto.nome}</strong></h6>
                            <hr>
                            <div class="row mt-3">
                                <div class="col-md-4">
                                    <strong>Quantidade Vendida:</strong><br>
                                    <span class="h5 text-primary">${produto.quantidade_vendida || 0}</span>
                                </div>
                                <div class="col-md-4">
                                    <strong>Receita Total:</strong><br>
                                    <span class="h5 text-success fw-bold">R$ ${parseFloat(produto.receita_total || 0).toFixed(2).replace('.', ',')}</span>
                                </div>
                                <div class="col-md-4">
                                    <strong>Valor Unitário Médio:</strong><br>
                                    <span class="h5 text-info">R$ ${parseFloat(produto.valor_unitario_medio || 0).toFixed(2).replace('.', ',')}</span>
                                </div>
                            </div>
                            <div class="row mt-3">
                                <div class="col-md-6">
                                    <strong>Total de Pedidos:</strong> ${produto.total_pedidos || 0}
                                </div>
                                <div class="col-md-6">
                                    <strong>Período:</strong> ${dataInicio} até ${dataFim}
                                </div>
                            </div>
                        </div>
                    `;
                } else {
                    estatisticasDiv.innerHTML = '<div class="alert alert-warning">Nenhuma venda encontrada para este produto no período selecionado.</div>';
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                estatisticasDiv.innerHTML = '<div class="alert alert-danger">Erro ao carregar estatísticas do produto.</div>';
            });
        }
        
        // Permitir pesquisa ao pressionar Enter
        document.addEventListener('DOMContentLoaded', function() {
            const pesquisaInput = document.getElementById('pesquisaProduto');
            if (pesquisaInput) {
                pesquisaInput.addEventListener('keypress', function(e) {
                    if (e.key === 'Enter') {
                        pesquisarProduto();
                    }
                });
            }
        });
        
        // Abrir modal de pagamento de funcionário
        function abrirModalPagamentoFuncionario() {
            // Buscar lista de usuários
            fetch('mvc/ajax/financeiro.php?action=listar_funcionarios')
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    let optionsHtml = '<option value="">Selecione o funcionário</option>';
                    data.funcionarios.forEach(func => {
                        optionsHtml += `<option value="${func.id}">${func.login} - ${func.nome || func.login}</option>`;
                    });
                    
                    Swal.fire({
                        title: 'Pagamento de Funcionário',
                        html: `
                            <form id="formPagamentoFuncionario">
                                <div class="mb-3">
                                    <label class="form-label">Funcionário <span class="text-danger">*</span></label>
                                    <select class="form-select" id="funcionarioId" required>
                                        ${optionsHtml}
                                    </select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Tipo de Pagamento <span class="text-danger">*</span></label>
                                    <select class="form-select" id="tipoPagamento" required>
                                        <option value="">Selecione o tipo</option>
                                        <option value="salario">Salário</option>
                                        <option value="adiantamento">Adiantamento</option>
                                        <option value="bonus">Bônus</option>
                                        <option value="outros">Outros</option>
                                    </select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Valor <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <span class="input-group-text">R$</span>
                                        <input type="number" class="form-control" id="valorPagamento" step="0.01" min="0" required>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Data do Pagamento <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control" id="dataPagamento" value="<?= date('Y-m-d') ?>" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Data de Referência (para salários)</label>
                                    <input type="date" class="form-control" id="dataReferencia">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Forma de Pagamento</label>
                                    <select class="form-select" id="formaPagamento">
                                        <option value="">Selecione</option>
                                        <option value="dinheiro">Dinheiro</option>
                                        <option value="pix">PIX</option>
                                        <option value="transferencia">Transferência</option>
                                        <option value="cheque">Cheque</option>
                                    </select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Conta</label>
                                    <select class="form-select" id="contaPagamento">
                                        <option value="">Selecione a conta</option>
                                        <?php foreach ($contas as $conta): ?>
                                            <option value="<?= $conta['id'] ?>"><?= htmlspecialchars($conta['nome']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Observações</label>
                                    <textarea class="form-control" id="observacoesPagamento" rows="3" placeholder="Informações adicionais sobre o pagamento..."></textarea>
                                </div>
                            </form>
                        `,
                        showCancelButton: true,
                        confirmButtonText: 'Salvar Pagamento',
                        cancelButtonText: 'Cancelar',
                        width: '600px',
                        preConfirm: () => {
                            const funcionarioId = document.getElementById('funcionarioId').value;
                            const tipoPagamento = document.getElementById('tipoPagamento').value;
                            const valor = document.getElementById('valorPagamento').value;
                            const dataPagamento = document.getElementById('dataPagamento').value;
                            const dataReferencia = document.getElementById('dataReferencia').value;
                            const formaPagamento = document.getElementById('formaPagamento').value;
                            const contaId = document.getElementById('contaPagamento').value;
                            const observacoes = document.getElementById('observacoesPagamento').value;
                            
                            if (!funcionarioId || !tipoPagamento || !valor || !dataPagamento) {
                                Swal.showValidationMessage('Preencha todos os campos obrigatórios');
                                return false;
                            }
                            
                            if (parseFloat(valor) <= 0) {
                                Swal.showValidationMessage('O valor deve ser maior que zero');
                                return false;
                            }
                            
                            return {
                                funcionario_id: funcionarioId,
                                tipo_pagamento: tipoPagamento,
                                valor: valor,
                                data_pagamento: dataPagamento,
                                data_referencia: dataReferencia || null,
                                forma_pagamento: formaPagamento || null,
                                conta_id: contaId || null,
                                observacoes: observacoes || null
                            };
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            salvarPagamentoFuncionario(result.value);
                        }
                    });
                } else {
                    Swal.fire('Erro!', data.message || 'Erro ao carregar funcionários', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro!', 'Erro ao carregar funcionários', 'error');
            });
        }
        
        // Salvar pagamento de funcionário
        function salvarPagamentoFuncionario(dados) {
            console.log('Salvando pagamento:', dados);
            
            const formData = new FormData();
            formData.append('action', 'salvar_pagamento_funcionario');
            Object.keys(dados).forEach(key => {
                if (dados[key] !== null && dados[key] !== undefined) {
                    formData.append(key, dados[key]);
                }
            });
            
            fetch('mvc/ajax/financeiro.php', {
                method: 'POST',
                body: formData
            })
            .then(async response => {
                const text = await response.text();
                console.log('Resposta do servidor (pagamento):', text);
                console.log('Status HTTP:', response.status);
                
                if (!response.ok) {
                    try {
                        const json = JSON.parse(text);
                        console.error('Erro JSON:', json);
                        throw new Error(json.message || `HTTP ${response.status}: ${response.statusText}`);
                    } catch (e) {
                        if (e instanceof Error && e.message && e.message !== text) {
                            throw e;
                        }
                        console.error('Erro texto:', text);
                        throw new Error(text || `HTTP ${response.status}: ${response.statusText}`);
                    }
                }
                
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('Erro ao fazer parse do JSON:', e);
                    console.error('Texto da resposta:', text);
                    throw new Error('Resposta inválida do servidor: ' + text.substring(0, 200));
                }
            })
            .then(data => {
                console.log('Dados recebidos:', data);
                if (data.success) {
                    Swal.fire('Sucesso!', 'Pagamento registrado com sucesso!', 'success')
                        .then(() => {
                            location.reload();
                        });
                } else {
                    Swal.fire('Erro!', data.message || 'Erro ao salvar pagamento', 'error');
                }
            })
            .catch(error => {
                console.error('Erro completo:', error);
                console.error('Stack trace:', error.stack);
                Swal.fire('Erro!', 'Erro ao processar pagamento: ' + error.message, 'error');
            });
        }
        
        // Funções de exportação e importação
        function exportarDados(tipo) {
            // tipo da tela -> tipo do exportador (api/exportar.php, CSV que abre no Excel)
            const tipos = { financial: 'lancamentos', orders: 'pedidos', paid_orders: 'quitados', credit_orders: 'fiado' };
            if (!tipos[tipo]) {
                alert('Tipo de exportação inválido');
                return;
            }
            const f = document.getElementById('filtroForm');
            const campo = (n) => (f && f.elements[n] ? f.elements[n].value : '');
            const p = new URLSearchParams({ tipo: tipos[tipo] });
            if (tipo !== 'credit_orders') { // o fiado em aberto é sempre o saldo atual, sem período
                if (campo('data_inicio')) p.set('data_inicio', campo('data_inicio'));
                if (campo('data_fim')) p.set('data_fim', campo('data_fim'));
            }
            if (tipo === 'financial') {
                if (['receita', 'despesa'].includes(campo('tipo'))) p.set('tipo_lancamento', campo('tipo'));
                if (campo('categoria_id')) p.set('categoria_id', campo('categoria_id'));
                if (campo('conta_id')) p.set('conta_id', campo('conta_id'));
            }
            // download pelo navegador (a sessão vai junto); se a resposta for erro, o navegador mostra o JSON
            window.location.href = 'api/exportar.php?' + p.toString();
        }
        
        function abrirModalImportacao() {
            const modal = new bootstrap.Modal(document.getElementById('modalImportacao'));
            modal.show();
        }
        
        function importarDados() {
            const fileInput = document.getElementById('importFile');
            const tipoSelect = document.getElementById('importTipo');
            
            if (!fileInput.files[0]) {
                alert('Selecione um arquivo para importar');
                return;
            }
            
            if (!tipoSelect.value) {
                alert('Selecione o tipo de dados para importar');
                return;
            }
            
            const formData = new FormData();
            formData.append('file', fileInput.files[0]);
            formData.append('action', `import_${tipoSelect.value}`);
            
            // Mostrar loading
            const btnImportar = document.getElementById('btnImportar');
            const originalText = btnImportar.innerHTML;
            btnImportar.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Importando...';
            btnImportar.disabled = true;
            
            fetch('api/import.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(`Importação concluída! ${data.imported} registros importados.`);
                    if (data.errors && data.errors.length > 0) {
                        console.warn('Erros durante importação:', data.errors);
                    }
                    // Recarregar a página para mostrar os dados atualizados
                    location.reload();
                } else {
                    alert('Erro na importação: ' + data.error);
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro na importação: ' + error.message);
            })
            .finally(() => {
                btnImportar.innerHTML = originalText;
                btnImportar.disabled = false;
            });
        }
    </script>
    
    <!-- Modal de Importação -->
    <div class="modal fade" id="modalImportacao" tabindex="-1" aria-labelledby="modalImportacaoLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalImportacaoLabel">
                        <i class="fas fa-upload me-2"></i>
                        Importar Dados Financeiros
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="importTipo" class="form-label">Tipo de Dados</label>
                        <select class="form-select" id="importTipo" required>
                            <option value="">Selecione o tipo de dados</option>
                            <option value="financial">Lançamentos Financeiros</option>
                            <option value="orders">Pedidos</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="importFile" class="form-label">Arquivo CSV</label>
                        <input type="file" class="form-control" id="importFile" accept=".csv" required>
                        <div class="form-text">
                            Selecione um arquivo CSV exportado anteriormente do sistema.
                        </div>
                    </div>
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong>Importante:</strong> O arquivo deve estar no formato CSV exportado pelo sistema. 
                        Dados existentes com o mesmo ID serão atualizados, novos registros serão criados.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-primary" id="btnImportar" onclick="importarDados()">
                        <i class="fas fa-upload me-1"></i>
                        Importar
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Exportar/Enviar NFC-e por período -->
    <div class="modal fade" id="modalExportarNfce" tabindex="-1" aria-labelledby="modalExportarNfceLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalExportarNfceLabel">
                        <i class="fas fa-file-export me-2"></i> Exportar / Enviar NFC-e
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Período</label>
                        <select class="form-select" id="nfcePeriodoPreset" onchange="onMudarPeriodoPresetNfce()">
                            <option value="mes_atual">Este mês</option>
                            <option value="mes_passado">Mês passado</option>
                            <option value="15dias">Últimos 15 dias</option>
                            <option value="30dias">Últimos 30 dias</option>
                            <option value="tudo">Tudo (sem filtro de data)</option>
                            <option value="custom">Personalizado…</option>
                        </select>
                    </div>
                    <div class="row g-2 mb-3" id="nfcePeriodoCustomRow" style="display:none">
                        <div class="col-6">
                            <label class="form-label small">De</label>
                            <input type="date" id="nfceDataInicio" class="form-control">
                        </div>
                        <div class="col-6">
                            <label class="form-label small">Até</label>
                            <input type="date" id="nfceDataFim" class="form-control">
                        </div>
                    </div>
                    <div class="mb-1">
                        <label class="form-label fw-semibold">Status</label>
                        <select class="form-select" id="nfceStatusFiltro">
                            <option value="all">Todas</option>
                            <option value="issued">Somente autorizadas</option>
                            <option value="cancelled">Somente canceladas</option>
                        </select>
                    </div>
                    <div class="form-text mb-2">
                        As exportações abaixo consideram <strong>todas</strong> as notas do período, não apenas as que estão sendo exibidas na tela.
                    </div>
                    <hr>
                    <div class="d-grid gap-2">
                        <button type="button" class="btn btn-outline-primary" onclick="baixarCsvNfcePeriodo()">
                            <i class="fas fa-file-csv me-1"></i> Baixar planilha CSV
                        </button>
                        <button type="button" class="btn btn-outline-dark" onclick="baixarZipNfcePeriodo()">
                            <i class="fas fa-file-archive me-1"></i> Baixar XMLs (ZIP)
                        </button>
                        <button type="button" class="btn btn-success" id="btnEnviarContadorNfce" onclick="enviarContadorNfcePeriodo()">
                            <i class="fas fa-paper-plane me-1"></i> Enviar para o contador por e-mail
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
<script>
let _nfceFinanceiroCarregado = false;

let _nfceNotasCache = [];

function abrirModalExportarNfce() {
    document.getElementById('nfcePeriodoPreset').value = 'mes_atual';
    document.getElementById('nfcePeriodoCustomRow').style.display = 'none';
    document.getElementById('nfceStatusFiltro').value = 'all';
    new bootstrap.Modal(document.getElementById('modalExportarNfce')).show();
}

function onMudarPeriodoPresetNfce() {
    const preset = document.getElementById('nfcePeriodoPreset').value;
    document.getElementById('nfcePeriodoCustomRow').style.display = preset === 'custom' ? '' : 'none';
    if (preset === 'custom' && !document.getElementById('nfceDataInicio').value) {
        const hoje = new Date();
        document.getElementById('nfceDataFim').value = hoje.toISOString().slice(0,10);
        document.getElementById('nfceDataInicio').value = hoje.toISOString().slice(0,10);
    }
}

// Converte o preset (ou datas personalizadas) selecionado em {inicio, fim} no formato YYYY-MM-DD.
// Retorna {inicio:null, fim:null} para "tudo" (sem filtro de data).
function resolverPeriodoNfce() {
    const preset = document.getElementById('nfcePeriodoPreset').value;
    const fmt = d => d.toISOString().slice(0,10);
    const hoje = new Date();

    if (preset === 'tudo') return { inicio: null, fim: null };

    if (preset === 'custom') {
        const inicio = document.getElementById('nfceDataInicio').value;
        const fim = document.getElementById('nfceDataFim').value;
        if (!inicio || !fim) return null;
        return { inicio, fim };
    }

    if (preset === '15dias' || preset === '30dias') {
        const dias = preset === '15dias' ? 15 : 30;
        const inicio = new Date(hoje); inicio.setDate(inicio.getDate() - dias);
        return { inicio: fmt(inicio), fim: fmt(hoje) };
    }

    if (preset === 'mes_passado') {
        const inicio = new Date(hoje.getFullYear(), hoje.getMonth() - 1, 1);
        const fim    = new Date(hoje.getFullYear(), hoje.getMonth(), 0);
        return { inicio: fmt(inicio), fim: fmt(fim) };
    }

    // mes_atual (padrão)
    const inicio = new Date(hoje.getFullYear(), hoje.getMonth(), 1);
    return { inicio: fmt(inicio), fim: fmt(hoje) };
}

function baixarCsvNfcePeriodo() {
    const periodo = resolverPeriodoNfce();
    if (!periodo) {
        Swal.fire({ toast:true, position:'top-end', icon:'warning', title:'Informe as duas datas do período personalizado', showConfirmButton:false, timer:2500 });
        return;
    }
    const status = document.getElementById('nfceStatusFiltro').value;
    let url = 'mvc/ajax/fiscal_info.php?action=export_csv&status=' + encodeURIComponent(status);
    if (periodo.inicio) url += '&data_inicio=' + periodo.inicio + '&data_fim=' + periodo.fim;
    window.location.href = url;
}

function baixarZipNfcePeriodo() {
    const periodo = resolverPeriodoNfce();
    if (!periodo) {
        Swal.fire({ toast:true, position:'top-end', icon:'warning', title:'Informe as duas datas do período personalizado', showConfirmButton:false, timer:2500 });
        return;
    }
    const status = document.getElementById('nfceStatusFiltro').value;
    let url = 'mvc/ajax/fiscal_info.php?action=download_xmls_zip&status=' + encodeURIComponent(status);
    if (periodo.inicio) url += '&data_inicio=' + periodo.inicio + '&data_fim=' + periodo.fim;
    window.location.href = url;
}

function enviarContadorNfcePeriodo() {
    const periodo = resolverPeriodoNfce();
    if (!periodo || !periodo.inicio) {
        Swal.fire({ toast:true, position:'top-end', icon:'warning', title:'Selecione um período com data inicial e final para enviar por e-mail', showConfirmButton:false, timer:3000 });
        return;
    }
    const btn = document.getElementById('btnEnviarContadorNfce');
    const htmlOriginal = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Enviando...';

    fetch('mvc/ajax/fiscal_info.php?action=enviar_relatorio_contador', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ data_inicio: periodo.inicio, data_fim: periodo.fim })
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        btn.innerHTML = htmlOriginal;
        if (d.success) {
            bootstrap.Modal.getInstance(document.getElementById('modalExportarNfce'))?.hide();
            Swal.fire('Enviado!', d.message || 'Relatório enviado ao contador com sucesso.', 'success');
        } else {
            Swal.fire('Não foi possível enviar', d.error || 'Falha ao enviar e-mail.', 'error');
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerHTML = htmlOriginal;
        Swal.fire('Erro', 'Erro de comunicação ao tentar enviar.', 'error');
    });
}

function carregarNotasFiscaisFinanceiro() {
    if (_nfceFinanceiroCarregado) return;
    _nfceFinanceiroCarregado = true;

    fetch('mvc/ajax/fiscal_info.php?action=listar_notas')
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                document.getElementById('nfce-financeiro-tabela').innerHTML =
                    '<div class="alert alert-warning">' + (data.error || 'Erro ao carregar') + '</div>';
                return;
            }

            // Cards resumo
            const auth = data.resumo.issued || {qtd:0, total:0};
            const canc = data.resumo.cancelled || {qtd:0, total:0};
            document.getElementById('nfce-resumo-cards').innerHTML = `
                <div class="col-md-4">
                    <div class="card border-0 bg-success bg-opacity-10 text-center p-3">
                        <div class="fs-4 fw-bold text-success">${auth.qtd}</div>
                        <div class="small text-muted">Autorizadas</div>
                        <div class="fw-bold text-success">R$ ${fmtMoeda(auth.total)}</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 bg-danger bg-opacity-10 text-center p-3">
                        <div class="fs-4 fw-bold text-danger">${canc.qtd}</div>
                        <div class="small text-muted">Canceladas</div>
                        <div class="fw-bold text-danger">R$ ${fmtMoeda(canc.total)}</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 bg-primary bg-opacity-10 text-center p-3">
                        <div class="fs-4 fw-bold text-primary">${data.total}</div>
                        <div class="small text-muted">Total notas</div>
                        <div class="fw-bold text-primary">R$ ${fmtMoeda(auth.total)}</div>
                    </div>
                </div>`;

            // Tabela
            if (!data.notas.length) {
                document.getElementById('nfce-financeiro-tabela').innerHTML =
                    '<div class="text-center py-4 text-muted"><i class="fas fa-receipt fs-2 d-block mb-2 opacity-25"></i>Nenhuma nota emitida ainda.</div>';
                return;
            }

            _nfceNotasCache = data.notas;
            const rows = data.notas.map(n => {
                const badge = n.status === 'issued'
                    ? '<span class="badge bg-success">Autorizada</span>'
                    : n.status === 'cancelled'
                        ? '<span class="badge bg-danger">Cancelada</span>'
                        : '<span class="badge bg-secondary">' + n.status + '</span>';
                const chaveShort = n.chave_acesso ? n.chave_acesso.substring(0,22) + '…' : '–';
                const data_fmt = n.data_emissao ? new Date(n.data_emissao).toLocaleString('pt-BR') : '–';
                return `<tr>
                    <td><strong>${n.numero_nota || '–'}</strong></td>
                    <td>${n.serie_nota || '1'}</td>
                    <td>${n.pedido_id ? '<a href="index.php?view=fechar_pedido&pedido_id=' + n.pedido_id + '">#' + n.pedido_id + '</a>' : '–'}</td>
                    <td>R$ ${fmtMoeda(n.valor_total)}</td>
                    <td>${badge}</td>
                    <td>${data_fmt}</td>
                    <td><code style="font-size:10px">${chaveShort}</code></td>
                    <td class="text-nowrap">
                        ${n.chave_acesso ? `<button class="btn btn-sm btn-outline-secondary me-1" onclick="copiarChaveNfce('${n.chave_acesso}')" title="Copiar chave"><i class="fas fa-copy"></i></button>` : ''}
                        ${n.tem_xml ? `<button class="btn btn-sm btn-outline-success me-1" onclick="window.open('mvc/ajax/fiscal_info.php?action=imprimir_nfce&nota_id=${n.id}','_blank','width=420,height=700,scrollbars=yes')" title="Imprimir NFC-e"><i class="fas fa-print"></i></button>` : ''}
                        ${n.tem_xml ? `<button class="btn btn-sm btn-outline-primary me-1" onclick="baixarXmlNfce(${n.id})" title="Baixar XML"><i class="fas fa-file-code"></i></button>` : ''}
                        ${n.status === 'issued' ? `<button class="btn btn-sm btn-outline-danger" onclick="cancelarNotaFinanceiro(${n.id},'${n.numero_nota||''}')" title="Cancelar NFC-e"><i class="fas fa-ban"></i></button>` : ''}
                    </td>
                </tr>`;
            }).join('');

            document.getElementById('nfce-financeiro-tabela').innerHTML = `
                <div class="table-responsive">
                    <table class="table table-hover table-sm align-middle">
                        <thead class="table-light">
                            <tr><th>Nº</th><th>Série</th><th>Pedido</th><th>Valor</th><th>Status</th><th>Emissão</th><th>Chave</th><th></th></tr>
                        </thead>
                        <tbody>${rows}</tbody>
                    </table>
                </div>`;
        })
        .catch(() => {
            document.getElementById('nfce-financeiro-tabela').innerHTML =
                '<div class="alert alert-danger">Erro de comunicação</div>';
        });
}

function fmtMoeda(v) { return parseFloat(v||0).toFixed(2).replace('.',',').replace(/\B(?=(\d{3})+(?!\d))/g,'.'); }

function copiarChaveNfce(chave) {
    navigator.clipboard.writeText(chave).then(() => {
        Swal.fire({ toast:true, position:'top-end', icon:'success', title:'Chave copiada!', showConfirmButton:false, timer:2000 });
    });
}

function baixarXmlNfce(id) {
    window.location.href = 'mvc/ajax/fiscal_info.php?action=download_xml&nota_id=' + id;
}

function cancelarNotaFinanceiro(notaId, numeroNota) {
    Swal.fire({
        title: 'Cancelar NFC-e?',
        html: `Deseja cancelar a Nota Fiscal nº <strong>${numeroNota}</strong>?<br><small class="text-muted">Esta ação é irreversível e será enviada ao SEFAZ.</small>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Sim, cancelar',
        cancelButtonText: 'Não'
    }).then(result => {
        if (!result.isConfirmed) return;
        Swal.fire({ title: 'Cancelando...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
        fetch('mvc/ajax/fiscal_info.php?action=cancelar_nfce', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ nota_id: notaId })
        })
        .then(r => r.json())
        .then(d => {
            if (d.success) {
                Swal.fire('Cancelada!', d.message || 'Nota cancelada com sucesso.', 'success');
                _nfceFinanceiroCarregado = false;
                carregarNotasFiscaisFinanceiro();
            } else {
                Swal.fire('Erro', d.error || 'Falha ao cancelar.', 'error');
            }
        })
        .catch(() => Swal.fire('Erro', 'Falha de comunicação.', 'error'));
    });
}
</script>
</body>
</html>