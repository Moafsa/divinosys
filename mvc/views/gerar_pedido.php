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

// Debug: Se não tem tenant/filial, usar valores padrão
if (!$tenant) {
    $tenant = $db->fetch("SELECT * FROM tenants WHERE id = 1");
    if ($tenant) {
        $session->setTenant($tenant);
    }
}

if (!$filial) {
    $filial = $db->fetch("SELECT * FROM filiais WHERE id = 1");
    if ($filial) {
        $session->setFilial($filial);
    }
}

// Check if editing a pedido
$editarPedido = null;
$pedidoId = $_GET['editar'] ?? '';
if ($pedidoId) {
    $editarPedido = $db->fetch(
        "SELECT p.*, c.nome as cliente_nome, c.telefone as cliente_telefone, c.id as cliente_id, c.email as cliente_email, c.cpf as cliente_cpf,
                CASE 
                    WHEN p.delivery = true OR p.tipo_entrega = 'delivery' OR p.idmesa = '999' THEN '999'
                    ELSE p.idmesa
                END as id_mesa,
                CASE 
                    WHEN p.delivery = true OR p.tipo_entrega = 'delivery' OR p.idmesa = '999' THEN 'Delivery'
                    WHEN m.nome IS NOT NULL THEN m.nome
                    ELSE 'Mesa ' || p.idmesa
                END as mesa_nome
         FROM pedido p 
         LEFT JOIN mesas m ON p.idmesa::varchar = m.id_mesa AND m.tenant_id = p.tenant_id AND m.filial_id = p.filial_id
         LEFT JOIN usuarios_globais c ON p.usuario_global_id = c.id
         WHERE p.idpedido = ? AND p.tenant_id = ? AND p.filial_id = ?",
        [$pedidoId, $tenant['id'], $filial['id']]
    );
    
    if ($editarPedido) {
        try {
            // Get itens do pedido
            $editarPedido['itens'] = $db->fetchAll(
                "SELECT pi.*, pr.nome as produto_nome 
                 FROM pedido_itens pi 
                 LEFT JOIN produtos pr ON pi.produto_id = pr.id AND pr.tenant_id = pi.tenant_id AND pr.filial_id = ?
                 WHERE pi.pedido_id = ? AND pi.tenant_id = ?",
                [$filial['id'], $pedidoId, $tenant['id']]
            );
            
            // Processar ingredientes para cada item
            foreach ($editarPedido['itens'] as &$item) {
                $item['ingredientes_com'] = $item['ingredientes_com'] ? explode(', ', $item['ingredientes_com']) : [];
                $item['ingredientes_sem'] = $item['ingredientes_sem'] ? explode(', ', $item['ingredientes_sem']) : [];
            }
            unset($item); // solta a referência: sem isso, qualquer outro uso de $item na página altera o último produto
        } catch (Exception $e) {
            error_log("Erro ao buscar itens do pedido $pedidoId: " . $e->getMessage());
            $editarPedido['itens'] = [];
        }
    }
}

// Obter modo de operação
$modoOperacao = 'mesas';
if ($tenant && $filial) {
    $modoRow = $db->fetch("SELECT setting_value FROM filial_settings WHERE tenant_id = ? AND filial_id = ? AND setting_key = 'modo_operacao'", [$tenant['id'], $filial['id']]);
    if ($modoRow) {
        $modoOperacao = $modoRow['setting_value'];
    }
}

// Get mesas data
$mesas = [];
if ($tenant && $filial) {
    $mesas = $db->fetchAll(
        "SELECT * FROM mesas WHERE tenant_id = ? AND filial_id = ? AND (tipo_atendimento != 'comanda' OR tipo_atendimento IS NULL OR (tipo_atendimento = 'comanda' AND (NULLIF(TRIM(cliente_nome), '') IS NOT NULL OR EXISTS (
            SELECT 1 FROM pedido p WHERE p.idmesa::varchar = mesas.id_mesa AND p.tenant_id = mesas.tenant_id
            AND (p.status IN ('Pendente','Em Preparo','Pronto','Entregue','Saiu para Entrega') OR COALESCE(TRIM(p.status), '') = '')
            AND COALESCE(p.status_pagamento, '') != 'quitado'
        )))) ORDER BY NULLIF(regexp_replace(id_mesa, '\D', '', 'g'), '')::integer, id_mesa",
        [$tenant['id'], $filial['id']]
    );
}

