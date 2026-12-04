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

// Get produtos data with ingredients
$produtos = [];
if ($tenant && $filial) {
    $produtos = $db->fetchAll(
        "SELECT p.*, c.nome as categoria_nome 
         FROM produtos p 
         LEFT JOIN categorias c ON p.categoria_id = c.id 
         WHERE p.tenant_id = ? AND p.filial_id = ? 
         ORDER BY c.nome, p.nome",
        [$tenant['id'], $filial['id']]
    );
    
    error_log("========== GERENCIAR PRODUTOS ==========");
    error_log("Session Tenant: " . ($tenant ? $tenant['id'] : 'NULL'));
    error_log("Session Filial: " . ($filial ? $filial['id'] : 'NULL'));
    error_log("Produtos encontrados: " . count($produtos));
    error_log("IDs únicos: " . count(array_unique(array_column($produtos, 'id'))));
    
    if (count($produtos) > 0) {
        error_log("TODOS os produtos retornados:");
        foreach ($produtos as $idx => $prod) {
            error_log("  [$idx] ID:{$prod['id']}, Nome:{$prod['nome']}, tenant:{$prod['tenant_id']}, filial:{$prod['filial_id']}");
        }
    }
    error_log("========================================");
    
    // Get ingredients for each product (if tables exist)
    foreach ($produtos as &$produto) {
        try {
            $ingredientes = $db->fetchAll(
                "SELECT i.*, pi.obrigatorio, pi.preco_adicional 
                 FROM ingredientes i 
                 JOIN produto_ingredientes pi ON i.id = pi.ingrediente_id 
                 WHERE pi.produto_id = ? AND i.tenant_id = ? AND i.filial_id = ?",
                [$produto['id'], $tenant['id'], $filial['id']]
            );
            $produto['ingredientes'] = $ingredientes;
        } catch (Exception $e) {
            // Tables don't exist yet, set empty array
            $produto['ingredientes'] = [];
        }
    }
    unset($produto); // Break reference to avoid side effects
}

// Get categorias
require_once __DIR__ . '/../../system/CategoriaHelper.php';
require_once __DIR__ . '/../../system/IngredienteHelper.php';
\System\CategoriaHelper::garantirColunaOrdem($db);
\System\CategoriaHelper::garantirColunaOpcionais($db);
$categorias = [];
if ($tenant && $filial) {
    try {
        $categorias = $db->fetchAll(
            "SELECT * FROM categorias WHERE tenant_id = ? AND filial_id = ? ORDER BY ordem IS NULL, ordem, nome",
            [$tenant['id'], $filial['id']]
        );
    } catch (Exception $e) {
        $categorias = [];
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
            // Se não há filial específica, buscar categorias sem filial ou com filial padrão
            $categorias = $db->fetchAll(
                "SELECT * FROM categorias WHERE tenant_id = ? AND (filial_id IS NULL OR filial_id = (SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1)) ORDER BY ordem IS NULL, ordem, nome",
                [$tenantId, $tenantId]
            );
        } else {
            // Se há filial específica, buscar categorias da filial
            $categorias = $db->fetchAll(
                "SELECT * FROM categorias WHERE tenant_id = ? AND filial_id = ? ORDER BY ordem IS NULL, ordem, nome",
                [$tenantId, $filialId]
            );
        }
    } catch (Exception $e) {
        $categorias = [];
    }
}