// Get produtos data with ingredients
$produtos = [];
if ($tenant && $filial) {
    try {
        // Buscar TODOS os produtos - query simples sem JOIN primeiro para garantir unicidade
        $produtosIds = $db->fetchAll(
            "SELECT DISTINCT id FROM produtos 
             WHERE tenant_id = ? AND filial_id = ?
             ORDER BY id",
            [$tenant['id'], $filial['id']]
        );
        
        // Se não encontrou produtos, retornar array vazio
        if (empty($produtosIds)) {
            $produtosRaw = [];
        } else {
            // Buscar dados completos dos produtos únicos
            $ids = array_column($produtosIds, 'id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            
            $produtosRaw = $db->fetchAll(
                "SELECT p.id, p.nome, p.preco_normal, p.preco_mini, p.preco_promocional, p.em_promocao, 
                        p.descricao, p.imagem, p.categoria_id, p.ativo, p.estoque_atual, p.estoque_minimo, 
                        p.preco_custo, p.tenant_id, p.filial_id, c.nome as categoria_nome 
                 FROM produtos p 
                 LEFT JOIN categorias c ON p.categoria_id = c.id 
                 WHERE p.id IN ($placeholders)
                 ORDER BY c.nome, p.nome",
                $ids
            );
        }
    } catch (Exception $e) {
        error_log("Erro ao buscar produtos: " . $e->getMessage());
        $produtosRaw = [];
    }
    
    // Garantir que não há duplicados - usar array associativo indexado por ID
    // Esta é uma proteção extra caso a query retorne duplicados
    $produtosTemp = [];
    $duplicadosEncontrados = [];
    
    foreach ($produtosRaw as $produto) {
        $produtoId = (int)$produto['id'];
        
        // Se já existe, logar e pular (manter o primeiro)
        if (isset($produtosTemp[$produtoId])) {
            $duplicadosEncontrados[] = "ID {$produtoId} - {$produto['nome']}";
            continue;
        }
        
        $produtosTemp[$produtoId] = $produto;
    }
    
    // Se encontrou duplicados, logar
    if (count($duplicadosEncontrados) > 0) {
        error_log("⚠️ PRODUTOS DUPLICADOS REMOVIDOS: " . implode(', ', $duplicadosEncontrados));
    }
    
    // Converter de volta para array indexado numericamente
    $produtos = array_values($produtosTemp);
    
    // Debug final
    error_log("✅ Total de produtos únicos: " . count($produtos) . " de " . count($produtosRaw) . " retornados pela query");
} else {
    // Se não há tenant/filial, garantir array vazio
    $produtos = [];
}

// Buscar ingredientes para cada produto
// IMPORTANTE: Não usar referência (&) para evitar problemas de duplicação
foreach ($produtos as $key => $produto) {
    try {
        $ingredientes = $db->fetchAll(
            "SELECT i.id, i.nome, i.tipo, i.preco_adicional, COALESCE(pi.padrao, true) as padrao
             FROM ingredientes i
             INNER JOIN produto_ingredientes pi ON i.id = pi.ingrediente_id
             WHERE pi.produto_id = ? AND COALESCE(i.disponivel, true) = true
             ORDER BY i.tipo, i.nome",
            [$produto['id']]
        );
        $produtos[$key]['ingredientes'] = $ingredientes;
    } catch (Exception $e) {
        $produtos[$key]['ingredientes'] = [];
    }
}

// Buscar TODOS os ingredientes disponíveis para personalização (igual desktop)
$todosIngredientes = [];
if ($tenant && $filial) {
    try {
        $todosIngredientes = $db->fetchAll(
            "SELECT * FROM ingredientes 
             WHERE tenant_id = ? AND filial_id = ? AND COALESCE(disponivel, true) = true
             ORDER BY nome",
            [$tenant['id'], $filial['id']]
        );
    } catch (Exception $e) {
        $todosIngredientes = [];
    }
} else {
    // Se não há tenant/filial na sessão, usar valores padrão
    $tenantId = $session->getTenantId() ?? 1;
    $filialId = $session->getFilialId();
    
    if ($filialId === null) {
        // Se não há filial específica, usar filial padrão do tenant
        $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
        $filialId = $filial_padrao ? $filial_padrao['id'] : null;
    }
    
    try {
        if ($filialId === null) {
            // Se não há filial específica, buscar ingredientes sem filial ou com filial padrão
            $todosIngredientes = $db->fetchAll(
                "SELECT * FROM ingredientes 
                 WHERE tenant_id = ? AND (filial_id IS NULL OR filial_id = (SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1)) AND COALESCE(disponivel, true) = true
                 ORDER BY nome",
                [$tenantId, $tenantId]
            );
        } else {
            // Se há filial específica, buscar ingredientes da filial
            $todosIngredientes = $db->fetchAll(
                "SELECT * FROM ingredientes 
                 WHERE tenant_id = ? AND filial_id = ? AND COALESCE(disponivel, true) = true
                 ORDER BY nome",
                [$tenantId, $filialId]
            );
        }
    } catch (Exception $e) {
        $todosIngredientes = [];
    }
}

// Get categorias
$categorias = [];
if ($tenant && $filial) {
    $categorias = $db->fetchAll(
        "SELECT * FROM categorias WHERE tenant_id = ? AND filial_id = ? ORDER BY nome",
        [$tenant['id'], $filial['id']]
    );
} else {
    // Se não há tenant/filial na sessão, usar valores padrão
    $tenantId = $session->getTenantId() ?? 1;
    $filialId = $session->getFilialId();
    
    if ($filialId === null) {
        // Se não há filial específica, usar filial padrão do tenant
        $filial_padrao = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
        $filialId = $filial_padrao ? $filial_padrao['id'] : null;
    }
    
    if ($filialId === null) {
        // Se não há filial específica, buscar categorias sem filial ou com filial padrão
        $categorias = $db->fetchAll(
            "SELECT * FROM categorias WHERE tenant_id = ? AND (filial_id IS NULL OR filial_id = (SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1)) ORDER BY nome",
            [$tenantId, $tenantId]
        );
    } else {
        // Se há filial específica, buscar categorias da filial
        $categorias = $db->fetchAll(
            "SELECT * FROM categorias WHERE tenant_id = ? AND filial_id = ? ORDER BY nome",
            [$tenantId, $filialId]
        );
    }
}

// Get mesa from URL parameter
$mesaSelecionada = $_GET['mesa'] ?? null;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Novo Pedido - <?php echo $config->get('app.name'); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="assets/css/sidebar.css" rel="stylesheet">
    <link href="assets/css/mobile-pedido.css?v=<?php echo @filemtime(__DIR__ . '/../../assets/css/mobile-pedido.css') ?: time(); ?>" rel="stylesheet">
    <style>
        :root {
            --primary-color: <?php echo $tenant['cor_primaria'] ?? '#007bff'; ?>;
            --primary-light: <?php echo $tenant['cor_primaria'] ?? '#007bff'; ?>20;
        }
        
        body {
            background-color: #f8f9fa;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .sidebar {
            background: linear-gradient(135deg, var(--primary-color), #6c757d);
            min-height: 100vh;
            box-shadow: 2px 0 10px rgba(0,0,0,0.1);
        }
        
        .sidebar .nav-link {
            color: rgba(255,255,255,0.8);
            padding: 0.75rem 1rem;
            border-radius: 0.5rem;
            margin: 0.25rem 0;
            transition: all 0.3s ease;
        }
        
        .sidebar .nav-link:hover,
        .sidebar .nav-link.active {
            color: white;
            background-color: rgba(255,255,255,0.1);
            transform: translateX(5px);
        }
        
        .sidebar .nav-link i {
            width: 20px;
            margin-right: 0.5rem;
        }
        
        .main-content {
            padding: 2rem;
        }
        
        .header {
            background: white;
            border-radius: 15px;
            padding: 1.5rem;
            box-shadow: 0 5px 15px rgba(0,0,0,0.08);
            margin-bottom: 2rem;
        }
        
        .mesa-selector {
            background: white;
            border-radius: 15px;
            padding: 1.5rem;
            box-shadow: 0 5px 15px rgba(0,0,0,0.08);
            margin-bottom: 2rem;
        }
        
        .mesa-card {
            background: white;
            border-radius: 10px;
            padding: 1rem;
            box-shadow: 0 3px 10px rgba(0,0,0,0.1);
            border: 2px solid transparent;
            transition: all 0.3s ease;
            cursor: pointer;
            text-align: center;
        }
        
        .mesa-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 20px rgba(0,0,0,0.15);
        }
        
        .mesa-card.selected {
            border-color: var(--primary-color);
            background: var(--primary-light);
        }
        
        .mesa-card.livre {
            border-color: #28a745;
        }
        
        .mesa-card.ocupada {
            border-color: #dc3545;
            opacity: 0.6;
        }
        
        .produtos-grid {
            background: white;
            border-radius: 15px;
            padding: 1.5rem;
            box-shadow: 0 5px 15px rgba(0,0,0,0.08);
            margin-bottom: 2rem;
        }
        
        .produto-card {
            background: white;
            border-radius: 10px;
            padding: 1rem;
            box-shadow: 0 3px 10px rgba(0,0,0,0.1);
            border: 1px solid #e9ecef;
            transition: all 0.3s ease;
            cursor: pointer;
            height: 100%;
        }
        
        .produto-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 20px rgba(0,0,0,0.15);
            border-color: var(--primary-color);
        }
        
        .produto-imagem {
            width: 100%;
            height: 120px;
            object-fit: cover;
            border-radius: 8px;
            margin-bottom: 0.5rem;
        }
        
        .produto-nome {
            font-weight: 600;
            color: #333;
            margin-bottom: 0.5rem;
        }
        
        .produto-preco {
            font-weight: 700;
            color: var(--primary-color);
            font-size: 1.1rem;
        }
        
        .carrinho {
            background: white;
            border-radius: 15px;
            padding: 1.25rem;
            box-shadow: 0 5px 15px rgba(0,0,0,0.08);
            position: sticky;
            top: 1rem;
            display: flex;
            flex-direction: column;
            max-height: calc(100vh - 2rem);
        }
        
        /* lista rolável: o total e o botão Finalizar ficam sempre visíveis no rodapé */
        #carrinhoItens {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            margin: 0 -0.25rem;
            padding: 0 0.25rem;
        }
        
        .carrinho-detalhes > summary {
            cursor: pointer;
            font-weight: 600;
            list-style: none;
            padding: 0.6rem 0.75rem;
            background: #f4f5f8;
            border-radius: 10px;
        }
        .carrinho-detalhes > summary::-webkit-details-marker { display: none; }
        .carrinho-detalhes > summary::after { content: '\f078'; font-family: 'Font Awesome 5 Free', 'Font Awesome 6 Free'; font-weight: 900; float: right; font-size: .75rem; color: #6c757d; transition: transform .2s; }
        .carrinho-detalhes[open] > summary::after { transform: rotate(180deg); }
        
        .carrinho-rodape {
            flex: none;
            margin-top: 0.75rem;
            padding-top: 0.75rem;
            border-top: 1px solid #e9ecef;
        }
        .carrinho-rodape-total {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            font-size: 1.35rem;
            margin-bottom: 0.5rem;
        }
        #carrinhoTotal[style*="none"] ~ .carrinho-rodape { display: none; }
        
        @media (max-width: 991.98px) {
            .carrinho { position: static; max-height: none; }
            #carrinhoItens { overflow: visible; }
            .carrinho-rodape { position: sticky; bottom: 0; background: #fff; z-index: 5; }
        }
        
        .carrinho-item {
            background: #f8f9fa;
            border-radius: 8px;
            padding: 1rem;
            margin-bottom: 1rem;
            border-left: 4px solid var(--primary-color);
        }
        
        .carrinho-total {
            flex: 0 1 auto;
            min-height: 0;
            max-height: 42vh;
            overflow-y: auto;
            margin-top: 0.75rem;
            text-align: left;
        }
        
        .btn-primary {
            background: var(--primary-color);
            border-color: var(--primary-color);
        }
        
        .btn-primary:hover {
            background: var(--primary-color);
            border-color: var(--primary-color);
            opacity: 0.9;
        }
        
        .search-box {
            position: relative;
            margin-bottom: 1rem;
        }
        
        .search-box input {
            padding-left: 3rem;
        }
        
        .search-box i {
            position: absolute;
            left: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: #6c757d;
        }
        
        .categoria-filter {
            margin-bottom: 1rem;
        }
    </style>
</head>
<body>
    <div class="container-fluid">
        <div class="row">
            <?php include __DIR__ . '/components/sidebar.php'; ?>

            <!-- Main Content -->
            <div class="main-content expanded">
                <div class="content-wrapper">
                <!-- Header -->
                <div class="header">
                    <div class="row align-items-center">
                        <div class="col-md-6">
                            <h2 class="mb-0">
                                <i class="fas fa-<?php echo $editarPedido ? 'edit' : 'plus-circle'; ?> me-2"></i>
                                <?php echo $editarPedido ? 'Editar Pedido #' . $editarPedido['idpedido'] : 'Novo Pedido'; ?>
                            </h2>
                            <p class="text-muted mb-0"><?php echo $editarPedido ? 'Edite o pedido existente' : 'Selecione uma ' . ($modoOperacao === 'comandas' ? 'comanda' : ($modoOperacao === 'ambos' ? 'mesa ou comanda' : 'mesa')) . ' e adicione produtos ao pedido'; ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex justify-content-end gap-2">
                                <a href="<?php echo $router->url('pedidos'); ?>" class="btn btn-outline-secondary">
                                    <i class="fas fa-list me-1"></i>
                                    Ver Pedidos
                                </a>
                                <button class="btn btn-outline-primary" onclick="limparCarrinho()">
                                    <i class="fas fa-trash me-1"></i>
                                    Limpar
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Mesa Selector -->
                    <div class="col-12">
                        <div class="mesa-selector">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="mb-0">
                                    <i class="fas fa-table me-2"></i>
                                    Selecionar <?php echo ($modoOperacao === 'comandas') ? 'Comanda' : (($modoOperacao === 'ambos') ? 'Mesa / Comanda' : 'Mesa'); ?>
                                </h5>
                                <?php if ($modoOperacao === 'comandas' || $modoOperacao === 'ambos'): ?>
                                    <button class="btn btn-sm btn-primary" type="button" onclick="abrirModalVincular()">
                                        <i class="fas fa-plus-circle me-1"></i> Vincular Comanda
                                    </button>
                                <?php endif; ?>
                            </div>
                            <div class="row" id="mesasGrid">
                                <?php if (count($mesas) > 0): ?>
                                    <?php foreach ($mesas as $mesa): ?>
                                        <div class="col-lg-2 col-md-3 col-sm-4 col-6 mb-3">
                                            <?php
                                            // Se for comanda vinculada, não mostramos como "Livre", mas sim "Vinculada" (usando a classe 'ocupada' ou similar para estilo)
                                            $mesaClass = (!empty($mesa['cliente_nome'])) ? 'ocupada' : 'livre';
                                            $mesaStatus = (!empty($mesa['cliente_nome'])) ? 'Vinculada' : 'Livre';
                                            $mesaStatusColor = (!empty($mesa['cliente_nome'])) ? 'text-primary' : 'text-success';
                                            ?>
                                            <div class="mesa-card <?php echo $mesaClass; ?>" 
                                                 data-mesa-id="<?php echo $mesa['id_mesa']; ?>" 
                                                 data-mesa-numero="<?php echo $mesa['id_mesa']; ?>" 
                                                 data-cliente-nome="<?php echo htmlspecialchars($mesa['cliente_nome'] ?? ''); ?>"
                                                 data-cliente-telefone="<?php echo htmlspecialchars($mesa['cliente_telefone'] ?? ''); ?>"
                                                 data-cliente-cpf="<?php echo htmlspecialchars($mesa['cliente_cpf'] ?? ''); ?>"
                                                 onclick="selecionarMesa(this)">
                                                <div class="mesa-numero">
                                                    <i class="fas fa-table me-2"></i>
                                                    <?php echo $mesa['id_mesa']; ?>
                                                </div>
                                                <div class="mesa-status <?php echo $mesaStatusColor; ?>">
                                                    <i class="fas fa-circle me-1"></i>
                                                    <?php echo $mesaStatus; ?>
                                                </div>
                                                <?php if (!empty($mesa['cliente_nome']) && ($modoOperacao === 'comandas' || $modoOperacao === 'ambos')): ?>
                                                <button type="button" class="btn btn-outline-danger btn-sm mt-2 w-100" onclick="event.stopPropagation(); desvincularComanda('<?php echo $mesa['id_mesa']; ?>')">
                                                    <i class="fas fa-unlink"></i> Desvincular
                                                </button>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="col-12 text-center text-muted py-4">
                                        <i class="fas fa-table fa-3x mb-3"></i>
                                        <p>Nenhuma mesa encontrada</p>
                                        <small>Configure as mesas ou comandas nas configurações do sistema</small>
                                    </div>
                                <?php endif; ?>
                                
                                <!-- Delivery Option -->
                                <div class="col-lg-2 col-md-3 col-sm-4 col-6 mb-3">
                                    <div class="mesa-card livre" data-mesa-id="delivery" data-mesa-numero="Delivery" onclick="selecionarMesa(this)">
                                        <div class="mesa-numero">
                                            <i class="fas fa-motorcycle me-2"></i>
                                            Delivery
                                        </div>
                                        <div class="mesa-status text-success">
                                            <i class="fas fa-circle me-1"></i>
                                            Disponível
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Produtos -->
                    <div class="col-lg-8">
                        <div class="produtos-grid">
                            <h5 class="mb-3">
                                <i class="fas fa-box me-2"></i>
                                Produtos
                            </h5>
                            
                            <!-- Search and Filters -->
                            <div class="search-box">
                                <i class="fas fa-search"></i>
                                <input type="text" class="form-control" id="searchProdutos" placeholder="Buscar produtos...">
                            </div>
                            
                            <div class="categoria-filter">
                                <select class="form-select" id="categoriaFilter">
                                    <option value="">Todas as categorias</option>
                                    <?php foreach ($categorias as $categoria): ?>
                                        <option value="<?php echo $categoria['id']; ?>"><?php echo htmlspecialchars($categoria['nome']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <script>
                            // Categorias como "pílulas" (o <select> continua existindo, escondido, e é quem filtra)
                            (function () {
                                var sel = document.getElementById('categoriaFilter');
                                if (!sel || sel.options.length < 2) return;
                                var caixa = document.createElement('div');
                                caixa.className = 'ds-cats';
                                caixa.setAttribute('role', 'tablist');
                                caixa.setAttribute('aria-label', 'Categorias');
                                Array.prototype.forEach.call(sel.options, function (op, i) {
                                    var b = document.createElement('button');
                                    b.type = 'button';
                                    b.className = 'ds-cat' + (i === 0 ? ' ativa' : '');
                                    b.setAttribute('role', 'tab');
                                    b.dataset.valor = op.value;
                                    b.textContent = i === 0 ? 'Todos' : op.text;
                                    b.addEventListener('click', function () {
                                        sel.value = op.value;
                                        sel.dispatchEvent(new Event('change', { bubbles: true }));
                                        caixa.querySelectorAll('.ds-cat').forEach(function (x) { x.classList.toggle('ativa', x === b); });
                                    });
                                    caixa.appendChild(b);
                                });
                                sel.closest('.categoria-filter').classList.add('ds-oculto');
                                sel.closest('.categoria-filter').before(caixa);
                            })();
                            </script>

                            <div class="row" id="produtosGrid">
                                <?php 
                                // Proteção extra: garantir que não renderize produtos duplicados
                                $idsRenderizados = [];
                                foreach ($produtos as $produto): 
                                    $produtoId = (int)$produto['id'];
                                    
                                    // Se já foi renderizado, pular
                                    if (in_array($produtoId, $idsRenderizados, true)) {
                                        continue;
                                    }
                                    $idsRenderizados[] = $produtoId;
                                ?>
                                    <div class="col-lg-3 col-md-4 col-sm-6 mb-3 produto-item" 
                                         data-produto-id="<?php echo $produtoId; ?>"
                                         data-categoria="<?php echo $produto['categoria_id']; ?>" 
                                         data-nome="<?php echo strtolower($produto['nome']); ?>">
                                        <div class="produto-card" onclick="adicionarProduto(<?php echo $produto['id']; ?>)">
                                            <?php if ($produto['imagem']): ?>
                                                <img src="<?php echo htmlspecialchars($produto['imagem']); ?>" class="produto-imagem" alt="<?php echo htmlspecialchars($produto['nome']); ?>" loading="lazy" decoding="async">
                                            <?php else: ?>
                                                <div class="produto-imagem produto-arte">
                                                    <img src="<?php echo \System\ArteHelper::paraProduto($produto['nome'], $produto['categoria_nome'] ?? ''); ?>" alt="" loading="lazy">
                                                </div>
                                            <?php endif; ?>
                                            
                                            <div class="produto-nome"><?php echo htmlspecialchars($produto['nome']); ?></div>
                                            <div class="produto-preco">
                                                <?php 
                                                $emPromocao = !empty($produto['em_promocao']) && !empty($produto['preco_promocional']) && $produto['preco_promocional'] > 0;
                                                $precoExibir = $emPromocao ? $produto['preco_promocional'] : $produto['preco_normal'];
                                                ?>
                                                <?php if ($emPromocao): ?>
                                                    <span class="text-decoration-line-through text-muted small me-2">
                                                        R$ <?php echo number_format($produto['preco_normal'], 2, ',', '.'); ?>
                                                    </span>
                                                    <span class="text-danger fw-bold">
                                                        R$ <?php echo number_format($precoExibir, 2, ',', '.'); ?>
                                                    </span>
                                                    <span class="badge bg-danger ms-2">PROMOÇÃO</span>
                                                <?php else: ?>
                                                    R$ <?php echo number_format($precoExibir, 2, ',', '.'); ?>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($produto['categoria_nome']): ?>
                                                <div class="text-muted small produto-categoria"><?php echo htmlspecialchars($produto['categoria_nome']); ?></div>
                                            <?php endif; ?>
                                            
                                            <div class="produto-botoes mt-2" onclick="event.stopPropagation();">
                                                <button class="btn btn-outline-primary btn-sm w-100" onclick="personalizarProduto(<?php echo $produto['id']; ?>)">
                                                    <i class="fas fa-cog me-1"></i> Personalizar
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Carrinho -->
                    <div class="col-lg-4">
                        <div class="carrinho">
                            <h5 class="mb-3">
                                <i class="fas fa-shopping-cart me-2"></i>
                                Carrinho
                            </h5>
                            
                            <div id="carrinhoItens">
                                <div class="text-center text-muted py-4">
                                    <i class="fas fa-shopping-cart fa-3x mb-3"></i>
                                    <p>Carrinho vazio</p>
                                    <small>Selecione uma mesa e adicione produtos</small>
                                </div>
                            </div>
                            
                            <div class="carrinho-total" id="carrinhoTotal" style="display: none;">
                              <details class="carrinho-detalhes" id="carrinhoDetalhes">
                                <summary><i class="fas fa-user me-2"></i>Cliente e observações <span class="text-muted small">(opcional)</span></summary>
                                <!-- Customer Information Section -->
                                <div class="mb-3 mt-3">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="clienteNome" class="form-label">Nome do Cliente</label>
                                                <input type="text" class="form-control" id="clienteNome" placeholder="Digite o nome para buscar o cliente" autocomplete="off" data-cliente-ac data-ac-telefone="#clienteTelefone" data-ac-email="#clienteEmail" data-ac-cpf="#clienteCpf">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="clienteTelefone" class="form-label">Telefone</label>
                                                <div class="input-group">
                                                    <input type="text" class="form-control" id="clienteTelefone" placeholder="(11) 99999-9999">
                                                    <button class="btn btn-outline-secondary" type="button" onclick="buscarClientePorTelefone()">
                                                        <i class="fas fa-search"></i>
                                                    </button>
                                                </div>
                                                <small class="text-muted">Digite o nome (busca na hora) ou o telefone e clique em buscar</small>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="clienteEmail" class="form-label">Email</label>
                                                <input type="email" class="form-control" id="clienteEmail" placeholder="email@exemplo.com">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label for="clienteCpf" class="form-label">CPF</label>
                                                <input type="text" class="form-control" id="clienteCpf" placeholder="000.000.000-00">
                                            </div>
                                        </div>
                                    </div>
                                    <div id="clienteEncontrado" class="alert alert-success" style="display: none;">
                                        <i class="fas fa-check-circle me-2"></i>
                                        <span id="clienteEncontradoTexto">Cliente encontrado e carregado!</span>
                                    </div>
                                </div>
                                
                                <div class="mb-3">
                                    <label for="observacaoPedido" class="form-label">Observação do Pedido</label>
                                    <textarea class="form-control" id="observacaoPedido" rows="2" placeholder="Observações especiais para o pedido..."></textarea>
                                </div>
                              </details>
                            </div>
                            <div class="carrinho-rodape">
                                <div class="carrinho-rodape-total">
                                    <span>Total</span>
                                    <strong>R$ <span id="totalValor">0,00</span></strong>
                                </div>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" id="imprimirPedido" <?php echo $editarPedido ? '' : 'checked'; ?>>
                                    <label class="form-check-label" for="imprimirPedido">
                                        <i class="fas fa-print me-1"></i>
                                        Imprimir cupom fiscal
                                    </label>
                                </div>
                                <button class="btn btn-primary btn-lg w-100" onclick="finalizarPedido()">
                                    <i class="fas fa-<?php echo $editarPedido ? 'save' : 'check'; ?> me-2"></i>
                                    <?php echo $editarPedido ? 'Salvar Pedido' : 'Finalizar Pedido'; ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Produto -->
    <div class="modal fade" id="modalProduto" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-box me-2"></i>
                        <span id="produtoNome"></span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <img id="produtoImagem" src="" class="img-fluid rounded" alt="">
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Quantidade</label>
                                <input type="number" class="form-control" id="produtoQuantidade" value="1" min="1">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Tamanho</label>
                                <select class="form-select" id="produtoTamanho">
                                    <option value="normal">Normal</option>
                                    <option value="mini">Mini</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Observação</label>
                                <textarea class="form-control" id="produtoObservacao" rows="3" placeholder="Ex: Sem cebola, bem assado..."></textarea>
                            </div>
                            <div class="h5 text-primary">
                                Preço: R$ <span id="produtoPreco">0,00</span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-primary" onclick="adicionarAoCarrinho()">
                        <i class="fas fa-plus me-2"></i>
                        Adicionar ao Carrinho
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal de Ingredientes -->
    <div class="modal fade" id="modalIngredientes" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-hamburger me-2"></i>
                        <span id="modalIngredientesTitulo">Personalizar Lanche</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <h6>Ingredientes Disponíveis</h6>
                            <div id="ingredientesDisponiveis" class="d-flex flex-wrap gap-2">
                                <!-- Ingredientes serão carregados aqui -->
                            </div>
                        </div>
                        <div class="col-md-6">
                            <h6>Ingredientes Selecionados</h6>
                            <div id="ingredientesSelecionados" class="d-flex flex-wrap gap-2">
                                <!-- Ingredientes selecionados aparecerão aqui -->
                            </div>
                        </div>
                    </div>
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="tamanhoItem" class="form-label">Tamanho</label>
                                <select class="form-select" id="tamanhoItem">
                                    <option value="normal">Normal</option>
                                    <option value="mini">Mini</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="quantidadeItem" class="form-label">Quantidade</label>
                                <input type="number" class="form-control" id="quantidadeItem" value="1" min="1">
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-12">
                            <div class="mb-3">
                                <label for="observacaoItem" class="form-label">Observação do Item</label>
                                <textarea class="form-control" id="observacaoItem" rows="2" placeholder="Observações especiais para este item..."></textarea>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-primary" onclick="confirmarIngredientes()">
                        <i class="fas fa-check me-2"></i>
                        Adicionar ao Carrinho
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="assets/js/cupom-pedido.js"></script>
    <script>
        // Dados do estabelecimento
        const estabelecimento = {
            nome: <?php echo json_encode($filial['nome'] ?? 'Meu estabelecimento'); ?>,
            endereco: <?php echo json_encode($filial['endereco'] ?? ''); ?>,
            telefone: <?php echo json_encode($filial['telefone'] ?? ''); ?>,
            email: <?php echo json_encode($filial['email'] ?? ''); ?>,
            cnpj: <?php echo json_encode($filial['cnpj'] ?? ''); ?>
        };
        
        let mesaSelecionada = null;
        let carrinho = [];
        let produtoAtual = null;

        // Mesa selection
        function selecionarMesa(element) {
            // Remove previous selection
            document.querySelectorAll('.mesa-card').forEach(card => {
                card.classList.remove('selected');
            });
            
            // Add selection to clicked card
            element.classList.add('selected');
            
            mesaSelecionada = {
                id: element.dataset.mesaId,
                numero: element.dataset.mesaNumero
            };
            
            // Auto-fill client data if mesa is linked
            if (element.dataset.clienteNome) {
                document.getElementById('clienteNome').value = element.dataset.clienteNome;
            } else {
                document.getElementById('clienteNome').value = '';
            }
            
            if (element.dataset.clienteTelefone) {
                document.getElementById('clienteTelefone').value = element.dataset.clienteTelefone;
            } else {
                document.getElementById('clienteTelefone').value = '';
            }
            
            if (element.dataset.clienteCpf && document.getElementById('clienteCpf')) {
                document.getElementById('clienteCpf').value = element.dataset.clienteCpf;
            } else if (document.getElementById('clienteCpf')) {
                document.getElementById('clienteCpf').value = '';
            }
            
            console.log('Mesa selecionada:', mesaSelecionada);
        }

        // Product search and filter
        document.getElementById('searchProdutos').addEventListener('input', function() {
            const searchTerm = this.value.toLowerCase();
            filterProdutos();
        });

        document.getElementById('categoriaFilter').addEventListener('change', function() {
            filterProdutos();
        });

        function filterProdutos() {
            const searchTerm = document.getElementById('searchProdutos').value.toLowerCase();
            const categoriaId = document.getElementById('categoriaFilter').value;
            
            document.querySelectorAll('.produto-item').forEach(item => {
                const nome = item.dataset.nome;
                const categoria = item.dataset.categoria;
                
                const matchSearch = nome.includes(searchTerm);
                const matchCategoria = !categoriaId || categoria === categoriaId;
                
                if (matchSearch && matchCategoria) {
                    item.style.display = 'block';
                } else {
                    item.style.display = 'none';
                }
            });
        }


        // Busca JSON com 1 nova tentativa (rede/servidor reiniciando) e erros que explicam o motivo
        async function buscarJson(url, opcoes, planoB) {
            let ultimo;
            for (let tentativa = 0; tentativa < 2; tentativa++) {
                try {
                    const resp = await fetch(url, opcoes);
                    const texto = await resp.text();
                    try {
                        return JSON.parse(texto);
                    } catch (e) {
                        const erro = new Error('resposta-invalida');
                        erro.tipo = resp.ok ? 'invalida' : 'servidor';
                        erro.status = resp.status;
                        throw erro;
                    }
                } catch (e) {
                    ultimo = e;
                    if (tentativa === 0) await new Promise(r => setTimeout(r, 800));
                }
            }
            // sem internet / servidor fora: usa os dados do produto que já estão nesta tela
            if (typeof planoB === 'function') {
                try {
                    const local = planoB();
                    if (local) { console.warn('Usando dados do produto guardados na tela (sem conexão com o servidor)'); return local; }
                } catch (e) {}
            }
            throw ultimo;
        }

        function dadosProdutoLocal(id) {
            const p = (window.produtosData || []).find(x => String(x.id) === String(id));
            if (!p) return null;
            return { success: true, produto: p, ingredientes: p.ingredientes || [], todos_ingredientes: window.todosIngredientes || [], offline: true };
        }

        function mensagemErroCarregar(e) {
            if (e && e.tipo === 'servidor') return 'Servidor indisponível no momento (código ' + e.status + '). Tente novamente em instantes.';
            if (e && e.tipo === 'invalida') return 'Resposta inesperada do servidor. Sua sessão pode ter expirado: recarregue a página.';
            return 'Sem conexão com o servidor. Verifique a internet e tente novamente.';
        }

        function adicionarProduto(produtoId) {
            if (!mesaSelecionada) {
                Swal.fire('Atenção', 'Selecione uma mesa primeiro!', 'warning');
                return;
            }
            
            // Buscar dados do produto via AJAX
            buscarJson('index.php?action=produtos&buscar_produto=1&produto_id=' + produtoId, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            }, () => dadosProdutoLocal(produtoId))
            .then(data => {
                if (data.success) {
                    // Verificar se está em promoção
                    const emPromocao = data.produto.em_promocao && data.produto.preco_promocional && parseFloat(data.produto.preco_promocional) > 0;
                    const precoBase = emPromocao ? parseFloat(data.produto.preco_promocional) : parseFloat(data.produto.preco_normal);
                    
                    const produto = {
                        id: data.produto.id,
                        nome: data.produto.nome,
                        preco: precoBase,
                        preco_normal: parseFloat(data.produto.preco_normal),
                        preco_promocional: data.produto.preco_promocional ? parseFloat(data.produto.preco_promocional) : null,
                        em_promocao: emPromocao,
                        quantidade: 1,
                        tamanho: 'normal',
                        observacao: '',
                        ingredientes: []
                    };
                    
                    // Adicionar diretamente ao carrinho (sem personalização)
                    adicionarAoCarrinhoComProduto(produto);
                } else {
                    Swal.fire('Erro', data.message, 'error');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire('Erro', mensagemErroCarregar(error), 'error');
            });
        }

        function personalizarProduto(produtoId) {
            if (!mesaSelecionada) {
                Swal.fire('Atenção', 'Selecione uma mesa primeiro!', 'warning');
                return;
            }
            
            // Buscar dados do produto via AJAX
            buscarJson('mvc/ajax/produtos_fix.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: 'action=buscar_produto&contexto=pedido&produto_id=' + produtoId
            }, () => dadosProdutoLocal(produtoId))
            .then(data => {
                console.log('Dados do produto:', data);
                if (data.success) {
                    // Verificar se está em promoção
                    const emPromocao = data.produto.em_promocao && data.produto.preco_promocional && parseFloat(data.produto.preco_promocional) > 0;
                    const precoBase = emPromocao ? parseFloat(data.produto.preco_promocional) : parseFloat(data.produto.preco_normal);
                    
                    const produto = {
                        id: data.produto.id,
                        nome: data.produto.nome,
                        preco: precoBase,
                        preco_normal: parseFloat(data.produto.preco_normal),
                        preco_promocional: data.produto.preco_promocional ? parseFloat(data.produto.preco_promocional) : null,
                        preco_mini: parseFloat(data.produto.preco_mini || 0),
                        em_promocao: emPromocao,
                        quantidade: 1,
                        tamanho: 'normal',
                        observacao: '',
                        ingredientes: []
                    };
                    
                    // Abrir modal de ingredientes
                    abrirModalIngredientes(produto, data.ingredientes || [], data.todos_ingredientes || []);
                } else {
                    Swal.fire('Erro', data.message, 'error');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire('Erro', mensagemErroCarregar(error), 'error');
            });
        }

        // Variáveis para o modal de ingredientes
        let ingredientesDisponiveis = [];
        let ingredientesSelecionados = [];

        function abrirModalIngredientes(produto, ingredientes, todosIngredientes) {
            produtoAtual = produto;
            ingredientesDisponiveis = todosIngredientes || [];
            ingredientesSelecionados = ingredientes || [];
            
            // Salvar ingredientes originais para comparação
            produtoAtual.ingredientes_originais = [...ingredientes];

            // Atualizar título do modal
            document.getElementById('modalIngredientesTitulo').textContent = `Personalizar ${produto.nome}`;
            
            // Preencher campos de tamanho e quantidade
            document.getElementById('tamanhoItem').value = produto.tamanho;
            document.getElementById('quantidadeItem').value = produto.quantidade;
            
            // Adicionar event listener para mudança de tamanho
            document.getElementById('tamanhoItem').addEventListener('change', function() {
                produtoAtual.tamanho = this.value;
                atualizarPrecoProduto();
            });
            
            // Adicionar event listener para mudança de quantidade
            document.getElementById('quantidadeItem').addEventListener('change', function() {
                produtoAtual.quantidade = parseInt(this.value);
                atualizarPrecoProduto();
            });
            
            // Carregar ingredientes disponíveis
            carregarIngredientesDisponiveis();
            
            // Carregar ingredientes selecionados (que já compõem o lanche)
            atualizarIngredientesSelecionados();
            
            // Limpar observação
            document.getElementById('observacaoItem').value = '';
            
            // Abrir modal
            new bootstrap.Modal(document.getElementById('modalIngredientes')).show();
        }

        function atualizarPrecoProduto() {
            if (!produtoAtual) return;
            
            let precoBase = 0;
            if (produtoAtual.tamanho === 'mini' && produtoAtual.preco_mini > 0) {
                precoBase = produtoAtual.preco_mini;
            } else {
                // Usar preço promocional se estiver em promoção, senão usar preço normal
                precoBase = (produtoAtual.em_promocao && produtoAtual.preco_promocional) ? produtoAtual.preco_promocional : produtoAtual.preco_normal;
            }
            
            // Atualizar preço do produto
            produtoAtual.preco = precoBase;
        }

        function carregarIngredientesDisponiveis() {
            const container = document.getElementById('ingredientesDisponiveis');
            container.innerHTML = '';
            
            // Filtrar ingredientes que não estão selecionados
            const ingredientesNaoSelecionados = ingredientesDisponiveis.filter(ingrediente => 
                !ingredientesSelecionados.some(selecionado => selecionado.id === ingrediente.id)
            );
            
            ingredientesNaoSelecionados.forEach(ingrediente => {
                const tag = document.createElement('span');
                tag.className = 'badge bg-light text-dark border cursor-pointer';
                tag.style.cursor = 'pointer';
                tag.innerHTML = `
                    ${ingrediente.nome} (R$ ${parseFloat(ingrediente.preco_adicional).toFixed(2).replace('.', ',')})
                    <i class="fas fa-plus ms-1"></i>
                `;
                tag.onclick = () => adicionarIngrediente(ingrediente.id);
                container.appendChild(tag);
            });
        }

        function adicionarIngrediente(ingredienteId) {
            const ingrediente = ingredientesDisponiveis.find(i => i.id == ingredienteId);
            if (ingrediente) {
                ingredientesSelecionados.push(ingrediente);
                atualizarIngredientesSelecionados();
            }
        }

        function removerIngrediente(ingredienteId) {
            ingredientesSelecionados = ingredientesSelecionados.filter(i => i.id != ingredienteId);
            atualizarIngredientesSelecionados();
        }

        function atualizarIngredientesSelecionados() {
            const container = document.getElementById('ingredientesSelecionados');
            container.innerHTML = '';
            
            ingredientesSelecionados.forEach(ingrediente => {
                const tag = document.createElement('span');
                tag.className = 'badge bg-primary me-2 mb-2 d-inline-flex align-items-center';
                tag.innerHTML = `
                    ${ingrediente.nome} (R$ ${parseFloat(ingrediente.preco_adicional).toFixed(2).replace('.', ',')})
                    <button type="button" class="btn-close btn-close-white ms-2" onclick="removerIngrediente(${ingrediente.id})" style="font-size: 0.7em;"></button>
                `;
                container.appendChild(tag);
            });
        }

        function confirmarIngredientes() {
            if (produtoAtual) {
                // Obter ingredientes originais do produto
                const ingredientesOriginais = produtoAtual.ingredientes_originais || [];
                
                // Calcular ingredientes adicionados (que não estavam no produto original)
                const ingredientesAdicionados = ingredientesSelecionados.filter(ing => 
                    !ingredientesOriginais.some(orig => orig.id === ing.id)
                );
                
                // Calcular ingredientes removidos (que estavam no produto original mas não estão selecionados)
                const ingredientesRemovidos = ingredientesOriginais.filter(orig => 
                    !ingredientesSelecionados.some(sel => sel.id === orig.id)
                );
                
                // Salvar apenas os ingredientes modificados
                produtoAtual.ingredientes_adicionados = ingredientesAdicionados;
                produtoAtual.ingredientes_removidos = ingredientesRemovidos;
                produtoAtual.observacao = document.getElementById('observacaoItem').value;
                
                // Atualizar tamanho e quantidade
                produtoAtual.tamanho = document.getElementById('tamanhoItem').value;
                produtoAtual.quantidade = parseInt(document.getElementById('quantidadeItem').value);
                
                // Atualizar preço baseado no tamanho selecionado
                if (produtoAtual.tamanho === 'mini' && produtoAtual.preco_mini > 0) {
                    produtoAtual.preco = produtoAtual.preco_mini;
                } else {
                    // Usar preço promocional se estiver em promoção, senão usar preço normal
                    produtoAtual.preco = (produtoAtual.em_promocao && produtoAtual.preco_promocional) ? produtoAtual.preco_promocional : produtoAtual.preco_normal;
                }
                
                // Calcular preço total (produto base + apenas ingredientes adicionados)
                // IMPORTANTE: Ingredientes removidos NÃO reduzem o preço do produto
                let precoTotal = produtoAtual.preco;
                ingredientesAdicionados.forEach(ingrediente => {
                    precoTotal += parseFloat(ingrediente.preco_adicional);
                });
                // Ingredientes removidos não alteram o preço - o produto mantém seu valor original
                produtoAtual.preco = precoTotal;
                
                // Adicionar ao carrinho
                adicionarAoCarrinhoComProduto(produtoAtual);
                
                // Fechar modal
                bootstrap.Modal.getInstance(document.getElementById('modalIngredientes')).hide();
            }
        }


        function adicionarAoCarrinhoComProduto(produto) {
            console.log('Adicionando produto ao carrinho:', produto);
            console.log('Carrinho antes:', carrinho);
            
            // Verificar se é um produto personalizado (tem ingredientes modificados)
            const temIngredientesModificados = (produto.ingredientes_adicionados && produto.ingredientes_adicionados.length > 0) || 
                                             (produto.ingredientes_removidos && produto.ingredientes_removidos.length > 0);
            
            if (temIngredientesModificados) {
                // Produto personalizado - sempre adicionar como novo item
                carrinho.push(produto);
                console.log('Produto personalizado adicionado como novo item');
            } else {
                // Produto normal - verificar se já existe
                const existingIndex = carrinho.findIndex(item => 
                    item.id === produto.id && 
                    item.tamanho === produto.tamanho &&
                    (!item.ingredientes_adicionados || item.ingredientes_adicionados.length === 0) &&
                    (!item.ingredientes_removidos || item.ingredientes_removidos.length === 0)
                );
                
                if (existingIndex >= 0) {
                    carrinho[existingIndex].quantidade += produto.quantidade;
                    console.log('Produto normal existente, quantidade atualizada:', carrinho[existingIndex]);
                } else {
                    carrinho.push(produto);
                    console.log('Novo produto normal adicionado ao carrinho');
                }
            }
            
            console.log('Carrinho depois:', carrinho);
            atualizarCarrinho();
        }

        function atualizarCarrinho() {
            console.log('Atualizando carrinho, itens:', carrinho);
            const carrinhoItens = document.getElementById('carrinhoItens');
            const carrinhoTotal = document.getElementById('carrinhoTotal');
            const totalValor = document.getElementById('totalValor');
            
            if (carrinho.length === 0) {
                carrinhoItens.innerHTML = `
                    <div class="text-center text-muted py-4">
                        <i class="fas fa-shopping-cart fa-3x mb-3"></i>
                        <p>Carrinho vazio</p>
                        <small>Selecione uma mesa e adicione produtos</small>
                    </div>
                `;
                carrinhoTotal.style.display = 'none';
                return;
            }
            
            let html = '';
            let total = 0;
            
            carrinho.forEach((item, index) => {
                const subtotal = item.preco * item.quantidade;
                total += subtotal;
                
                // Calcular preço base do produto (sem ingredientes)
                let precoBase = item.preco;
                if (item.ingredientes && item.ingredientes.length > 0) {
                    precoBase = item.preco - item.ingredientes.reduce((sum, ing) => sum + parseFloat(ing.preco_adicional), 0);
                }
                
                html += `
                    <div class="carrinho-item">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="fw-bold">${item.nome}</div>
                                <div class="text-muted small">${item.tamanho} - R$ ${precoBase.toFixed(2).replace('.', ',')}</div>
                                ${(item.ingredientes_adicionados && item.ingredientes_adicionados.length > 0) || (item.ingredientes_removidos && item.ingredientes_removidos.length > 0) ? `
                                    <div class="mt-1">
                                        <small class="text-muted">Modificações:</small>
                                        <div class="d-flex flex-wrap gap-1 mt-1">
                                            ${item.ingredientes_adicionados && item.ingredientes_adicionados.length > 0 ? item.ingredientes_adicionados.map(ing => {
                                                const nome = typeof ing === 'string' ? ing : (ing.nome || 'Ingrediente');
                                                const preco = typeof ing === 'object' && ing.preco_adicional ? parseFloat(ing.preco_adicional).toFixed(2).replace('.', ',') : '0,00';
                                                return `<span class="badge bg-success" style="font-size: 0.7em;">+${nome} (+R$ ${preco})</span>`;
                                            }).join('') : ''}
                                            ${item.ingredientes_removidos && item.ingredientes_removidos.length > 0 ? item.ingredientes_removidos.map(ing => {
                                                const nome = typeof ing === 'string' ? ing : (ing.nome || 'Ingrediente');
                                                const preco = typeof ing === 'object' && ing.preco_adicional ? parseFloat(ing.preco_adicional).toFixed(2).replace('.', ',') : '0,00';
                                                return `<span class="badge bg-danger" style="font-size: 0.7em;">-${nome} (-R$ ${preco})</span>`;
                                            }).join('') : ''}
                                        </div>
                                    </div>
                                ` : ''}
                                ${item.observacao ? `<div class="text-muted small mt-1"><strong>Obs:</strong> ${item.observacao}</div>` : ''}
                            </div>
                            <button class="btn btn-sm btn-outline-danger" onclick="removerDoCarrinho(${index})">
                                <i class="fas fa-trash"></i>
                            </button>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-2">
                            <div class="input-group input-group-sm" style="width: 120px;">
                                <button class="btn btn-outline-secondary" onclick="alterarQuantidade(${index}, -1)">-</button>
                                <input type="number" class="form-control text-center" value="${item.quantidade}" min="1" onchange="alterarQuantidade(${index}, 0, this.value)">
                                <button class="btn btn-outline-secondary" onclick="alterarQuantidade(${index}, 1)">+</button>
                            </div>
                            <div class="fw-bold">R$ ${subtotal.toFixed(2).replace('.', ',')}</div>
                        </div>
                    </div>
                `;
            });
            
            carrinhoItens.innerHTML = html;
            totalValor.textContent = total.toFixed(2).replace('.', ',');
            carrinhoTotal.style.display = 'block';
        }

        function alterarQuantidade(index, delta, newValue = null) {
            if (newValue !== null) {
                carrinho[index].quantidade = parseInt(newValue);
            } else {
                carrinho[index].quantidade += delta;
            }
            
            if (carrinho[index].quantidade <= 0) {
                carrinho.splice(index, 1);
            }
            
            atualizarCarrinho();
        }

        function removerDoCarrinho(index) {
            carrinho.splice(index, 1);
            atualizarCarrinho();
        }

        function limparCarrinho() {
            Swal.fire({
                title: 'Limpar Carrinho',
                text: 'Deseja realmente limpar todos os itens do carrinho?',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Sim, limpar',
                cancelButtonText: 'Cancelar'
            }).then((result) => {
                if (result.isConfirmed) {
                    carrinho = [];
                    atualizarCarrinho();
                }
            });
        }

        function gerarCupomFiscal(pedidoData) {
            const agora = new Date();
            const dataHora = agora.toLocaleString('pt-BR');
            
            let html = `
                <!DOCTYPE html>
                <html>
                <head>
                    <meta charset="UTF-8">
                    <title>Cupom Fiscal - Pedido #${pedidoData.id}</title>
                    <style>
                        body { 
                            font-family: 'Courier New', monospace; 
                            font-size: 16px; 
                            margin: 0; 
                            padding: 15px; 
                            line-height: 1.4;
                        }
                        .header { 
                            text-align: center; 
                            border-bottom: 2px solid #000; 
                            padding-bottom: 15px; 
                            margin-bottom: 15px; 
                        }
                        .empresa { 
                            font-weight: bold; 
                            font-size: 20px; 
                            margin-bottom: 5px;
                        }
                        .endereco { 
                            font-size: 14px; 
                            margin-bottom: 10px;
                        }
                        .pedido-info { 
                            margin: 15px 0; 
                            font-size: 16px;
                            font-weight: bold;
                        }
                        .item { 
                            margin: 8px 0; 
                            padding: 5px 0;
                            border-bottom: 1px dotted #ccc;
                        }
                        .item-nome { 
                            font-weight: bold; 
                            font-size: 18px; 
                            color: #000;
                        }
                        .item-detalhes { 
                            font-size: 16px; 
                            margin-left: 15px; 
                            margin-top: 5px;
                        }
                        .modificacoes { 
                            margin-left: 25px; 
                            font-size: 15px; 
                            margin-top: 8px;
                        }
                        .adicionado { 
                            color: #006400; 
                            font-weight: bold;
                        }
                        .removido { 
                            color: #DC143C; 
                            font-weight: bold;
                        }
                        .total { 
                            border-top: 2px solid #000; 
                            padding-top: 15px; 
                            margin-top: 20px; 
                            font-weight: bold; 
                            font-size: 20px;
                            text-align: center;
                        }
                        .footer { 
                            text-align: center; 
                            margin-top: 25px; 
                            font-size: 14px; 
                            font-weight: bold;
                        }
                        .observacao {
                            margin-top: 15px;
                            padding: 10px;
                            background-color: #f0f0f0;
                            border: 1px solid #000;
                            font-size: 16px;
                            font-weight: bold;
                        }
                        @media print { 
                            body { 
                                margin: 0; 
                                padding: 10px;
                                font-size: 14px;
                            }
                            .item-nome { font-size: 16px; }
                            .total { font-size: 18px; }
                        }
                    </style>
                </head>
                <body>
                    <div class="header">
                        <div class="empresa">${estabelecimento.nome.toUpperCase()}</div>
                        ${estabelecimento.endereco ? `<div class="endereco">${estabelecimento.endereco}</div>` : ''}
                        ${estabelecimento.telefone ? `<div class="endereco">Tel: ${estabelecimento.telefone}</div>` : ''}
                    </div>
                    
                    <div class="pedido-info">
                        <strong>PEDIDO #${pedidoData.id}</strong><br>
                        Data/Hora: ${dataHora}<br>
                        ${pedidoData.tipo === 'mesa' ? `Mesa: ${pedidoData.mesa}` : 'DELIVERY'}<br>
                        ${pedidoData.cliente ? `Cliente: ${pedidoData.cliente}` : ''}
                        ${pedidoData.telefone ? `<br>Telefone: ${pedidoData.telefone}` : ''}
                        ${pedidoData.endereco ? `<br>Endereço: ${pedidoData.endereco}` : ''}
                        ${pedidoData.atendente ? `<br>Atendente: ${pedidoData.atendente}` : ''}
                        ${pedidoData.telefone_atendente ? `<br>Tel. Atendente: ${pedidoData.telefone_atendente}` : ''}
                        ${pedidoData.estabelecimento ? `<br>Estabelecimento: ${pedidoData.estabelecimento}` : ''}
                    </div>
                    
                    <div class="itens">
                        <strong>ITENS DO PEDIDO:</strong><br>
            `;
            
            pedidoData.itens.forEach(item => {
                html += `
                    <div class="item">
                        <div class="item-nome">${item.quantidade}x ${item.nome}</div>
                        <div class="item-detalhes">${item.tamanho} - R$ ${item.preco.toFixed(2).replace('.', ',')}</div>
                `;
                
                // Ingredientes podem vir como objeto {nome, preco_adicional} (pedido novo) ou só o nome (pedido reaberto para edição)
                const nomeIng = (ing) => (typeof ing === 'string' ? ing : (ing && ing.nome)) || 'Ingrediente';
                const valorIng = (ing, sinal) => {
                    const v = (ing && typeof ing === 'object') ? parseFloat(ing.preco_adicional) : NaN;
                    return v > 0 ? ` (${sinal}R$ ${v.toFixed(2).replace('.', ',')})` : '';
                };

                if (item.ingredientes_adicionados && item.ingredientes_adicionados.length > 0) {
                    html += `<div class="modificacoes">`;
                    item.ingredientes_adicionados.forEach(ing => {
                        html += `<div class="adicionado">+ ${nomeIng(ing)}${valorIng(ing, '+')}</div>`;
                    });
                    html += `</div>`;
                }
                
                if (item.ingredientes_removidos && item.ingredientes_removidos.length > 0) {
                    html += `<div class="modificacoes">`;
                    item.ingredientes_removidos.forEach(ing => {
                        html += `<div class="removido">- ${nomeIng(ing)}${valorIng(ing, '-')}</div>`;
                    });
                    html += `</div>`;
                }
                
                if (item.observacao) {
                    html += `<div class="item-detalhes">Obs: ${item.observacao}</div>`;
                }
                
                html += `</div>`;
            });
            
            html += `
                    </div>
                    
                    <div class="total">
                        <strong>TOTAL: R$ ${pedidoData.valor_total.toFixed(2).replace('.', ',')}</strong>
                    </div>
                    
                    ${pedidoData.observacao ? `<div class="observacao"><strong>OBSERVAÇÃO:</strong> ${pedidoData.observacao}</div>` : ''}
                    
                    <div class="footer">
                        Obrigado pela preferência!<br>
                        Volte sempre!
                    </div>
                </body>
                </html>
            `;
            
            return html;
        }

        function imprimirCupom(pedidoData) {
            console.log('=== FUNÇÃO IMPRIMIRCUPOM CHAMADA ===');
            console.log('Dados do pedido recebidos:', pedidoData);
            console.log('=====================================');
            
            try {
                const cupomHtml = gerarCupomFiscal(pedidoData);
                console.log('HTML do cupom gerado:', cupomHtml.substring(0, 200) + '...');
                
                const janelaImpressao = window.open('', '_blank', 'width=400,height=600,scrollbars=yes,resizable=yes');
                console.log('Janela de impressão criada:', janelaImpressao);
                
                if (!janelaImpressao) {
                    console.error('Erro: Não foi possível abrir janela de impressão');
                    alert('Erro: Não foi possível abrir janela de impressão. Verifique se o popup está bloqueado.');
                    return;
                }
                
                janelaImpressao.document.write(cupomHtml);
                janelaImpressao.document.close();
                
                // Aguardar carregamento e imprimir automaticamente
                janelaImpressao.addEventListener('load', function() {
                    console.log('Janela de impressão carregada');
                    setTimeout(() => {
                        try {
                            janelaImpressao.focus();
                            janelaImpressao.print();
                            console.log('Comando de impressão enviado');
                            
                            // Fechar janela após um tempo
                            setTimeout(() => {
                                janelaImpressao.close();
                            }, 3000);
                        } catch (error) {
                            console.error('Erro ao imprimir:', error);
                            alert('Erro ao imprimir. Verifique se há uma impressora configurada.');
                        }
                    }, 500);
                });
                
                // Fallback caso o evento load não funcione
                setTimeout(() => {
                    if (!janelaImpressao.closed) {
                        try {
                            janelaImpressao.focus();
                            janelaImpressao.print();
                            console.log('Comando de impressão enviado (fallback)');
                            
                            setTimeout(() => {
                                janelaImpressao.close();
                            }, 3000);
                        } catch (error) {
                            console.error('Erro ao imprimir (fallback):', error);
                            janelaImpressao.close();
                        }
                    }
                }, 1500);
                
            } catch (error) {
                console.error('Erro na função imprimirCupom:', error);
                alert('Erro ao gerar cupom fiscal: ' + error.message);
            }
        }
        
        // Search client by phone
        function buscarClientePorTelefone() {
            const telefone = document.getElementById('clienteTelefone').value.trim();
            if (!telefone) {
                Swal.fire('Atenção', 'Digite o telefone do cliente', 'warning');
                return;
            }
            
            fetch(`mvc/ajax/clientes.php?action=buscar_por_telefone&telefone=${encodeURIComponent(telefone)}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.cliente) {
                        // Load client data into form
                        document.getElementById('clienteNome').value = data.cliente.nome || '';
                        document.getElementById('clienteEmail').value = data.cliente.email || '';
                        document.getElementById('clienteCpf').value = data.cliente.cpf || '';
                        
                        // Show success message
                        const alert = document.getElementById('clienteEncontrado');
                        const texto = document.getElementById('clienteEncontradoTexto');
                        texto.textContent = `Cliente encontrado: ${data.cliente.nome}`;
                        alert.style.display = 'block';
                        
                        // Hide alert after 3 seconds
                        setTimeout(() => {
                            alert.style.display = 'none';
                        }, 3000);
                    } else {
                        Swal.fire('Info', 'Cliente não encontrado. Você pode cadastrar um novo cliente preenchendo os dados.', 'info');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    Swal.fire('Erro', 'Erro ao buscar cliente', 'error');
                });
        }

        // Get customer data from form
        function obterDadosCliente() {
            const nome = document.getElementById('clienteNome').value.trim();
            const telefone = document.getElementById('clienteTelefone').value.trim();
            const email = document.getElementById('clienteEmail').value.trim();
            const cpf = document.getElementById('clienteCpf').value.trim();
            
            // Only return data if at least name is provided
            if (nome) {
                return {
                    nome: nome,
                    telefone: telefone || null,
                    email: email || null,
                    cpf: cpf || null
                };
            }
            
            return null;
        }

        function finalizarPedido() {
            if (!mesaSelecionada) {
                Swal.fire('Atenção', 'Selecione uma mesa primeiro!', 'warning');
                return;
            }
            
            if (carrinho.length === 0) {
                Swal.fire('Atenção', 'Adicione pelo menos um produto ao carrinho!', 'warning');
                return;
            }
            
            const isEditing = <?php echo $editarPedido ? 'true' : 'false'; ?>;
            const pedidoId = <?php echo $editarPedido ? $editarPedido['idpedido'] : 'null'; ?>;
            
            // Get customer data
            const dadosCliente = obterDadosCliente();
            
            // Finalizar/Atualizar pedido via AJAX diretamente
            console.log('Carrinho antes de enviar:', carrinho);
            carrinho.forEach((item, index) => {
                console.log(`Item ${index}:`, {
                    id: item.id,
                    nome: item.nome,
                    ingredientes_adicionados: item.ingredientes_adicionados,
                    ingredientes_removidos: item.ingredientes_removidos
                });
            });
            
            const formData = new URLSearchParams();
            formData.append('action', isEditing ? 'atualizar_pedido_completo' : 'criar_pedido');
            formData.append('mesa_id', mesaSelecionada.id);
            formData.append('itens', JSON.stringify(carrinho));
            formData.append('observacao', document.getElementById('observacaoPedido').value || '');
            // Com "Imprimir cupom" desmarcado, o servidor também não manda para as impressoras cadastradas
            formData.append('imprimir', document.getElementById('imprimirPedido').checked ? '1' : '0');
            
            // Add customer data if provided
            if (dadosCliente) {
                formData.append('dados_cliente', JSON.stringify(dadosCliente));
            }
            
            if (isEditing) {
                formData.append('pedido_id', pedidoId);
            }
            
            // Cada pedido novo leva um identificador único: se o envio for repetido (queda de internet), o servidor não duplica
            const clientUuid = window.PedidoOffline ? PedidoOffline.novoUuid() : '';
            if (!isEditing && clientUuid) {
                formData.append('client_uuid', clientUuid);
            }

            // Sem internet: guarda o pedido neste computador e envia sozinho quando a conexão voltar
            const salvarSemInternet = async () => {
                const imprimirLocal = document.getElementById('imprimirPedido').checked;
                const total = carrinho.reduce((t, i) => t + (i.preco * i.quantidade), 0);
                const idMesa = String(mesaSelecionada.numero || mesaSelecionada.nome || 'Pedido');
                const rotulo = (/^\d+$/.test(idMesa) ? 'Mesa ' + idMesa : idMesa) + ' · ' + carrinho.length + (carrinho.length === 1 ? ' item' : ' itens') + ' · R$ ' + total.toFixed(2).replace('.', ',');
                if (imprimirLocal) {
                    const cli = obterDadosCliente();
                    imprimirCupom({
                        id: 'SEM INTERNET',
                        tipo: mesaSelecionada.tipo || 'mesa',
                        mesa: mesaSelecionada.numero || mesaSelecionada.nome,
                        cliente: cli ? cli.nome : (mesaSelecionada.cliente || 'Cliente Mesa'),
                        telefone: cli ? cli.telefone : (mesaSelecionada.telefone || ''),
                        endereco: mesaSelecionada.endereco || '',
                        itens: carrinho,
                        valor_total: total,
                        observacao: document.getElementById('observacaoPedido').value || '',
                        atendente: 'Usuário',
                        telefone_atendente: '',
                        estabelecimento: estabelecimento.nome
                    });
                }
                await PedidoOffline.enfileirar({ uuid: clientUuid, campos: Object.fromEntries(formData.entries()), rotulo: rotulo, impressoLocal: imprimirLocal });
                carrinho = [];
                mesaSelecionada = null;
                document.querySelectorAll('.mesa-card').forEach(card => card.classList.remove('selected'));
                atualizarCarrinho();
                Swal.fire('Sem conexão', 'O pedido foi salvo neste computador e será enviado sozinho quando a internet voltar.', 'info');
            };
            const podeGuardar = !isEditing && !!clientUuid;
            if (podeGuardar && !navigator.onLine) {
                salvarSemInternet();
                return;
            }
            let servidorRespondeu = false;
            
            fetch('index.php?action=pedidos', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                servidorRespondeu = true;
                if (data.success) {
                    Swal.fire('Sucesso', data.message, 'success');
                    
                    // Pedido novo que já foi para as impressoras cadastradas (Central de Impressão): não imprime de novo aqui
                    const impressoAutomatico = !isEditing && data.impressao_automatica > 0;
                    if (impressoAutomatico) {
                        Swal.fire('Sucesso', 'Pedido criado e enviado para a impressora.', 'success');
                    }

                    // Verificar se deve imprimir
                    const deveImprimir = document.getElementById('imprimirPedido').checked && !impressoAutomatico;
                    console.log('=== DEBUG IMPRESSÃO ===');
                    console.log('Deve imprimir:', deveImprimir);
                    console.log('Checkbox elemento:', document.getElementById('imprimirPedido'));
                    console.log('Dados do pedido:', data.pedido);
                    console.log('========================');
                    
                    // Verificar se deve imprimir (tanto para criar quanto para editar)
                    if (deveImprimir) {
                        console.log('=== INICIANDO IMPRESSÃO ===');
                        
                        // Usar pedidoId do pedido atualizado ou do que está sendo editado
                        const pedidoIdParaImpressao = data.pedido ? (data.pedido.idpedido || data.pedido.id) : (isEditing ? pedidoId : null);
                        
                        if (pedidoIdParaImpressao) {
                            // Preparar dados básicos para impressão
                            const pedidoData = {
                                id: pedidoIdParaImpressao,
                                tipo: mesaSelecionada.tipo || 'mesa',
                                mesa: mesaSelecionada.numero || mesaSelecionada.nome,
                                cliente: obterDadosCliente() ? obterDadosCliente().nome : (mesaSelecionada.cliente || 'Cliente Mesa'),
                                telefone: obterDadosCliente() ? obterDadosCliente().telefone : (mesaSelecionada.telefone || ''),
                                endereco: mesaSelecionada.endereco || '',
                                itens: carrinho,
                                valor_total: carrinho.reduce((total, item) => total + (item.preco * item.quantidade), 0),
                                observacao: document.getElementById('observacaoPedido').value || '',
                                atendente: 'Usuário',
                                telefone_atendente: '',
                                estabelecimento: estabelecimento.nome
                            };
                            
                            console.log('Dados preparados para impressão:', pedidoData);
                            
                            // Imprime o pedido já salvo, no mesmo layout do cupom da pipeline de pedidos
                            setTimeout(() => {
                                CupomPedido.imprimirPorId(pedidoIdParaImpressao, estabelecimento);
                            }, 1000);
                        } else {
                            console.log('Não foi possível obter ID do pedido para impressão');
                        }
                    } else {
                        console.log('Impressão não solicitada - checkbox desmarcado');
                    }
                    
                    if (!isEditing) {
                        // Reset form apenas para novos pedidos
                        carrinho = [];
                        mesaSelecionada = null;
                        document.querySelectorAll('.mesa-card').forEach(card => {
                            card.classList.remove('selected');
                        });
                        atualizarCarrinho();
                    }
                    
                    // Redirecionar para pedidos após 3 segundos (para dar tempo da impressão)
                    setTimeout(() => {
                        window.location.href = '<?php echo $router->url('pedidos'); ?>';
                    }, 3000);
                } else {
                    Swal.fire('Erro', data.message, 'error');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                if (podeGuardar && !servidorRespondeu) {
                    salvarSemInternet();
                } else {
                    Swal.fire('Erro', 'Erro ao criar pedido', 'error');
                }
            });
        }

        // Initialize with selected mesa if provided
        <?php if ($mesaSelecionada): ?>
        document.addEventListener('DOMContentLoaded', function() {
            const mesaElement = document.querySelector(`[data-mesa-numero="<?php echo $mesaSelecionada; ?>"]`);
            if (mesaElement) {
                selecionarMesa(mesaElement);
            } else {
                console.log('Mesa não encontrada:', '<?php echo $mesaSelecionada; ?>');
            }
        });
        <?php endif; ?>
        
        <?php if ($editarPedido): ?>
        // Carregar dados do pedido para edição
        document.addEventListener('DOMContentLoaded', function() {
            // Selecionar mesa do pedido
        const mesaId = '<?php echo $editarPedido['id_mesa']; ?>';
        let mesaElement = null;
        
        if (mesaId === '999') {
            // Delivery
            mesaElement = document.querySelector('[data-mesa-id="delivery"]');
        } else {
            // Mesa normal
            mesaElement = document.querySelector(`[data-mesa-id="${mesaId}"]`);
        }
            
            if (mesaElement) {
                selecionarMesa(mesaElement);
            }
            
            // Carregar itens do pedido no carrinho
            const itensPedido = <?php echo json_encode($editarPedido['itens']); ?>;
            console.log('Itens do pedido:', itensPedido);
            itensPedido.forEach(item => {
                console.log('Item completo:', item);
                console.log('Produto ID:', item.produto_id);
                console.log('Produto Nome:', item.produto_nome);
                console.log('Valor Unitário:', item.valor_unitario);
                console.log('Quantidade:', item.quantidade);
                
                // Processar ingredientes corretamente
                let ingredientesAdicionados = [];
                let ingredientesRemovidos = [];
                
                if (item.ingredientes_com && Array.isArray(item.ingredientes_com)) {
                    ingredientesAdicionados = item.ingredientes_com.filter(ing => ing && ing.trim() !== '');
                } else if (item.ingredientes_com && typeof item.ingredientes_com === 'string' && item.ingredientes_com.trim() !== '') {
                    // Se for string, dividir por vírgula e limpar
                    ingredientesAdicionados = item.ingredientes_com.split(',').map(ing => ing.trim()).filter(ing => ing && ing !== 'Array');
                }
                
                if (item.ingredientes_sem && Array.isArray(item.ingredientes_sem)) {
                    ingredientesRemovidos = item.ingredientes_sem.filter(ing => ing && ing.trim() !== '');
                } else if (item.ingredientes_sem && typeof item.ingredientes_sem === 'string' && item.ingredientes_sem.trim() !== '') {
                    // Se for string, dividir por vírgula e limpar
                    ingredientesRemovidos = item.ingredientes_sem.split(',').map(ing => ing.trim()).filter(ing => ing && ing !== 'Array');
                }
                
                console.log('Ingredientes processados:', {
                    com: ingredientesAdicionados,
                    sem: ingredientesRemovidos
                });
                
                const produto = {
                    id: item.produto_id,
                    nome: item.produto_nome || 'Produto ' + item.produto_id,
                    preco: parseFloat(item.valor_unitario) || 0,
                    quantidade: parseInt(item.quantidade) || 1,
                    tamanho: item.tamanho || 'normal',
                    observacao: item.observacao || '',
                    ingredientes_adicionados: ingredientesAdicionados,
                    ingredientes_removidos: ingredientesRemovidos
                };
                
                console.log('Produto processado:', produto);
                adicionarAoCarrinhoComProduto(produto);
            });
            
            // Carregar observação do pedido
            if (document.getElementById('observacaoPedido')) {
                document.getElementById('observacaoPedido').value = <?php echo json_encode($editarPedido['observacao'] ?? ''); ?>;
            }
            
            // Carregar dados do cliente do pedido
            <?php 
            $nomeCliente = !empty($editarPedido['cliente_nome']) ? $editarPedido['cliente_nome'] : (!empty($editarPedido['cliente']) ? $editarPedido['cliente'] : '');
            $telefoneCliente = !empty($editarPedido['cliente_telefone']) ? $editarPedido['cliente_telefone'] : (!empty($editarPedido['telefone_cliente']) ? $editarPedido['telefone_cliente'] : '');
            $emailCliente = !empty($editarPedido['cliente_email']) ? $editarPedido['cliente_email'] : '';
            $cpfCliente = !empty($editarPedido['cliente_cpf']) ? $editarPedido['cliente_cpf'] : '';
            ?>
            
            <?php if (!empty($nomeCliente)): ?>
            if (document.getElementById('clienteNome')) {
                document.getElementById('clienteNome').value = <?php echo json_encode($nomeCliente); ?>;
            }
            <?php endif; ?>
            
            <?php if (!empty($telefoneCliente)): ?>
            if (document.getElementById('clienteTelefone')) {
                document.getElementById('clienteTelefone').value = <?php echo json_encode($telefoneCliente); ?>;
            }
            <?php endif; ?>
            
            <?php if (!empty($emailCliente)): ?>
            if (document.getElementById('clienteEmail')) {
                document.getElementById('clienteEmail').value = <?php echo json_encode($emailCliente); ?>;
            }
            <?php endif; ?>
            
            <?php if (!empty($cpfCliente)): ?>
            if (document.getElementById('clienteCpf')) {
                document.getElementById('clienteCpf').value = <?php echo json_encode($cpfCliente); ?>;
            }
            <?php endif; ?>

            
            // Verificar se pedido está "Pronto" e aplicar restrições
            const statusPedido = '<?php echo $editarPedido['status']; ?>';
            if (statusPedido === 'Pronto') {
                aplicarRestricoesPedidoPronto();
            }
        });
        <?php endif; ?>
        
        function aplicarRestricoesPedidoPronto() {
            // Ocultar produtos de lanches quando pedido está "Pronto"
            const produtosCards = document.querySelectorAll('.produto-card');
            produtosCards.forEach(card => {
                const categoria = card.querySelector('.produto-categoria').textContent.toLowerCase();
                if (categoria.includes('lanche') || categoria.includes('cachorro') || categoria.includes('hambúrguer') || categoria.includes('xis')) {
                    card.style.display = 'none';
                }
            });
            
            // Mostrar aviso
            const aviso = document.createElement('div');
            aviso.className = 'alert alert-warning mt-3';
            aviso.innerHTML = '<i class="fas fa-exclamation-triangle me-2"></i><strong>Atenção:</strong> Este pedido está "Pronto". Apenas bebidas e itens adicionais podem ser adicionados. Para lanches, crie um novo pedido para a mesma mesa.';
            document.querySelector('.produtos-section').appendChild(aviso);
        }
    </script>
    
    <!-- Sidebar JavaScript -->
    <script src="assets/js/sidebar.js"></script>
    
    <!-- Mobile Interface JavaScript -->
    <script>
        // Passar dados PHP para JavaScript (mesmo método da página desktop)
        window.produtosData = <?php echo json_encode($produtos); ?>;
        window.mesasData = <?php echo json_encode($mesas); ?>;
        <?php
        // Só o necessário vai para o navegador: a linha inteira trazia colunas pesadas (logos em base64) e chaves (asaas_api_key)
        $campos = fn($linha, array $permitidos) => array_intersect_key((array)$linha, array_flip($permitidos));
        ?>
        window.tenantData = <?php echo json_encode($campos($tenant, ['id', 'nome', 'subdomain', 'logo_url', 'cor_primaria'])); ?>;
        window.filialData = <?php echo json_encode($campos($filial, ['id', 'tenant_id', 'nome', 'endereco', 'telefone', 'email', 'logo_url', 'taxa_delivery_fixa', 'usar_calculo_distancia', 'raio_entrega_km', 'cor_primaria'])); ?>;
        window.todosIngredientes = <?php echo json_encode($todosIngredientes); ?>;
        window.categoriasData = <?php echo json_encode($categorias); ?>;
        window.usuarioNome = '<?php echo addslashes($user['login'] ?? 'Garçom'); ?>';
        window.dashboardUrl = '<?php echo $router->url('dashboard'); ?>';
        window.modoOperacao = <?php echo json_encode($modoOperacao); ?>;
        window.mesaPreSelecionada = <?php echo json_encode($_GET['mesa'] ?? null); ?>;
    </script>
    <script src="assets/js/cliente-autocomplete.js?v=<?php echo @filemtime(__DIR__ . '/../../assets/js/cliente-autocomplete.js') ?: time(); ?>"></script>
    <script src="assets/js/mobile-pedido.js?v=<?php echo @filemtime(__DIR__ . '/../../assets/js/mobile-pedido.js') ?: time(); ?>"></script>
    
    <!-- Mobile Menu -->
    <?php include __DIR__ . '/components/mobile_menu.php'; ?>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Modal Vincular Comanda -->
    <div class="modal fade" id="modalVincularComanda" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-id-card me-2"></i>
                        Vincular Comanda ao Cliente
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <form id="formVincularComanda">
                        <div class="mb-3">
                            <label class="form-label">Número da Comanda</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-qrcode"></i></span>
                                <input type="text" class="form-control" id="vincular_comanda_id" required autofocus placeholder="Leia o código de barras ou digite">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Nome do Cliente (Opcional)</label>
                            <input type="text" class="form-control" id="vincular_cliente_nome" placeholder="Ex: João Silva">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Telefone (Opcional)</label>
                            <input type="tel" class="form-control" id="vincular_cliente_telefone" placeholder="(11) 99999-9999">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">CPF (Opcional)</label>
                            <input type="text" class="form-control" id="vincular_cliente_cpf" placeholder="000.000.000-00">
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-primary" onclick="vincularComandaSubmit()">Vincular</button>
                </div>
            </div>
        </div>
    </div>
    <script>
        function abrirModalVincular() {
            document.getElementById('formVincularComanda').reset();
            
            // Buscar o próximo número de comanda disponível
            fetch('mvc/ajax/vincular_comanda.php?action=get_next_comanda')
                .then(response => response.json())
                .then(data => {
                    if (data.success && data.next_comanda) {
                        document.getElementById('vincular_comanda_id').value = data.next_comanda;
                    }
                })
                .catch(error => console.error('Erro ao buscar próximo número:', error));

            var myModal = new bootstrap.Modal(document.getElementById('modalVincularComanda'));
            myModal.show();
            setTimeout(() => {
                const comandaInput = document.getElementById('vincular_comanda_id');
                if (comandaInput) {
                    comandaInput.focus();
                    comandaInput.select();
                }
            }, 500);
        }

        function vincularComandaSubmit() {
            const comandaId = document.getElementById('vincular_comanda_id').value;
            const clienteNome = document.getElementById('vincular_cliente_nome').value;
            const clienteTelefone = document.getElementById('vincular_cliente_telefone').value;
            const clienteCpf = document.getElementById('vincular_cliente_cpf').value;

            if (!comandaId) {
                Swal.fire('Atenção', 'O número da comanda é obrigatório', 'warning');
                return;
            }

            const formData = new FormData();
            formData.append('action', 'vincular');
            formData.append('comanda_id', comandaId);
            formData.append('cliente_nome', clienteNome);
            formData.append('cliente_telefone', clienteTelefone);
            formData.append('cliente_cpf', clienteCpf);

            fetch('mvc/ajax/vincular_comanda.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso!', data.message, 'success').then(() => {
                        bootstrap.Modal.getInstance(document.getElementById('modalVincularComanda')).hide();
                        window.location.href = '?view=gerar_pedido&mesa=' + (data.comanda_id || comandaId);
                    });
                } else {
                    Swal.fire('Erro!', data.message, 'error');
                }
            })
            .catch(err => {
                console.error(err);
                Swal.fire('Erro!', 'Não foi possível vincular a comanda', 'error');
            });
        }

        function desvincularComanda(mesaId) {
            Swal.fire({
                title: 'Desvincular Comanda?',
                text: "Deseja realmente liberar e desvincular esta comanda?",
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                cancelButtonColor: '#3085d6',
                confirmButtonText: 'Sim, desvincular!',
                cancelButtonText: 'Cancelar'
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('action', 'desvincular_comanda');
                    formData.append('mesa_id', mesaId);

                    fetch('mvc/ajax/mesa_multiplos_pedidos.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Sucesso!', data.message, 'success').then(() => {
                                location.href = '?view=gerar_pedido';
                            });
                        } else {
                            Swal.fire('Erro!', data.message || 'Falha ao desvincular comanda', 'error');
                        }
                    })
                    .catch(err => {
                        console.error(err);
                        Swal.fire('Erro!', 'Não foi possível comunicar com o servidor', 'error');
                    });
                }
            });
        }

        document.addEventListener('DOMContentLoaded', function() {
            const telefoneInput = document.getElementById('vincular_cliente_telefone');
            if (telefoneInput) {
                telefoneInput.addEventListener('blur', function() {
                    const telefone = this.value.replace(/\D/g, '');
                    if (telefone.length >= 10) {
                        fetch(`mvc/ajax/buscar_cliente.php?telefone=${telefone}`)
                            .then(response => response.json())
                            .then(data => {
                                if (data.success && data.cliente) {
                                    if (data.cliente.nome) document.getElementById('vincular_cliente_nome').value = data.cliente.nome;
                                    if (data.cliente.cpf && document.getElementById('vincular_cliente_cpf')) document.getElementById('vincular_cliente_cpf').value = data.cliente.cpf;
                                }
                            })
                            .catch(console.error);
                    }
                });
            }

            const cpfInput = document.getElementById('vincular_cliente_cpf');
            if (cpfInput) {
                cpfInput.addEventListener('blur', function() {
                    const cpf = this.value.replace(/\D/g, '');
                    if (cpf.length === 11 || cpf.length === 14) {
                        fetch(`mvc/ajax/buscar_cliente.php?cpf=${cpf}`)
                            .then(response => response.json())
                            .then(data => {
                                if (data.success && data.cliente) {
                                    if (data.cliente.nome) document.getElementById('vincular_cliente_nome').value = data.cliente.nome;
                                    if (data.cliente.telefone && document.getElementById('vincular_cliente_telefone')) document.getElementById('vincular_cliente_telefone').value = data.cliente.telefone;
                                }
                            })
                            .catch(console.error);
                    }
                });
            }
        });
    </script>
    </div>
</body>
</html>