// Get ingredientes (if table exists)
$ingredientes = [];
if ($tenant && $filial) {
    try {
        $ingredientes = $db->fetchAll(
            "SELECT * FROM ingredientes WHERE tenant_id = ? AND filial_id = ? ORDER BY nome",
            [$tenant['id'], $filial['id']]
        );
    } catch (Exception $e) {
        $ingredientes = [];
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
            $ingredientes = $db->fetchAll(
                "SELECT * FROM ingredientes WHERE tenant_id = ? AND (filial_id IS NULL OR filial_id = (SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1)) ORDER BY nome",
                [$tenantId, $tenantId]
            );
        } else {
            // Se há filial específica, buscar ingredientes da filial
            $ingredientes = $db->fetchAll(
                "SELECT * FROM ingredientes WHERE tenant_id = ? AND filial_id = ? ORDER BY nome",
                [$tenantId, $filialId]
            );
        }
    } catch (Exception $e) {
        $ingredientes = [];
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Produtos - <?php echo $config->get('app.name'); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="assets/css/sidebar.css" rel="stylesheet">
    <link href="assets/css/responsive-fix.css" rel="stylesheet">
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
        
        .produtos-grid {
            background: white;
            border-radius: 15px;
            padding: 1.5rem;
            box-shadow: 0 5px 15px rgba(0,0,0,0.08);
        }
        
        .produto-card {
            background: white;
            border-radius: 10px;
            padding: 1rem;
            box-shadow: 0 3px 10px rgba(0,0,0,0.1);
            border: 1px solid #e9ecef;
            transition: all 0.3s ease;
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
        
        .btn-primary {
            background: var(--primary-color);
            border-color: var(--primary-color);
        }
        
        .btn-primary:hover {
            background: var(--primary-color);
            border-color: var(--primary-color);
            opacity: 0.9;
        }
        
        .ingredientes-container {
            border: 1px solid #dee2e6;
            border-radius: 0.375rem;
            padding: 1rem;
            background-color: #f8f9fa;
        }
        
        .ingrediente-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.5rem;
            margin-bottom: 0.5rem;
            background: white;
            border: 1px solid #dee2e6;
            border-radius: 0.25rem;
        }
        
        .ingrediente-item .ingrediente-info {
            flex-grow: 1;
        }
        
        .ingrediente-item .ingrediente-actions {
            display: flex;
            gap: 0.5rem;
        }
    </style>
</head>
<body>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Dinâmica -->
            <?php include __DIR__ . '/components/sidebar.php'; ?>

            <!-- Main Content -->
            <div class="main-content expanded">
                <div class="content-wrapper">
                <!-- Header -->
                <div class="header">
                    <div class="row align-items-center">
                        <div class="col-md-6">
                            <h2 class="mb-0">
                                <i class="fas fa-box me-2"></i>
                                Produtos
                            </h2>
                            <p class="text-muted mb-0">Gerenciamento de produtos e categorias</p>
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex justify-content-end gap-2 flex-wrap">
                                <button class="btn btn-outline-primary" onclick="abrirModalProduto()">
                                    <i class="fas fa-plus me-1"></i>
                                    Novo Produto
                                </button>
                                <button class="btn btn-outline-secondary" onclick="abrirModalCategoria()">
                                    <i class="fas fa-plus me-1"></i>
                                    Nova Categoria
                                </button>
                                <button class="btn btn-outline-success" onclick="abrirModalIngrediente()">
                                    <i class="fas fa-plus me-1"></i>
                                    Novo Ingrediente
                                </button>
                                <div class="btn-group" role="group">
                                    <button class="btn btn-outline-info dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                        <i class="fas fa-download me-1"></i>
                                        Exportar
                                    </button>
                                    <ul class="dropdown-menu">
                                        <li><a class="dropdown-item" href="#" onclick="exportarDados('products')">
                                            <i class="fas fa-box me-2"></i>Produtos
                                        </a></li>
                                        <li><a class="dropdown-item" href="#" onclick="exportarDados('categories')">
                                            <i class="fas fa-tags me-2"></i>Categorias
                                        </a></li>
                                        <li><a class="dropdown-item" href="#" onclick="exportarDados('ingredients')">
                                            <i class="fas fa-leaf me-2"></i>Ingredientes
                                        </a></li>
                                    </ul>
                                </div>
                                <button class="btn btn-outline-warning" onclick="abrirModalImportacao()">
                                    <i class="fas fa-upload me-1"></i>
                                    Importar
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tabs Navigation -->
                <ul class="nav nav-tabs mb-4" id="managementTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="produtos-tab" data-bs-toggle="tab" data-bs-target="#produtos" type="button" role="tab">
                            <i class="fas fa-box me-2"></i>Produtos
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="categorias-tab" data-bs-toggle="tab" data-bs-target="#categorias" type="button" role="tab">
                            <i class="fas fa-tags me-2"></i>Categorias
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="ingredientes-tab" data-bs-toggle="tab" data-bs-target="#ingredientes" type="button" role="tab">
                            <i class="fas fa-leaf me-2"></i>Ingredientes
                        </button>
                    </li>
                </ul>

                <!-- Tabs Content -->
                <div class="tab-content" id="managementTabsContent">
                    <!-- Produtos Tab -->
                    <div class="tab-pane fade show active" id="produtos" role="tabpanel">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div class="input-group w-50">
                                <span class="input-group-text"><i class="fas fa-search"></i></span>
                                <input type="text" id="pesquisaProduto" class="form-control" placeholder="Buscar produtos por nome ou ID...">
                            </div>
                            <div class="d-flex align-items-center">
                                <span class="me-2 text-muted small">Itens por página:</span>
                                <select id="itensPorPaginaProduto" class="form-select form-select-sm w-auto">
                                    <option value="12">12</option>
                                    <option value="24">24</option>
                                    <option value="48">48</option>
                                    <option value="all">Todos</option>
                                </select>
                            </div>
                        </div>
                        <div class="produtos-grid">
                            <div class="row" id="produtosGrid">
                        <?php 
                        error_log("Renderizando " . count($produtos) . " produtos no HTML");
                        foreach ($produtos as $index => $produto): 
                            error_log("Renderizando produto [$index]: ID={$produto['id']}, Nome={$produto['nome']}");
                        ?>
                            <div class="col-lg-3 col-md-4 col-sm-6 mb-3" data-produto-id="<?php echo $produto['id']; ?>">
                                <div class="produto-card">
                                    <?php if ($produto['imagem']): ?>
                                        <img src="<?php echo htmlspecialchars($produto['imagem']); ?>" class="produto-imagem" alt="<?php echo htmlspecialchars($produto['nome']); ?>" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                        <div class="produto-imagem d-flex align-items-center justify-content-center bg-light" style="display:none;">
                                            <i class="fas fa-image text-muted"></i>
                                        </div>
                                    <?php else: ?>
                                        <div class="produto-imagem produto-arte">
                                            <img src="<?php echo \System\ArteHelper::paraProduto($produto['nome'], $produto['categoria_nome'] ?? ''); ?>" alt="" loading="lazy">
                                        </div>
                                    <?php endif; ?>
                                    
                                    <div class="produto-nome fw-bold mb-2"><?php echo htmlspecialchars($produto['nome']); ?> <small class="text-muted">(ID:<?php echo $produto['id']; ?>)</small></div>
                                    
                                    <?php if ($produto['categoria_nome']): ?>
                                        <div class="text-muted small mb-2">
                                            <i class="fas fa-tag me-1"></i>
                                            <?php echo htmlspecialchars($produto['categoria_nome']); ?>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <div class="produto-preco h5 text-primary mb-2">
                                        R$ <?php echo number_format($produto['preco_normal'], 2, ',', '.'); ?>
                                    </div>
                                    
                                    <div class="d-flex gap-2">
                                        <button class="btn btn-sm btn-outline-primary flex-fill" onclick="editarProduto(<?php echo $produto['id']; ?>)">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <button class="btn btn-sm btn-outline-danger" onclick="excluirProduto(<?php echo $produto['id']; ?>)">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                            </div>
                        </div>
                        
                        <!-- Controles de Paginação -->
                        <div class="d-flex justify-content-between align-items-center mt-3" id="produtosPaginationContainer">
                            <span class="text-muted small" id="produtosPaginationInfo">Mostrando 0 a 0 de 0 produtos</span>
                            <nav aria-label="Navegação de produtos">
                                <ul class="pagination pagination-sm mb-0" id="produtosPagination">
                                </ul>
                            </nav>
                        </div>
                    </div>
                    
                    <!-- Categorias Tab -->
                    <div class="tab-pane fade" id="categorias" role="tabpanel">
                        <div class="alert alert-light border d-flex align-items-center gap-2 py-2 small mb-3">
                            <i class="fas fa-up-down-left-right text-primary"></i>
                            <span>Arraste os cards para escolher a ordem em que as categorias aparecem no cardápio online.</span>
                            <span id="catOrdemStatus" class="ms-auto fw-semibold"></span>
                        </div>
                        <div class="categorias-grid">
                            <div class="row" id="categoriasLista">
                                <?php foreach ($categorias as $categoria): ?>
                                    <div class="col-lg-3 col-md-4 col-sm-6 mb-3" data-categoria-id="<?php echo (int)$categoria['id']; ?>">
                                        <div class="produto-card cat-arrastavel">
                                            <span class="cat-grip" title="Arraste para reordenar"><i class="fas fa-grip-vertical"></i></span>
                                            <?php if ($categoria['imagem']): ?>
                                                <img src="<?php echo htmlspecialchars($categoria['imagem']); ?>" class="produto-imagem" alt="<?php echo htmlspecialchars($categoria['nome']); ?>">
                                            <?php else: ?>
                                                <div class="produto-imagem d-flex align-items-center justify-content-center bg-light">
                                                    <i class="fas fa-tags text-muted"></i>
                                                </div>
                                            <?php endif; ?>
                                            
                                            <div class="produto-nome fw-bold mb-2"><?php echo htmlspecialchars($categoria['nome']); ?></div>
                                            
                                            <?php if ($categoria['descricao']): ?>
                                                <div class="text-muted small mb-2">
                                                    <?php echo htmlspecialchars($categoria['descricao']); ?>
                                                </div>
                                            <?php endif; ?>
                                            
                                            <div class="mb-2">
                                                <span class="badge <?php echo $categoria['ativo'] ? 'bg-success' : 'bg-danger'; ?>">
                                                    <?php echo $categoria['ativo'] ? 'Ativa' : 'Inativa'; ?>
                                                </span>
                                                <?php if ($categoria['parent_id']): ?>
                                                    <span class="badge bg-secondary">Subcategoria</span>
                                                <?php endif; ?>
                                                <?php
                                                $opcCfg = \System\CategoriaHelper::opcionaisEfetivos($categoria['opcionais'] ?? null, $categoria['nome']);
                                                if ($opcCfg['modo'] === 'escolher') { $opcTxt = count($opcCfg['ids']) . ' opcionais'; }
                                                elseif ($opcCfg['modo'] === 'nenhum') { $opcTxt = 'Sem opcionais'; }
                                                else { $opcTxt = 'Opcionais: automático'; }
                                                ?>
                                                <span class="badge bg-light text-dark border" data-opc-badge="<?php echo (int)$categoria['id']; ?>"><i class="fas fa-sliders me-1"></i><?php echo $opcTxt; ?></span>
                                            </div>
                                            
                                            <div class="d-flex gap-2">
                                                <button class="btn btn-sm btn-outline-primary flex-fill" onclick="editarCategoria(<?php echo $categoria['id']; ?>)">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                                <button class="btn btn-sm btn-outline-secondary" title="Opcionais / ingredientes da categoria" onclick="abrirOpcionaisCategoria(<?php echo (int)$categoria['id']; ?>)">
                                                    <i class="fas fa-sliders"></i>
                                                </button>
                                                <button class="btn btn-sm btn-outline-danger" onclick="excluirCategoria(<?php echo $categoria['id']; ?>)">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Ingredientes Tab -->
                    <div class="tab-pane fade" id="ingredientes" role="tabpanel">
                        <div class="ingredientes-grid">
                            <div class="row">
                                <?php foreach ($ingredientes as $ingrediente): ?>
                                    <div class="col-lg-3 col-md-4 col-sm-6 mb-3">
                                        <div class="produto-card">
                                            <div class="produto-imagem d-flex align-items-center justify-content-center bg-light">
                                                <i class="fas fa-leaf text-success"></i>
                                            </div>
                                            
                                            <div class="produto-nome fw-bold mb-2"><?php echo htmlspecialchars($ingrediente['nome']); ?></div>
                                            
                                            <?php if ($ingrediente['descricao']): ?>
                                                <div class="text-muted small mb-2">
                                                    <?php echo htmlspecialchars($ingrediente['descricao']); ?>
                                                </div>
                                            <?php endif; ?>
                                            
                                            <div class="produto-preco h5 text-primary mb-2">
                                                +R$ <?php echo number_format($ingrediente['preco_adicional'] ?? 0, 2, ',', '.'); ?>
                                            </div>
                                            
                                            <div class="mb-2">
                                                <span class="badge <?php echo $ingrediente['ativo'] ? 'bg-success' : 'bg-danger'; ?>">
                                                    <?php echo $ingrediente['ativo'] ? 'Ativo' : 'Inativo'; ?>
                                                </span>
                                                <?php if (\System\IngredienteHelper::oferecidoComoAdicional($ingrediente)): ?>
                                                    <span class="badge bg-info text-dark" title="O cliente pode adicionar no cardápio online">Adicional</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary" title="Não aparece como adicional no cardápio online">Não é adicional</span>
                                                <?php endif; ?>
                                            </div>
                                            
                                            <div class="d-flex gap-2">
                                                <button class="btn btn-sm btn-outline-primary flex-fill" onclick="editarIngrediente(<?php echo $ingrediente['id']; ?>)">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                                <button class="btn btn-sm btn-outline-danger" onclick="excluirIngrediente(<?php echo $ingrediente['id']; ?>)">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Produto -->
    <div class="modal fade" id="modalProduto" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-box me-2"></i>
                        <span id="modalProdutoTitulo">Novo Produto</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <form id="formProduto">
                        <input type="hidden" id="produtoId" value="">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Nome do Produto</label>
                                    <input type="text" class="form-control" id="produtoNome" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Categoria</label>
                                    <select class="form-select" id="produtoCategoria">
                                        <option value="">Selecione uma categoria</option>
                                        <?php foreach ($categorias as $categoria): ?>
                                            <option value="<?php echo $categoria['id']; ?>"><?php echo htmlspecialchars($categoria['nome']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Preço Normal</label>
                                    <input type="number" class="form-control" id="produtoPrecoNormal" step="0.01" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Preço Mini</label>
                                    <input type="number" class="form-control" id="produtoPrecoMini" step="0.01">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Descrição</label>
                                    <textarea class="form-control" id="produtoDescricao" rows="3"></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Estoque Atual</label>
                                    <input type="number" class="form-control" id="produtoEstoque" value="0">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Estoque Mínimo</label>
                                    <input type="number" class="form-control" id="produtoEstoqueMinimo" value="0">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Preço de Custo</label>
                                    <input type="number" class="form-control" id="produtoPrecoCusto" step="0.01">
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">Imagem do Produto</label>
                                    <input type="file" class="form-control" id="produtoImagem" accept="image/*">
                                    <div class="form-text">Formatos aceitos: JPG, PNG, GIF (máx. 2MB)</div>
                                </div>
                                
                                <div class="mb-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="produtoAtivo" checked>
                                        <label class="form-check-label" for="produtoAtivo">
                                            Produto Ativo
                                        </label>
                                    </div>
                                </div>
                                
                                <div class="mb-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="produtoExibirCardapio" checked>
                                        <label class="form-check-label" for="produtoExibirCardapio">
                                            Exibir no Cardápio Online
                                        </label>
                                    </div>
                                    <div class="form-text">Quando desmarcado, o produto não aparecerá na página do cardápio online</div>
                                </div>
                                
                                <div class="mb-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="produtoEmPromocao" onchange="togglePrecoPromocional()">
                                        <label class="form-check-label" for="produtoEmPromocao">
                                            <strong>Em Promoção</strong>
                                        </label>
                                    </div>
                                    <div class="form-text">Marque para ativar a promoção deste produto</div>
                                </div>
                                
                                <div class="mb-3" id="precoPromocionalContainer" style="display: none;">
                                    <label class="form-label">Preço Promocional</label>
                                    <input type="number" class="form-control" id="produtoPrecoPromocional" step="0.01" placeholder="0,00">
                                    <div class="form-text">Preço que será exibido quando o produto estiver em promoção</div>
                                </div>
                            </div>
                        </div>

                        <!-- Seção Fiscal -->
                        <div class="mt-4 pt-3 border-top">
                            <h6><i class="fas fa-file-invoice-dollar me-2 text-info"></i>Informações Fiscais (NFC-e)</h6>
                            <div class="row">
                                <div class="col-md-3">
                                    <div class="mb-3">
                                        <label class="form-label">NCM</label>
                                        <div class="input-group">
                                            <input type="text" class="form-control" id="produtoNcm" maxlength="8" placeholder="Ex: 21069090">
                                            <button class="btn btn-outline-secondary" type="button" onclick="buscarNcm()">
                                                <i class="fas fa-search"></i>
                                            </button>
                                        </div>
                                        <div class="form-text small">Ex: 21069090 (Lanches/Refeições)</div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="mb-3">
                                        <label class="form-label">CEST</label>
                                        <input type="text" class="form-control" id="produtoCest" maxlength="7" placeholder="Ex: 1700800">
                                        <div class="form-text">Cod. Esp. Subst. Tributária</div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="mb-3">
                                        <label class="form-label">CFOP Padrão</label>
                                        <input type="text" class="form-control" id="produtoCfop" maxlength="4" placeholder="Ex: 5102">
                                        <div class="form-text">Cod. Fiscal de Operações</div>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="mb-3">
                                        <label class="form-label">CSOSN</label>
                                        <input type="text" class="form-control" id="produtoCsosn" maxlength="4" placeholder="Ex: 102">
                                        <div class="form-text small">102: Simples Nac. / 400: Isento</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-12">
                                <div class="mb-3">
                                    <label class="form-label">Ingredientes</label>
                                    <div class="ingredientes-container">
                                        <div class="d-flex gap-2 mb-2">
                                            <select class="form-select" id="ingrediente_select">
                                                <option value="">Selecione um ingrediente</option>
                                                <?php foreach ($ingredientes as $ingrediente): ?>
                                                    <option value="<?php echo $ingrediente['id']; ?>" data-preco="<?php echo $ingrediente['preco_adicional']; ?>">
                                                        <?php echo htmlspecialchars($ingrediente['nome']); ?> - R$ <?php echo number_format($ingrediente['preco_adicional'], 2, ',', '.'); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="button" class="btn btn-outline-primary" onclick="adicionarIngrediente()">
                                                <i class="fas fa-plus"></i>
                                            </button>
                                        </div>
                                        <div id="ingredientes_lista" class="ingredientes-lista d-flex flex-wrap gap-2">
                                            <!-- Ingredientes serão adicionados aqui como tags -->
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-primary" onclick="salvarProduto()">
                        <i class="fas fa-save me-2"></i>
                        Salvar
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Categoria -->
    <div class="modal fade" id="modalCategoria" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-tags me-2"></i>
                        <span id="modalCategoriaTitulo">Nova Categoria</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form id="formCategoria" onsubmit="return false;">
                    <div class="modal-body">
                        <input type="hidden" id="categoriaId" name="id">
                        
                        <div class="mb-3">
                            <label for="categoriaNome" class="form-label">Nome da Categoria *</label>
                            <input type="text" class="form-control" id="categoriaNome" name="nome" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="categoriaDescricao" class="form-label">Descrição</label>
                            <textarea class="form-control" id="categoriaDescricao" name="descricao" rows="3"></textarea>
                        </div>
                        
                        <div class="mb-3">
                            <label for="categoriaParent" class="form-label">Categoria Pai</label>
                            <select class="form-select" id="categoriaParent" name="parent_id">
                                <option value="">Categoria Principal</option>
                                <?php foreach ($categorias as $categoria): ?>
                                    <option value="<?php echo $categoria['id']; ?>"><?php echo htmlspecialchars($categoria['nome']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label for="categoriaImagem" class="form-label">Imagem da Categoria</label>
                            <input type="file" class="form-control" id="categoriaImagem" name="imagem" accept="image/*">
                            <div class="form-text">Formatos aceitos: JPG, PNG, GIF (máx. 2MB)</div>
                        </div>
                        
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="categoriaAtivo" name="ativo" checked>
                            <label class="form-check-label" for="categoriaAtivo">
                                Categoria Ativa
                            </label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save"></i> Salvar Categoria
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal Ingrediente -->
    <div class="modal fade" id="modalIngrediente" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-leaf me-2"></i>
                        <span id="modalIngredienteTitulo">Novo Ingrediente</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form id="formIngrediente" onsubmit="return false;">
                    <div class="modal-body">
                        <input type="hidden" id="ingredienteId" name="id">
                        
                        <div class="mb-3">
                            <label for="ingredienteNome" class="form-label">Nome do Ingrediente *</label>
                            <input type="text" class="form-control" id="ingredienteNome" name="nome" required>
                        </div>
                        
                        <div class="mb-3">
                            <label for="ingredienteDescricao" class="form-label">Descrição</label>
                            <textarea class="form-control" id="ingredienteDescricao" name="descricao" rows="3"></textarea>
                        </div>
                        
                        <div class="mb-3">
                            <label for="ingredientePreco" class="form-label">Preço Adicional (R$)</label>
                            <input type="number" class="form-control" id="ingredientePreco" name="preco_adicional" 
                                   step="0.01" min="0" value="0.00">
                        </div>
                        
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="ingredienteAtivo" name="ativo" checked>
                            <label class="form-check-label" for="ingredienteAtivo">
                                Ingrediente Ativo
                            </label>
                        </div>
                        
                        <div class="form-check mt-3">
                            <input class="form-check-input" type="checkbox" id="ingredienteOferecer" name="oferecer_adicional" checked>
                            <label class="form-check-label" for="ingredienteOferecer">
                                Cliente pode adicionar este ingrediente no cardápio online
                            </label>
                            <div class="form-text">Desmarque para itens que só existem para controle (estoque, bebidas, etc.).</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save"></i> Salvar Ingrediente
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Opcionais da categoria -->
    <div class="modal fade" id="modalOpcionais" tabindex="-1">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-sliders me-2"></i>Opcionais: <span id="opcCatNome"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small">Escolha quais ingredientes o cliente pode adicionar nos produtos desta categoria, no cardápio online.</p>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="opcModo" id="opcAuto" value="auto">
                        <label class="form-check-label" for="opcAuto"><strong>Automático</strong>
                            <div class="small text-muted" id="opcAutoTxt">Oferece os adicionais cadastrados no sistema.</div></label>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="opcModo" id="opcNenhum" value="nenhum">
                        <label class="form-check-label" for="opcNenhum"><strong>Nenhum opcional</strong>
                            <div class="small text-muted">Os produtos desta categoria não terão lista de adicionais (ideal para bebidas).</div></label>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="radio" name="opcModo" id="opcEscolher" value="escolher">
                        <label class="form-check-label" for="opcEscolher"><strong>Escolher quais</strong>
                            <div class="small text-muted">Só os ingredientes marcados abaixo serão oferecidos.</div></label>
                    </div>
                    <div id="opcEscolherBox" style="display: none;">
                        <input type="search" id="opcBusca" class="form-control form-control-sm mb-2" placeholder="Buscar ingrediente..." autocomplete="off">
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="opcMarcarTodos">Marcar visíveis</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="opcLimpar">Limpar</button>
                            <span class="ms-auto small text-muted" id="opcContagem"></span>
                        </div>
                        <div id="opcLista" class="border rounded" style="max-height: 320px; overflow-y: auto;"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <span id="opcStatus" class="me-auto small fw-semibold"></span>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="button" class="btn btn-primary" id="opcSalvar">Salvar</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
    <style>
        .cat-arrastavel { position: relative; cursor: grab; }
        .cat-arrastavel .cat-grip { position: absolute; top: 8px; left: 8px; z-index: 2; width: 28px; height: 28px; border-radius: 8px; background: rgba(255,255,255,.92); box-shadow: 0 2px 8px rgba(0,0,0,.15); display: flex; align-items: center; justify-content: center; color: #6b7280; font-size: .8rem; pointer-events: none; }
        #categoriasLista .sortable-ghost { opacity: .35; }
        #categoriasLista .sortable-chosen .cat-arrastavel { cursor: grabbing; box-shadow: 0 14px 32px rgba(0,0,0,.2); }
    </style>
    <script>
        function abrirModalProduto() {
            document.getElementById('modalProdutoTitulo').textContent = 'Novo Produto';
            document.getElementById('formProduto').reset();
            document.getElementById('produtoId').value = '';
            document.getElementById('produtoPrecoMini').value = '0';
            document.getElementById('produtoEmPromocao').checked = false;
            document.getElementById('produtoPrecoPromocional').value = '';
            togglePrecoPromocional(); // Ocultar campo de preço promocional
            new bootstrap.Modal(document.getElementById('modalProduto')).show();
        }
        
        function togglePrecoPromocional() {
            const emPromocao = document.getElementById('produtoEmPromocao').checked;
            const precoPromocionalContainer = document.getElementById('precoPromocionalContainer');
            const precoPromocionalInput = document.getElementById('produtoPrecoPromocional');
            
            if (emPromocao) {
                precoPromocionalContainer.style.display = 'block';
                precoPromocionalInput.setAttribute('required', 'required');
            } else {
                precoPromocionalContainer.style.display = 'none';
                precoPromocionalInput.removeAttribute('required');
                precoPromocionalInput.value = ''; // Limpar valor quando desmarcar
            }
        }

        function editarProduto(produtoId) {
            console.log('Editando produto ID:', produtoId);
            
            // Buscar dados do produto
            fetch('mvc/ajax/produtos_fix.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `action=buscar_produto&id=${produtoId}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Preencher modal com dados do produto
                    document.getElementById('produtoId').value = data.produto.id;
                    document.getElementById('produtoNome').value = data.produto.nome;
                    document.getElementById('produtoDescricao').value = data.produto.descricao || '';
                    document.getElementById('produtoPrecoNormal').value = data.produto.preco_normal;
                    document.getElementById('produtoPrecoMini').value = data.produto.preco_mini || '0';
                    document.getElementById('produtoCategoria').value = data.produto.categoria_id || '';
                    document.getElementById('produtoAtivo').checked = data.produto.ativo;
                    // Check if exibir_cardapio_online exists (may not exist if migration not run yet)
                    const exibirCardapio = data.produto.exibir_cardapio_online !== undefined ? (data.produto.exibir_cardapio_online !== false) : true;
                    document.getElementById('produtoExibirCardapio').checked = exibirCardapio;
                    document.getElementById('produtoEstoque').value = data.produto.estoque_atual || '0';
                    document.getElementById('produtoEstoqueMinimo').value = data.produto.estoque_minimo || '0';
                    document.getElementById('produtoPrecoCusto').value = data.produto.preco_custo || '0';
                    
                    // Promoção
                    const emPromocao = data.produto.em_promocao === true || data.produto.em_promocao === 1;
                    document.getElementById('produtoEmPromocao').checked = emPromocao;
                    document.getElementById('produtoPrecoPromocional').value = data.produto.preco_promocional || '';
                    togglePrecoPromocional(); // Atualizar visibilidade do campo
                    
                    // Fiscal
                    document.getElementById('produtoNcm').value = data.produto.ncm || '';
                    document.getElementById('produtoCest').value = data.produto.cest || '';
                    document.getElementById('produtoCfop').value = data.produto.cfop || '';
                    document.getElementById('produtoCsosn').value = data.produto.csosn || '';
                    
                    // Limpar ingredientes existentes
                    document.getElementById('ingredientes_lista').innerHTML = '';
                    
                    // Carregar ingredientes do produto se existirem
                    if (data.ingredientes && data.ingredientes.length > 0) {
                        data.ingredientes.forEach(ingrediente => {
                            const tag = document.createElement('span');
                            tag.className = 'badge bg-primary me-2 mb-2 d-inline-flex align-items-center';
                            tag.setAttribute('data-ingrediente-id', ingrediente.id);
                            tag.innerHTML = `
                                ${ingrediente.nome} (R$ ${parseFloat(ingrediente.preco_adicional).toFixed(2).replace('.', ',')})
                                <button type="button" class="btn-close btn-close-white ms-2" onclick="removerIngrediente(this)" style="font-size: 0.7em;"></button>
                            `;
                            document.getElementById('ingredientes_lista').appendChild(tag);
                        });
                    }
                    
                    // Abrir modal
                    document.getElementById('modalProdutoTitulo').textContent = 'Editar Produto';
                    new bootstrap.Modal(document.getElementById('modalProduto')).show();
                } else {
                    alert('Erro ao buscar produto: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro ao buscar produto: ' + error.message);
            });
        }

        function excluirProduto(produtoId) {
            Swal.fire({
                title: 'Excluir Produto',
                text: 'Deseja realmente excluir este produto?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#dc3545'
            }).then((result) => {
                if (result.isConfirmed) {
            fetch('index.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `action=excluir_produto&id=${produtoId}`
            })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Sucesso', data.message, 'success');
                            setTimeout(() => location.reload(), 1500);
                        } else {
                            Swal.fire('Erro', data.message, 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro:', error);
                        Swal.fire('Erro', 'Erro ao excluir produto', 'error');
                    });
                }
            });
        }

        function salvarProduto() {
            // Coletar dados manualmente
            const produtoId = document.getElementById('produtoId').value;
            const nome = document.getElementById('produtoNome').value;
            const descricao = document.getElementById('produtoDescricao').value;
            const precoNormal = document.getElementById('produtoPrecoNormal').value;
            const precoMini = document.getElementById('produtoPrecoMini').value || '0';
            const categoriaId = document.getElementById('produtoCategoria').value || null;
            const ativo = document.getElementById('produtoAtivo').checked ? 1 : 0;
            const exibirCardapio = document.getElementById('produtoExibirCardapio').checked ? 1 : 0;
            const estoqueAtual = document.getElementById('produtoEstoque').value || '0';
            const estoqueMinimo = document.getElementById('produtoEstoqueMinimo').value || '0';
            const precoCusto = document.getElementById('produtoPrecoCusto').value || '0';
            const emPromocao = document.getElementById('produtoEmPromocao').checked ? 1 : 0;
            let precoPromocional = document.getElementById('produtoPrecoPromocional').value || '';
            
            const ncm = document.getElementById('produtoNcm').value;
            const cest = document.getElementById('produtoCest').value;
            const cfop = document.getElementById('produtoCfop').value;
            const csosn = document.getElementById('produtoCsosn').value;
            
            // Converter formato brasileiro (vírgula) para formato numérico (ponto)
            if (precoPromocional) {
                precoPromocional = precoPromocional.replace(',', '.');
                // Validar se é um número válido
                if (isNaN(parseFloat(precoPromocional)) || parseFloat(precoPromocional) <= 0) {
                    precoPromocional = '';
                }
            }
            
            console.log('PROMOCAO JS - emPromocao:', emPromocao);
            console.log('PROMOCAO JS - precoPromocional:', precoPromocional);
            
            // Coletar ingredientes selecionados
            const ingredientesSelecionados = [];
            document.querySelectorAll('#ingredientes_lista .badge[data-ingrediente-id]').forEach(tag => {
                ingredientesSelecionados.push(tag.getAttribute('data-ingrediente-id'));
            });
            
            console.log('Dados coletados:', {
                produtoId, nome, descricao, precoNormal, precoMini, categoriaId, ativo, 
                exibirCardapio, estoqueAtual, estoqueMinimo, precoCusto, 
                emPromocao, precoPromocional, ingredientesSelecionados
            });
            
            // Validar dados obrigatórios
            if (!nome || !precoNormal) {
                Swal.fire({
                    title: 'Campos Obrigatórios!',
                    text: 'Nome e preço normal são obrigatórios!',
                    icon: 'warning',
                    confirmButtonText: 'OK'
                });
                return;
            }
            
            // Validar categoria obrigatória
            if (!categoriaId) {
                Swal.fire({
                    title: 'Categoria Obrigatória!',
                    text: 'Por favor, selecione uma categoria para o produto!',
                    icon: 'warning',
                    confirmButtonText: 'OK'
                }).then(() => {
                    document.getElementById('produtoCategoria').focus();
                });
                return;
            }
            
            // Criar FormData
            const formData = new FormData();
            formData.append('action', 'salvar_produto');
            if (produtoId) formData.append('produto_id', produtoId);
            formData.append('nome', nome);
            formData.append('descricao', descricao);
            formData.append('preco_normal', precoNormal);
            formData.append('preco_mini', precoMini);
            if (categoriaId) formData.append('categoria_id', categoriaId);
            formData.append('ativo', ativo);
            formData.append('estoque_atual', estoqueAtual);
            formData.append('estoque_minimo', estoqueMinimo);
            formData.append('preco_custo', precoCusto);
            formData.append('exibir_cardapio_online', exibirCardapio);
            formData.append('em_promocao', emPromocao);
            formData.append('preco_promocional', precoPromocional);
            formData.append('ncm', ncm);
            formData.append('cest', cest);
            formData.append('cfop', cfop);
            formData.append('csosn', csosn);
            formData.append('ingredientes', JSON.stringify(ingredientesSelecionados));
            
            // Adicionar imagem se selecionada
            const imagemInput = document.getElementById('produtoImagem');
            if (imagemInput.files.length > 0) {
                formData.append('imagem', imagemInput.files[0]);
            }
            
            console.log('Enviando dados para o servidor...');
            console.log('FormData entries:');
            for (let pair of formData.entries()) {
                console.log(pair[0] + ': ' + pair[1]);
            }
            
            fetch('mvc/ajax/produtos_fix.php', {
                method: 'POST',
                body: formData
            })
            .then(response => {
                console.log('Response status:', response.status);
                return response.json();
            })
            .then(data => {
                console.log('Resposta do servidor:', data);
                if (data.success) {
                    Swal.fire({
                        title: 'Sucesso!',
                        text: data.message,
                        icon: 'success',
                        confirmButtonText: 'OK'
                    }).then(() => {
                        bootstrap.Modal.getInstance(document.getElementById('modalProduto')).hide();
                        location.reload();
                    });
                } else {
                    Swal.fire({
                        title: 'Erro!',
                        text: data.message || 'Erro desconhecido ao salvar produto',
                        icon: 'error',
                        confirmButtonText: 'OK'
                    });
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire({
                    title: 'Erro de Conexão!',
                    text: 'Erro ao salvar produto: ' + error.message,
                    icon: 'error',
                    confirmButtonText: 'OK'
                });
            });
        }

        function abrirModalCategoria() {
            document.getElementById('modalCategoriaTitulo').textContent = 'Nova Categoria';
            document.getElementById('formCategoria').reset();
            document.getElementById('categoriaId').value = '';
            new bootstrap.Modal(document.getElementById('modalCategoria')).show();
        }

        function salvarCategoria() {
            // Coletar dados manualmente
            const categoriaId = document.getElementById('categoriaId').value;
            const nome = document.getElementById('categoriaNome').value;
            const descricao = document.getElementById('categoriaDescricao').value;
            const parentId = document.getElementById('categoriaParent').value;
            const ativo = document.getElementById('categoriaAtivo').checked ? 1 : 0;
            
            console.log('Dados coletados:', {
                categoriaId, nome, descricao, parentId, ativo
            });
            
            // Criar FormData manualmente
            const formData = new FormData();
            formData.append('action', 'salvar_categoria');
            if (categoriaId) formData.append('categoria_id', categoriaId);
            formData.append('nome', nome);
            formData.append('descricao', descricao);
            formData.append('parent_id', parentId);
            formData.append('ativo', ativo);
            
            console.log('Enviando dados da categoria:', formData);
            
            fetch('mvc/ajax/produtos_fix.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message);
                    bootstrap.Modal.getInstance(document.getElementById('modalCategoria')).hide();
                    // Recarregar a página mantendo a aba de categorias
                    window.location.href = 'index.php?view=gerenciar_produtos#categorias';
                } else {
                    alert('Erro: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro ao salvar categoria');
            });
        }
        
        function abrirModalIngrediente() {
            document.getElementById('modalIngredienteTitulo').textContent = 'Novo Ingrediente';
            document.getElementById('formIngrediente').reset();
            document.getElementById('ingredienteId').value = '';
            document.getElementById('ingredientePreco').value = '0.00';
            document.getElementById('ingredienteOferecer').checked = true;
            new bootstrap.Modal(document.getElementById('modalIngrediente')).show();
        }

        function salvarIngrediente() {
            // Coletar dados manualmente
            const ingredienteId = document.getElementById('ingredienteId').value;
            const nome = document.getElementById('ingredienteNome').value;
            const descricao = document.getElementById('ingredienteDescricao').value;
            const precoAdicional = document.getElementById('ingredientePreco').value;
            const ativo = document.getElementById('ingredienteAtivo').checked ? 1 : 0;
            const oferecerAdicional = document.getElementById('ingredienteOferecer').checked ? 1 : 0;
            
            console.log('Dados coletados:', {
                ingredienteId, nome, descricao, precoAdicional, ativo, oferecerAdicional
            });
            
            // Criar FormData manualmente
            const formData = new FormData();
            formData.append('action', 'salvar_ingrediente');
            if (ingredienteId) formData.append('ingrediente_id', ingredienteId);
            formData.append('nome', nome);
            formData.append('descricao', descricao);
            formData.append('preco_adicional', precoAdicional);
            formData.append('ativo', ativo);
            formData.append('oferecer_adicional', oferecerAdicional);
            
            console.log('Enviando dados do ingrediente:', formData);
            
            fetch('mvc/ajax/produtos_fix.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message);
                    bootstrap.Modal.getInstance(document.getElementById('modalIngrediente')).hide();
                    // Recarregar a página mantendo a aba de ingredientes
                    window.location.href = 'index.php?view=gerenciar_produtos#ingredientes';
                } else {
                    alert('Erro: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro ao salvar ingrediente');
            });
        }

        // Funções para editar e excluir categorias
        function editarCategoria(id) {
            console.log('Editando categoria ID:', id);
            
            // Buscar dados da categoria via AJAX
            fetch('mvc/ajax/produtos_fix.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `action=buscar_categoria&id=${id}`
            })
            .then(response => response.json())
            .then(data => {
                console.log('Resposta da categoria:', data);
                if (data.success) {
                    // Preencher modal com dados da categoria
                    document.getElementById('categoriaId').value = data.categoria.id;
                    document.getElementById('categoriaNome').value = data.categoria.nome;
                    document.getElementById('categoriaDescricao').value = data.categoria.descricao || '';
                    document.getElementById('categoriaParent').value = data.categoria.parent_id || '';
                    document.getElementById('categoriaAtivo').checked = data.categoria.ativo;
                    
                    // Abrir modal
                    document.getElementById('modalCategoriaTitulo').textContent = 'Editar Categoria';
                    new bootstrap.Modal(document.getElementById('modalCategoria')).show();
                } else {
                    alert('Erro ao buscar categoria: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro ao buscar categoria: ' + error.message);
            });
        }

        function excluirCategoria(id) {
            if (confirm('Tem certeza que deseja excluir esta categoria?')) {
                fetch('mvc/ajax/produtos_fix.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: `action=excluir_categoria&id=${id}`
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert('Categoria excluída com sucesso!');
                        location.reload();
                    } else {
                        alert('Erro ao excluir categoria: ' + data.message);
                    }
                })
                .catch(error => {
                    console.error('Erro:', error);
                    alert('Erro ao excluir categoria');
                });
            }
        }

        // Funções para editar e excluir ingredientes
        function editarIngrediente(id) {
            console.log('Editando ingrediente ID:', id);
            
            // Buscar dados do ingrediente via AJAX
            fetch('mvc/ajax/produtos_fix.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `action=buscar_ingrediente&id=${id}`
            })
            .then(response => response.json())
            .then(data => {
                console.log('Resposta do ingrediente:', data);
                if (data.success) {
                    // Preencher modal com dados do ingrediente
                    document.getElementById('ingredienteId').value = data.ingrediente.id;
                    document.getElementById('ingredienteNome').value = data.ingrediente.nome;
                    document.getElementById('ingredienteDescricao').value = data.ingrediente.descricao || '';
                    document.getElementById('ingredientePreco').value = data.ingrediente.preco_adicional || '0.00';
                    document.getElementById('ingredienteAtivo').checked = data.ingrediente.ativo;
                    document.getElementById('ingredienteOferecer').checked = !!data.ingrediente.oferecer_adicional_efetivo;
                    
                    // Abrir modal
                    document.getElementById('modalIngredienteTitulo').textContent = 'Editar Ingrediente';
                    new bootstrap.Modal(document.getElementById('modalIngrediente')).show();
                } else {
                    alert('Erro ao buscar ingrediente: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro ao buscar ingrediente: ' + error.message);
            });
        }

        function excluirIngrediente(id) {
            if (confirm('Tem certeza que deseja excluir este ingrediente?')) {
                fetch('mvc/ajax/produtos_fix.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                    },
                    body: `action=excluir_ingrediente&id=${id}`
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert('Ingrediente excluído com sucesso!');
                        location.reload();
                    } else {
                        alert('Erro ao excluir ingrediente: ' + data.message);
                    }
                })
                .catch(error => {
                    console.error('Erro:', error);
                    alert('Erro ao excluir ingrediente');
                });
            }
        }
        
        function adicionarIngrediente() {
            const select = document.getElementById('ingrediente_select');
            const ingredienteId = select.value;
            const ingredienteNome = select.options[select.selectedIndex].text.split(' - ')[0];
            const ingredientePreco = select.options[select.selectedIndex].dataset.preco || 0;
            
            if (!ingredienteId) {
                Swal.fire('Atenção', 'Selecione um ingrediente', 'warning');
                return;
            }
            
            // Verificar se já foi adicionado
            const existing = document.querySelector(`[data-ingrediente-id="${ingredienteId}"]`);
            if (existing) {
                Swal.fire('Atenção', 'Este ingrediente já foi adicionado', 'warning');
                return;
            }
            
            const lista = document.getElementById('ingredientes_lista');
            const tag = document.createElement('span');
            tag.className = 'badge bg-primary me-2 mb-2 d-inline-flex align-items-center';
            tag.setAttribute('data-ingrediente-id', ingredienteId);
            tag.innerHTML = `
                ${ingredienteNome} (R$ ${parseFloat(ingredientePreco).toFixed(2).replace('.', ',')})
                <button type="button" class="btn-close btn-close-white ms-2" onclick="removerIngrediente(this)" style="font-size: 0.7em;"></button>
            `;
            
            lista.appendChild(tag);
            select.value = '';
        }
        
        function removerIngrediente(button) {
            button.closest('.badge').remove();
        }
        
        // Funções para recarregar as abas
        function carregarCategorias() {
            // Recarregar apenas a aba de categorias
            const tabCategorias = document.getElementById('categorias-tab');
            if (tabCategorias) {
                tabCategorias.click();
            }
        }
        
        function carregarIngredientes() {
            // Recarregar apenas a aba de ingredientes
            const tabIngredientes = document.getElementById('ingredientes-tab');
            if (tabIngredientes) {
                tabIngredientes.click();
            }
        }
        
        // Ativar aba correta quando a página carregar
        document.addEventListener('DOMContentLoaded', function() {
            const hash = window.location.hash;
            if (hash === '#categorias') {
                const tabCategorias = document.getElementById('categorias-tab');
                if (tabCategorias) {
                    tabCategorias.click();
                }
            } else if (hash === '#ingredientes') {
                const tabIngredientes = document.getElementById('ingredientes-tab');
                if (tabIngredientes) {
                    tabIngredientes.click();
                }
            }
            
            // Adicionar event listeners para os formulários
            document.getElementById('formCategoria').addEventListener('submit', function(e) {
                e.preventDefault();
                salvarCategoria();
            });
            
            document.getElementById('formIngrediente').addEventListener('submit', function(e) {
                e.preventDefault();
                salvarIngrediente();
            });
        });
        
        // Funções de exportação e importação
        function exportarDados(tipo) {
            const actions = {
                'products': 'export_products',
                'categories': 'export_categories', 
                'ingredients': 'export_ingredients'
            };
            
            const action = actions[tipo];
            if (!action) {
                alert('Tipo de exportação inválido');
                return;
            }
            
            // Criar link de download
            const url = `api/export_excel_fixed.php?action=${action}`;
            const link = document.createElement('a');
            link.href = url;
            link.download = '';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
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
                        Importar Dados
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="importTipo" class="form-label">Tipo de Dados</label>
                        <select class="form-select" id="importTipo" required>
                            <option value="">Selecione o tipo de dados</option>
                            <option value="products">Produtos</option>
                            <option value="categories">Categorias</option>
                            <option value="ingredients">Ingredientes</option>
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
    
    <!-- Sidebar JavaScript -->
    <script src="assets/js/sidebar.js"></script>
    <script>
        (function () {
            const $ = (id) => document.getElementById(id);
            const norm = (t) => String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
            const esc = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            let atual = null; // { id, ings, sel:Set }

            function modo() { return document.querySelector('input[name="opcModo"]:checked').value; }
            function desenhar() {
                const q = norm($('opcBusca').value.trim());
                const visiveis = atual.ings.filter(i => !q || norm(i.nome).includes(q));
                $('opcLista').innerHTML = visiveis.length ? visiveis.map(i => {
                    const preco = parseFloat(i.preco_adicional || 0);
                    return '<label class="d-flex align-items-center gap-2 px-3 py-2 border-bottom" style="cursor:pointer;margin:0">'
                        + '<input type="checkbox" class="form-check-input mt-0" data-id="' + i.id + '"' + (atual.sel.has(Number(i.id)) ? ' checked' : '') + '>'
                        + '<span class="flex-fill">' + esc(i.nome) + '</span>'
                        + (preco > 0 ? '<small class="text-muted">+ R$ ' + preco.toFixed(2).replace('.', ',') + '</small>' : '') + '</label>';
                }).join('') : '<div class="p-3 text-center text-muted small">Nenhum ingrediente encontrado.</div>';
                $('opcContagem').textContent = atual.sel.size + ' marcado' + (atual.sel.size === 1 ? '' : 's');
            }
            function aoMudarModo() { $('opcEscolherBox').style.display = modo() === 'escolher' ? 'block' : 'none'; }

            window.abrirOpcionaisCategoria = async function (id) {
                $('opcStatus').textContent = '';
                try {
                    const fd = new FormData(); fd.append('action', 'buscar_opcionais_categoria'); fd.append('id', id);
                    const r = await fetch('mvc/ajax/produtos_fix.php', { method: 'POST', body: fd });
                    const j = await r.json();
                    if (!j.success) throw new Error(j.message);
                    atual = { id: id, ings: j.ingredientes || [], sel: new Set((j.ids || []).map(Number)) };
                    $('opcCatNome').textContent = j.categoria.nome;
                    $('opcAutoTxt').textContent = j.padrao_bebida
                        ? 'Categoria de bebida: por padrão não oferece nenhum opcional.'
                        : 'Oferece os adicionais cadastrados no sistema.';
                    document.querySelector('input[name="opcModo"][value="' + j.modo + '"]').checked = true;
                    $('opcBusca').value = '';
                    aoMudarModo(); desenhar();
                    new bootstrap.Modal($('modalOpcionais')).show();
                } catch (e) { alert('Não foi possível carregar: ' + e.message); }
            };

            document.addEventListener('DOMContentLoaded', function () {
                document.querySelectorAll('input[name="opcModo"]').forEach(r => r.addEventListener('change', aoMudarModo));
                $('opcBusca').addEventListener('input', desenhar);
                $('opcLista').addEventListener('change', function (e) {
                    if (!e.target.matches('input[type=checkbox]')) return;
                    const id = Number(e.target.dataset.id);
                    if (e.target.checked) atual.sel.add(id); else atual.sel.delete(id);
                    $('opcContagem').textContent = atual.sel.size + ' marcado' + (atual.sel.size === 1 ? '' : 's');
                });
                $('opcMarcarTodos').addEventListener('click', function () {
                    const q = norm($('opcBusca').value.trim());
                    atual.ings.filter(i => !q || norm(i.nome).includes(q)).forEach(i => atual.sel.add(Number(i.id)));
                    desenhar();
                });
                $('opcLimpar').addEventListener('click', function () { atual.sel.clear(); desenhar(); });
                $('opcSalvar').addEventListener('click', async function () {
                    const m = modo();
                    if (m === 'escolher' && atual.sel.size === 0) { $('opcStatus').className = 'me-auto small fw-semibold text-danger'; $('opcStatus').textContent = 'Marque ao menos um ingrediente (ou escolha "Nenhum opcional").'; return; }
                    $('opcStatus').className = 'me-auto small fw-semibold text-muted'; $('opcStatus').textContent = 'Salvando...';
                    try {
                        const fd = new FormData();
                        fd.append('action', 'salvar_opcionais_categoria'); fd.append('id', atual.id); fd.append('modo', m);
                        fd.append('ids', JSON.stringify(Array.from(atual.sel)));
                        const r = await fetch('mvc/ajax/produtos_fix.php', { method: 'POST', body: fd });
                        const j = await r.json();
                        if (!j.success) throw new Error(j.message);
                        const badge = document.querySelector('[data-opc-badge="' + atual.id + '"]');
                        if (badge) badge.innerHTML = '<i class="fas fa-sliders me-1"></i>' + (j.modo === 'escolher' ? j.total + ' opcionais' : (j.modo === 'nenhum' ? 'Sem opcionais' : 'Opcionais: automático'));
                        bootstrap.Modal.getInstance($('modalOpcionais')).hide();
                    } catch (e) { $('opcStatus').className = 'me-auto small fw-semibold text-danger'; $('opcStatus').textContent = 'Erro: ' + e.message; }
                });
            });
        })();
    </script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const lista = document.getElementById('categoriasLista');
            const status = document.getElementById('catOrdemStatus');
            if (!lista || typeof Sortable === 'undefined') return;
            Sortable.create(lista, {
                animation: 160,
                draggable: '[data-categoria-id]',
                filter: '.btn, button, a',
                preventOnFilter: false,
                delay: 150,
                delayOnTouchOnly: true,
                ghostClass: 'sortable-ghost',
                chosenClass: 'sortable-chosen',
                onEnd: async function () {
                    const ids = Array.from(lista.querySelectorAll('[data-categoria-id]')).map(el => el.dataset.categoriaId);
                    status.className = 'ms-auto fw-semibold text-muted';
                    status.textContent = 'Salvando...';
                    try {
                        const fd = new FormData();
                        fd.append('action', 'reordenar_categorias');
                        fd.append('ordem', JSON.stringify(ids));
                        const r = await fetch('mvc/ajax/produtos_fix.php', { method: 'POST', body: fd });
                        const j = await r.json();
                        if (!j.success) throw new Error(j.message || 'Falha ao salvar');
                        status.className = 'ms-auto fw-semibold text-success';
                        status.textContent = 'Ordem salva';
                        setTimeout(function () { status.textContent = ''; }, 2500);
                    } catch (e) {
                        status.className = 'ms-auto fw-semibold text-danger';
                        status.textContent = 'Não foi possível salvar: ' + e.message;
                    }
                }
            });
        });
    </script>
    
    <!-- Mobile Menu Component -->
    <?php include __DIR__ . '/components/mobile_menu.php'; ?>
                </div>
            </div>
        </div>
    </div>
    <script>
        function buscarNcm() {
            Swal.fire({
                title: 'Buscar NCM',
                input: 'text',
                inputLabel: 'Digite o nome do produto (ex: hambúrguer, cerveja)',
                inputPlaceholder: 'Termo de busca...',
                showCancelButton: true,
                confirmButtonText: 'Buscar',
                cancelButtonText: 'Cancelar',
                showLoaderOnConfirm: true,
                preConfirm: (termo) => {
                    if (!termo) {
                        Swal.showValidationMessage('Digite um termo para busca');
                        return;
                    }
                    return fetch(`https://brasilapi.com.br/api/ncm/v1?search=${termo}`)
                        .then(response => {
                            if (!response.ok) throw new Error(response.statusText);
                            return response.json();
                        })
                        .catch(error => {
                            Swal.showValidationMessage(`Erro: ${error}`);
                        });
                },
                allowOutsideClick: () => !Swal.isLoading()
            }).then((result) => {
                if (result.isConfirmed && result.value) {
                    const ncms = result.value;
                    if (ncms.length === 0) {
                        Swal.fire('Nenhum resultado', 'Não encontramos NCMs para este termo.', 'info');
                        return;
                    }

                    const options = ncms.slice(0, 10).map(n => 
                        `<button class="btn btn-outline-primary btn-sm m-1 text-start w-100" onclick="aplicarNcm('${n.codigo}')">
                            <strong>${n.codigo}</strong> - ${n.descricao.substring(0, 80)}...
                        </button>`
                    ).join('');

                    Swal.fire({
                        title: 'Selecione o NCM',
                        html: `<div class="text-start" style="max-height: 300px; overflow-y: auto;">${options}</div>`,
                        showConfirmButton: false,
                        showCancelButton: true,
                        cancelButtonText: 'Fechar'
                    });
                }
            });
        }

        function aplicarNcm(codigo) {
            document.getElementById('produtoNcm').value = codigo.replace(/\./g, '');
            Swal.close();
        }

        // Lógica de Paginação e Pesquisa de Produtos
        document.addEventListener('DOMContentLoaded', function() {
            const searchInput = document.getElementById('pesquisaProduto');
            const limitSelect = document.getElementById('itensPorPaginaProduto');
            const grid = document.getElementById('produtosGrid');
            const items = grid ? Array.from(grid.querySelectorAll('[data-produto-id]')) : [];
            const paginationUl = document.getElementById('produtosPagination');
            const paginationInfo = document.getElementById('produtosPaginationInfo');
            
            let currentPage = 1;
            let currentLimit = limitSelect ? parseInt(limitSelect.value) : 12;
            let filteredItems = [...items];

            function updateGrid() {
                if (!grid) return;
                
                // Esconde tudo primeiro
                items.forEach(item => {
                    item.classList.remove('d-block');
                    item.style.display = 'none';
                });
                
                const total = filteredItems.length;
                let start = 0;
                let end = total;
                
                if (currentLimit !== 'all' && typeof currentLimit === 'number') {
                    const totalPages = Math.ceil(total / currentLimit) || 1;
                    if (currentPage > totalPages) currentPage = totalPages;
                    if (currentPage < 1) currentPage = 1;
                    
                    start = (currentPage - 1) * currentLimit;
                    end = Math.min(start + currentLimit, total);
                    
                    renderPagination(totalPages);
                } else {
                    renderPagination(1);
                }
                
                // Mostra apenas os itens da página atual
                for (let i = start; i < end; i++) {
                    if(filteredItems[i]) {
                        filteredItems[i].style.display = 'block'; // reset to default block
                    }
                }
                
                if (paginationInfo) {
                    paginationInfo.textContent = total > 0 ? `Mostrando ${start + 1} a ${end} de ${total} produtos` : `Nenhum produto encontrado`;
                }
            }
            
            function renderPagination(totalPages) {
                if (!paginationUl) return;
                paginationUl.innerHTML = '';
                
                if (totalPages <= 1) return;
                
                // Prev button
                const prevLi = document.createElement('li');
                prevLi.className = `page-item ${currentPage === 1 ? 'disabled' : ''}`;
                prevLi.innerHTML = `<a class="page-link" href="#" aria-label="Anterior"><span aria-hidden="true">&laquo;</span></a>`;
                prevLi.onclick = (e) => { e.preventDefault(); if(currentPage > 1) { currentPage--; updateGrid(); } };
                paginationUl.appendChild(prevLi);
                
                // Limits and ellipses logic
                let startPage = Math.max(1, currentPage - 2);
                let endPage = Math.min(totalPages, currentPage + 2);
                
                if (startPage > 1) {
                    const firstLi = document.createElement('li');
                    firstLi.className = 'page-item';
                    firstLi.innerHTML = `<a class="page-link" href="#">1</a>`;
                    firstLi.onclick = (e) => { e.preventDefault(); currentPage = 1; updateGrid(); };
                    paginationUl.appendChild(firstLi);
                    if (startPage > 2) {
                        const ell = document.createElement('li');
                        ell.className = 'page-item disabled';
                        ell.innerHTML = `<span class="page-link">...</span>`;
                        paginationUl.appendChild(ell);
                    }
                }
                
                for (let i = startPage; i <= endPage; i++) {
                    const li = document.createElement('li');
                    li.className = `page-item ${currentPage === i ? 'active' : ''}`;
                    li.innerHTML = `<a class="page-link" href="#">${i}</a>`;
                    li.onclick = (e) => { e.preventDefault(); currentPage = i; updateGrid(); };
                    paginationUl.appendChild(li);
                }
                
                if (endPage < totalPages) {
                    if (endPage < totalPages - 1) {
                        const ell = document.createElement('li');
                        ell.className = 'page-item disabled';
                        ell.innerHTML = `<span class="page-link">...</span>`;
                        paginationUl.appendChild(ell);
                    }
                    const lastLi = document.createElement('li');
                    lastLi.className = 'page-item';
                    lastLi.innerHTML = `<a class="page-link" href="#">${totalPages}</a>`;
                    lastLi.onclick = (e) => { e.preventDefault(); currentPage = totalPages; updateGrid(); };
                    paginationUl.appendChild(lastLi);
                }
                
                // Next button
                const nextLi = document.createElement('li');
                nextLi.className = `page-item ${currentPage === totalPages ? 'disabled' : ''}`;
                nextLi.innerHTML = `<a class="page-link" href="#" aria-label="Próximo"><span aria-hidden="true">&raquo;</span></a>`;
                nextLi.onclick = (e) => { e.preventDefault(); if(currentPage < totalPages) { currentPage++; updateGrid(); } };
                paginationUl.appendChild(nextLi);
            }
            
            if (searchInput) {
                searchInput.addEventListener('input', function(e) {
                    const term = e.target.value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, "");
                    filteredItems = items.filter(item => {
                        const name = item.querySelector('.produto-nome').textContent.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, "");
                        return name.includes(term);
                    });
                    currentPage = 1;
                    updateGrid();
                });
            }
            
            if (limitSelect) {
                limitSelect.addEventListener('change', function(e) {
                    currentLimit = e.target.value === 'all' ? 'all' : parseInt(e.target.value);
                    currentPage = 1;
                    updateGrid();
                });
            }
            
            // Inicia
            updateGrid();
        });
    </script>
</body>
</html>
