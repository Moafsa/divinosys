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

// Get tenant plan and resources
$planoRecursos = [];
if ($tenant && isset($tenant['plano_id'])) {
    $plano = $db->fetch(
        "SELECT recursos FROM planos WHERE id = ?",
        [$tenant['plano_id']]
    );
    if ($plano && !empty($plano['recursos'])) {
        $planoRecursos = is_string($plano['recursos']) 
            ? json_decode($plano['recursos'], true) 
            : $plano['recursos'];
    }
}

// Check if NFe is enabled in plan
$nfeHabilitado = isset($planoRecursos['emissao_nfe']) && $planoRecursos['emissao_nfe'] === true;

// Get current mesa configuration
$numeroMesasAtual = 25; // default
$capacidadeMesaAtual = 4; // default

if ($tenant && $filial) {
    // Count existing mesas
    $mesasExistentes = $db->fetchAll(
        "SELECT * FROM mesas WHERE tenant_id = ? AND filial_id = ? ORDER BY numero::integer",
        [$tenant['id'], $filial['id']]
    );
    
    if (!empty($mesasExistentes)) {
        $numeroMesasAtual = count($mesasExistentes);
        // Get capacity from first mesa (assuming all have same capacity)
        $capacidadeMesaAtual = $mesasExistentes[0]['capacidade'] ?? 4;
    }
    
    // Obter modo_operacao
    $modoOperacao = 'mesas';
    $modoOperacaoRow = $db->fetch("SELECT setting_value FROM filial_settings WHERE tenant_id = ? AND filial_id = ? AND setting_key = 'modo_operacao'", [$tenant['id'], $filial['id']]);
    if ($modoOperacaoRow) {
        $modoOperacao = $modoOperacaoRow['setting_value'];
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Configurações - <?php echo $config->get('app.name'); ?></title>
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
        
        .config-card {
            background: white;
            border-radius: 15px;
            padding: 1.5rem;
            box-shadow: 0 5px 15px rgba(0,0,0,0.08);
            margin-bottom: 2rem;
        }
        
        /* Seções recolhíveis: fechadas ao carregar, abrem ao clicar no título.
           O recolhimento só vale quando o JS marcou a página (.cc-js), então sem JS tudo continua visível. */
        .cc-js .config-card > h5:first-child { cursor: pointer; user-select: none; display: flex; align-items: center; gap: .25rem; }
        .cc-js .config-card > h5:first-child::after {
            content: ''; margin-left: auto; width: .5rem; height: .5rem; flex: 0 0 auto;
            border-right: 2px solid currentColor; border-bottom: 2px solid currentColor;
            transform: rotate(45deg); transition: transform .2s; opacity: .55;
        }
        .cc-js .config-card.cc-open > h5:first-child::after { transform: rotate(-135deg); }
        .cc-js .config-card > h5:first-child:hover::after { opacity: 1; }
        .cc-js .config-card > h5:first-child:focus-visible { outline: 2px solid var(--primary-color, #6f42c1); outline-offset: 4px; border-radius: 6px; }
        .cc-js .config-card:not(.cc-open) > :not(h5:first-child) { display: none !important; }
        .cc-js .config-card:not(.cc-open) > h5:first-child { margin-bottom: 0 !important; }

        .btn-primary {
            background: var(--primary-color);
            border-color: var(--primary-color);
        }

        .btn-primary:hover {
            background: var(--primary-color);
            border-color: var(--primary-color);
            opacity: 0.9;
        }
    </style>
    <script>document.documentElement.classList.add('cc-js');</script>
</head>
<body>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
<?php include __DIR__ . '/components/sidebar.php'; ?>

            <!-- Main Content -->
            <div class="main-content expanded">
                <div class="content-wrapper">
                <!-- Header -->
                <div class="header">
                    <div class="row align-items-center">
                        <div class="col-md-6">
                            <h2 class="mb-0">
                                <i class="fas fa-cog me-2"></i>
                                Configurações
                            </h2>
                            <p class="text-muted mb-0">Configurações do sistema</p>
                        </div>
                    </div>
                </div>

                <!-- Configurações do Sistema -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-palette me-2"></i>
                        Aparência
                    </h5>
                    <form id="configAparencia">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Cor Primária</label>
                                    <input type="color" class="form-control form-control-color" id="corPrimaria" value="<?php echo htmlspecialchars(\System\Tema::marca()); ?>">
                                    <div class="d-flex flex-wrap gap-2 mt-2" id="coresPadrao" aria-label="Cores sugeridas">
                                        <?php foreach (['#d9480f' => 'Brasa (padrão)', '#b91c1c' => 'Vermelho', '#c9801f' => 'Mel', '#7c2d12' => 'Chocolate', '#0f766e' => 'Verde-musgo', '#1d4ed8' => 'Azul', '#6d28d9' => 'Roxo', '#27272a' => 'Grafite'] as $hex => $nomeCor): ?>
                                            <button type="button" class="btn p-0 border" style="width:34px;height:34px;border-radius:50%;background:<?php echo $hex; ?>" title="<?php echo $nomeCor; ?>" aria-label="<?php echo $nomeCor; ?>" data-cor="<?php echo $hex; ?>"></button>
                                        <?php endforeach; ?>
                                    </div>
                                    <small class="text-muted d-block mt-1">A cor aparece no menu, botões e destaques de todo o sistema.</small>
                                    <script>document.querySelectorAll('#coresPadrao [data-cor]').forEach(function (b) { b.addEventListener('click', function () { document.getElementById('corPrimaria').value = b.dataset.cor; }); });</script>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Nome do Estabelecimento</label>
                                    <input type="text" class="form-control" id="nomeEstabelecimento" value="<?php echo $tenant['nome'] ?? 'Meu estabelecimento'; ?>">
                                </div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i>
                                Salvar Alterações
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Informações do Estabelecimento -->
                <?php if ($filial): ?>
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-map-marker-alt me-2"></i>
                        Informações do Estabelecimento
                    </h5>
                    <form id="configEstabelecimento">
                        <div class="row">
                            <div class="col-md-12">
                                <div class="mb-3">
                                    <label class="form-label">Nome da Filial</label>
                                    <input type="text" class="form-control" id="nomeFilial" value="<?php echo htmlspecialchars($filial['nome'] ?? ''); ?>">
                                </div>
                            </div>
                            <div class="col-md-12">
                                <div class="mb-3">
                                    <label class="form-label">Endereço</label>
                                    <textarea class="form-control" id="enderecoFilial" rows="3" placeholder="Endereço completo do estabelecimento"><?php echo htmlspecialchars($filial['endereco'] ?? ''); ?></textarea>
                                    <small class="form-text text-muted">Este endereço é usado para calcular a distância de entrega</small>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Telefone</label>
                                    <input type="text" class="form-control" id="telefoneFilial" value="<?php echo htmlspecialchars($filial['telefone'] ?? ''); ?>" placeholder="(00) 00000-0000">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" class="form-control" id="emailFilial" value="<?php echo htmlspecialchars($filial['email'] ?? ''); ?>" placeholder="contato@estabelecimento.com">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">CNPJ</label>
                                    <input type="text" class="form-control" id="cnpjFilial" value="<?php echo htmlspecialchars($filial['cnpj'] ?? ''); ?>" placeholder="00.000.000/0000-00">
                                </div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i>
                                Salvar Alterações
                            </button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>

                <!-- Configurações de Mesas -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-table me-2"></i>
                        Mesas
                    </h5>
                    <form id="configMesas">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Número de Mesas</label>
                                    <input type="number" class="form-control" id="numeroMesas" value="<?php echo $numeroMesasAtual; ?>" min="1" max="500">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Capacidade por Mesa</label>
                                    <input type="number" class="form-control" id="capacidadeMesa" value="<?php echo $capacidadeMesaAtual; ?>" min="1" max="100">
                                </div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i>
                                Salvar Alterações
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Configurações de Usuários -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-users me-2"></i>
                        Usuários
                    </h5>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Usuário Atual</label>
                                <input type="text" class="form-control" value="<?php echo $user['login'] ?? 'admin'; ?>" readonly>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Nível de Acesso</label>
                                <input type="text" class="form-control" value="<?php echo $user['nivel'] ?? 'admin'; ?>" readonly>
                            </div>
                        </div>
                    </div>
                    <button class="btn btn-outline-primary" onclick="alterarSenha()">
                        <i class="fas fa-key me-1"></i>
                        Alterar Senha
                    </button>
                </div>

                <!-- Configurações de Backup -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-database me-2"></i>
                        Backup
                    </h5>
                    <p class="text-muted">Faça backup dos seus dados regularmente</p>
                    <div class="d-flex gap-2">
                        <button class="btn btn-outline-success" onclick="fazerBackup()">
                            <i class="fas fa-download me-1"></i>
                            Fazer Backup
                        </button>
                        <button class="btn btn-outline-warning" onclick="restaurarBackup()">
                            <i class="fas fa-upload me-1"></i>
                            Restaurar Backup
                        </button>
                    </div>
                </div>

                <!-- Configurações de Usuários -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-users me-2"></i>
                        Gerenciar Usuários
                    </h5>
                    <p class="text-muted mb-3">Gerencie usuários internos do estabelecimento</p>
                    
                    <!-- Lista de Usuários -->
                    <div id="usuariosList" class="mb-3">
                        <!-- Usuários serão carregados aqui via AJAX -->
                    </div>
                    
                    <!-- Botões de Ação -->
                    <div class="d-flex gap-2">
                        <button class="btn btn-primary" onclick="abrirModalNovoUsuario()">
                            <i class="fas fa-plus me-2"></i>
                            Novo Usuário
                        </button>
                    </div>
                </div>

                <!-- Configurações de Filiais - Apenas para filial principal (matriz) -->
                <?php 
                // Apenas a primeira filial (matriz) pode gerenciar outras filiais
                $isFilialPrincipal = false;
                if ($filial && $tenant) {
                    // Buscar a primeira filial deste tenant (matriz)
                    $primeiraFilial = $db->fetch(
                        "SELECT id FROM filiais WHERE tenant_id = ? ORDER BY id LIMIT 1", 
                        [$tenant['id']]
                    );
                    
                    error_log("configuracoes.php - Filial atual: {$filial['id']}, Primeira filial: " . ($primeiraFilial['id'] ?? 'NULL'));
                    
                    // Se a filial atual é a primeira do tenant, é a matriz
                    if ($primeiraFilial && $filial['id'] == $primeiraFilial['id']) {
                        $isFilialPrincipal = true;
                        error_log("configuracoes.php - É filial principal! Mostrando seção Gerenciar Filiais.");
                    }
                } else if ($tenant && !$filial) {
                    // Se não há filial na sessão, assumir que é a matriz
                    $isFilialPrincipal = true;
                    error_log("configuracoes.php - Sem filial na sessão, assumindo matriz.");
                }
                ?>
                
                <?php if ($isFilialPrincipal): ?>
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-store me-2"></i>
                        Gerenciar Filiais
                    </h5>
                    <p class="text-muted mb-3">Crie filiais como estabelecimentos independentes</p>
                    
                    <!-- Lista de Filiais -->
                    <div id="filiaisList" class="mb-3">
                        <!-- Filiais serão carregadas aqui via AJAX -->
                    </div>
                    
                    <!-- Botões de Ação -->
                    <div class="d-flex gap-2">
                        <button class="btn btn-primary" onclick="abrirModalNovaFilial()">
                            <i class="fas fa-plus me-2"></i>
                            Nova Filial
                        </button>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Configuração do Modo de Operação (Mesas/Comandas) -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-concierge-bell me-2"></i>
                        Modo de Operação (Atendimento Local)
                    </h5>
                    <p class="text-muted mb-3">Escolha como sua equipe e o salão funcionam.</p>
                    
                    <form id="configModoOperacao">
                        <div class="mb-4">
                            <label class="form-label d-block fw-bold mb-3">Sistema Principal</label>
                            
                            <div class="form-check custom-radio mb-3 p-3 border rounded shadow-sm">
                                <input class="form-check-input ms-1 mt-2" type="radio" name="modo_operacao" id="modoMesas" value="mesas" <?php echo ($modoOperacao === 'mesas') ? 'checked' : ''; ?>>
                                <label class="form-check-label ms-3 w-100" for="modoMesas" style="cursor:pointer;">
                                    <div class="d-flex align-items-center">
                                        <div class="bg-primary bg-opacity-10 p-3 rounded-circle me-3">
                                            <i class="fas fa-chair text-primary fs-4"></i>
                                        </div>
                                        <div>
                                            <strong class="d-block text-dark">Apenas Mesas</strong>
                                            <span class="text-muted small">Gerencie pedidos de clientes associados a mesas físicas no salão.</span>
                                        </div>
                                    </div>
                                </label>
                            </div>
                            
                            <div class="form-check custom-radio mb-3 p-3 border rounded shadow-sm">
                                <input class="form-check-input ms-1 mt-2" type="radio" name="modo_operacao" id="modoComandas" value="comandas" <?php echo ($modoOperacao === 'comandas') ? 'checked' : ''; ?>>
                                <label class="form-check-label ms-3 w-100" for="modoComandas" style="cursor:pointer;">
                                    <div class="d-flex align-items-center">
                                        <div class="bg-info bg-opacity-10 p-3 rounded-circle me-3">
                                            <i class="fas fa-receipt text-info fs-4"></i>
                                        </div>
                                        <div>
                                            <strong class="d-block text-dark">Apenas Comandas</strong>
                                            <span class="text-muted small">Trabalhe com comandas numeradas ou com nomes na porta de entrada ou balcão.</span>
                                        </div>
                                    </div>
                                </label>
                            </div>

                            <div class="form-check custom-radio mb-3 p-3 border rounded shadow-sm">
                                <input class="form-check-input ms-1 mt-2" type="radio" name="modo_operacao" id="modoAmbos" value="ambos" <?php echo ($modoOperacao === 'ambos') ? 'checked' : ''; ?>>
                                <label class="form-check-label ms-3 w-100" for="modoAmbos" style="cursor:pointer;">
                                    <div class="d-flex align-items-center">
                                        <div class="bg-success bg-opacity-10 p-3 rounded-circle me-3">
                                            <i class="fas fa-store text-success fs-4"></i>
                                        </div>
                                        <div>
                                            <strong class="d-block text-dark">Híbrido (Mesas e Comandas)</strong>
                                            <span class="text-muted small">Permite abrir pedidos tanto em Mesas físicas quanto em Comandas avulsas.</span>
                                        </div>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn btn-primary" id="btnSalvarModoOperacao">
                                <i class="fas fa-save me-2"></i>Salvar Modo de Operação
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Configurações WhatsApp -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fab fa-whatsapp me-2"></i>
                        WhatsApp
                    </h5>
                    <p class="text-muted mb-3">Conecte um número de WhatsApp para o sistema avisar clientes (pedidos, cobranças, reservas) e atender pela IA.</p>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <div class="border rounded p-3 h-100" style="border-color: rgba(25,135,84,.45) !important; background: rgba(25,135,84,.06);">
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <strong><i class="fas fa-shield-alt me-1 text-success"></i> API Oficial da Meta (ConextBot)</strong>
                                    <span class="badge bg-success">Recomendado</span>
                                </div>
                                <small class="text-muted d-block">Conexão homologada pela Meta. Sem QR Code e sem risco de perder o número por automação.</small>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="border rounded p-3 h-100" style="border-color: rgba(255,193,7,.6) !important; background: rgba(255,193,7,.08);">
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <strong><i class="fas fa-qrcode me-1 text-warning"></i> WuzAPI (QR Code)</strong>
                                    <span class="badge bg-warning text-dark">Risco de bloqueio</span>
                                </div>
                                <small class="text-muted d-block">Não é um canal oficial. A Meta vem bloqueando esse tipo de conexão, e o número pode ser banido ou perdido.</small>
                            </div>
                        </div>
                    </div>

                    <button class="btn btn-primary" onclick="abrirEscolhaTipoInstancia()">
                        <i class="fas fa-plus me-2"></i>Nova Instância
                    </button>
                    <button class="btn btn-outline-success ms-1" onclick="abrirTutorialMeta()">
                        <i class="fas fa-book-open me-2"></i>Como conectar o número na Meta (passo a passo)
                    </button>
                    
                    <!-- Lista de Instâncias -->
                    <div id="caixasEntradaList" class="mt-3">
                        <!-- Instâncias serão carregadas aqui via AJAX -->
                    </div>
                </div>

                <!-- Configurações Cardápio Online -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-store me-2"></i>
                        Cardápio Online
                    </h5>
                    <p class="text-muted mb-3">Configure seu cardápio online público para clientes fazerem pedidos</p>
                    
                    <?php
                    // Get current cardapio online settings - reload from database to ensure fresh data
                    if ($filial && isset($filial['id'])) {
                        $filialFresh = $db->fetch(
                            "SELECT cardapio_online_ativo, taxa_delivery_fixa, usar_calculo_distancia, raio_entrega_km, tempo_medio_preparo, aceita_pagamento_online, aceita_pagamento_na_hora, logo_url, horario_funcionamento, dominio_cardapio_online 
                             FROM filiais 
                             WHERE id = ? AND tenant_id = ?",
                            [$filial['id'], $tenant['id']]
                        );
                        if ($filialFresh) {
                            $filial = array_merge($filial, $filialFresh);
                        }
                    }
                    
                    $cardapioAtivo = $filial['cardapio_online_ativo'] ?? false;
                    $taxaDeliveryFixa = $filial['taxa_delivery_fixa'] ?? 0;
                    $usarCalculoDistancia = $filial['usar_calculo_distancia'] ?? false;
                    $raioEntrega = $filial['raio_entrega_km'] ?? 5;
                    $tempoPreparo = $filial['tempo_medio_preparo'] ?? 30;
                    $aceitaPagamentoOnline = $filial['aceita_pagamento_online'] ?? true;
                    $aceitaPagamentoNaHora = $filial['aceita_pagamento_na_hora'] ?? true;
                    $logoUrl = $filial['logo_url'] ?? $tenant['logo_url'] ?? '';
                    $dominioPersonalizado = $filial['dominio_cardapio_online'] ?? '';
                    
                    // Parse opening hours - support multiple periods per day
                    try {
                        $horariosFuncionamento = json_decode($filial['horario_funcionamento'] ?? '{}', true);
                        if (json_last_error() !== JSON_ERROR_NONE || empty($horariosFuncionamento) || !is_array($horariosFuncionamento)) {
                            // Default structure with single period
                            $horariosFuncionamento = [
                                'segunda' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                                'terca' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                                'quarta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                                'quinta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                                'sexta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                                'sabado' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                                'domingo' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]]
                            ];
                        } else {
                            // Migrate old format to new format if needed
                            foreach ($horariosFuncionamento as $dia => $configValue) {
                                if (!is_array($configValue)) {
                                    $horariosFuncionamento[$dia] = ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]];
                                } elseif (isset($configValue['inicio']) && isset($configValue['fim']) && !isset($configValue['periodos'])) {
                                    // Old format - convert to new format
                                    $horariosFuncionamento[$dia] = [
                                        'aberto' => $configValue['aberto'] ?? true,
                                        'periodos' => [['inicio' => $configValue['inicio'], 'fim' => $configValue['fim']]]
                                    ];
                                } elseif (!isset($configValue['periodos'])) {
                                    // Ensure periodos exists
                                    $horariosFuncionamento[$dia]['periodos'] = [['inicio' => '08:00', 'fim' => '22:00']];
                                }
                                if (!isset($horariosFuncionamento[$dia]['aberto'])) {
                                    $horariosFuncionamento[$dia]['aberto'] = true;
                                }
                            }
                        }
                    } catch (Exception $e) {
                        error_log("Erro ao processar horarios_funcionamento: " . $e->getMessage());
                        // Fallback to default
                        $horariosFuncionamento = [
                            'segunda' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                            'terca' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                            'quarta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                            'quinta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                            'sexta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                            'sabado' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
                            'domingo' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]]
                        ];
                    }
                    ?>
                    
                    <form id="configCardapioOnline" enctype="multipart/form-data">
                        <div class="row mb-3">
                            <div class="col-md-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="cardapioOnlineAtivo" <?php echo $cardapioAtivo ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="cardapioOnlineAtivo">
                                        <strong>Ativar Cardápio Online</strong>
                                    </label>
                                </div>
                                <small class="text-muted">Quando ativado, seu cardápio ficará disponível publicamente na internet</small>
                            </div>
                        </div>
                        
                        <?php if ($cardapioAtivo): ?>
                        <div class="alert alert-info mb-3">
                            <i class="fas fa-link me-2"></i>
                            <strong>Link do Cardápio:</strong>
                            <?php
                            $cardapioUrl = $config->getAppUrl() . '/index.php?view=cardapio_online&tenant=' . $tenant['id'] . '&filial=' . $filial['id'];
                            if ($dominioPersonalizado) {
                                $cardapioUrl = (strpos($dominioPersonalizado, 'http') === 0 ? '' : 'https://') . $dominioPersonalizado;
                            }
                            ?>
                            <a href="<?php echo htmlspecialchars($cardapioUrl); ?>" target="_blank" class="ms-2">
                                <?php echo htmlspecialchars($cardapioUrl); ?>
                            </a>
                        </div>
                        <?php endif; ?>
                        
                        <div class="row mb-3">
                            <div class="col-md-12">
                                <div class="mb-3">
                                    <label class="form-label">Domínio Personalizado (Opcional)</label>
                                    <input type="text" class="form-control" id="dominioCardapio" 
                                           value="<?php echo htmlspecialchars($dominioPersonalizado); ?>" 
                                           placeholder="Ex: cardapio.estabelecimento.com.br">
                                    <small class="text-muted">Configure um domínio personalizado para seu cardápio. O domínio deve apontar para este servidor.</small>
                                </div>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Logo do Estabelecimento</label>
                                    <div class="d-flex align-items-center gap-3">
                                        <?php if ($logoUrl): ?>
                                            <img src="<?php echo htmlspecialchars($logoUrl); ?>" alt="Logo" style="width: 80px; height: 80px; object-fit: cover; border-radius: 8px; border: 2px solid #ddd;">
                                        <?php else: ?>
                                            <div style="width: 80px; height: 80px; background: #f0f0f0; border-radius: 8px; display: flex; align-items: center; justify-content: center; color: #999;">
                                                <i class="fas fa-image fa-2x"></i>
                                            </div>
                                        <?php endif; ?>
                                        <div class="flex-grow-1">
                                            <input type="file" class="form-control" id="logoUpload" accept="image/*">
                                            <small class="text-muted">Formatos: JPG, PNG, GIF (máx. 2MB)</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Tempo Médio de Preparo (minutos)</label>
                                    <input type="number" class="form-control" id="tempoPreparo" value="<?php echo $tempoPreparo; ?>" min="5" max="120">
                                </div>
                            </div>
                        </div>
                        
                        <hr class="my-4">
                        <h6 class="mb-3">Configurações de Delivery</h6>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Taxa de Entrega Fixa (R$)</label>
                                    <input type="number" class="form-control" id="taxaDeliveryFixa" value="<?php echo number_format($taxaDeliveryFixa, 2, '.', ''); ?>" step="0.01" min="0">
                                    <small class="text-muted">Usada quando cálculo por distância está desativado</small>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Raio de Entrega (km)</label>
                                    <input type="number" class="form-control" id="raioEntrega" value="<?php echo $raioEntrega; ?>" step="0.1" min="1" max="50">
                                </div>
                            </div>
                        </div>
                        
                        <div class="row mb-3">
                            <div class="col-md-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="usarCalculoDistancia" <?php echo $usarCalculoDistancia ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="usarCalculoDistancia">
                                        Usar cálculo automático de distância via webhook
                                    </label>
                                </div>
                                <small class="text-muted">Quando ativado, usa o webhook configurado no sistema para calcular distância e taxa de entrega</small>
                            </div>
                        </div>
                        
                        <hr class="my-4">
                        <h6 class="mb-3">Horários de Funcionamento</h6>
                        <p class="text-muted mb-3">Configure os horários de funcionamento. Você pode adicionar múltiplos períodos por dia (ex: 10h-14h e 18h-22h30).</p>
                        
                        <div id="horariosContainer">
                            <?php
                            $diasSemana = [
                                'segunda' => 'Segunda-feira',
                                'terca' => 'Terça-feira',
                                'quarta' => 'Quarta-feira',
                                'quinta' => 'Quinta-feira',
                                'sexta' => 'Sexta-feira',
                                'sabado' => 'Sábado',
                                'domingo' => 'Domingo'
                            ];
                            foreach ($diasSemana as $diaKey => $diaNome):
                                $horario = $horariosFuncionamento[$diaKey] ?? ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]];
                                $periodos = $horario['periodos'] ?? [['inicio' => '08:00', 'fim' => '22:00']];
                            ?>
                            <div class="card mb-3 horario-dia-card" data-dia="<?php echo $diaKey; ?>">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <h6 class="mb-0"><strong><?php echo $diaNome; ?></strong></h6>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input horario-aberto" type="checkbox" 
                                                   data-dia="<?php echo $diaKey; ?>" 
                                                   <?php echo $horario['aberto'] ? 'checked' : ''; ?>>
                                            <label class="form-check-label">Aberto</label>
                                        </div>
                                    </div>
                                    <div class="periodos-container" data-dia="<?php echo $diaKey; ?>">
                                        <?php foreach ($periodos as $index => $periodo): ?>
                                        <div class="periodo-item mb-2 d-flex align-items-center gap-2">
                                            <input type="time" class="form-control periodo-inicio" 
                                                   data-dia="<?php echo $diaKey; ?>" 
                                                   data-index="<?php echo $index; ?>"
                                                   value="<?php echo htmlspecialchars($periodo['inicio'] ?? '08:00'); ?>"
                                                   <?php echo !$horario['aberto'] ? 'disabled' : ''; ?>
                                                   style="width: 120px;">
                                            <span>até</span>
                                            <input type="time" class="form-control periodo-fim" 
                                                   data-dia="<?php echo $diaKey; ?>" 
                                                   data-index="<?php echo $index; ?>"
                                                   value="<?php echo htmlspecialchars($periodo['fim'] ?? '22:00'); ?>"
                                                   <?php echo !$horario['aberto'] ? 'disabled' : ''; ?>
                                                   style="width: 120px;">
                                            <?php if ($index > 0): ?>
                                            <button type="button" class="btn btn-sm btn-danger remover-periodo" 
                                                    data-dia="<?php echo $diaKey; ?>" 
                                                    data-index="<?php echo $index; ?>"
                                                    <?php echo !$horario['aberto'] ? 'disabled' : ''; ?>>
                                                <i class="fas fa-times"></i>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-primary adicionar-periodo" 
                                            data-dia="<?php echo $diaKey; ?>"
                                            <?php echo !$horario['aberto'] ? 'disabled' : ''; ?>>
                                        <i class="fas fa-plus me-1"></i> Adicionar Período
                                    </button>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        
                        <hr class="my-4">
                        <h6 class="mb-3">Formas de Pagamento</h6>
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="aceitaPagamentoOnline" <?php echo $aceitaPagamentoOnline ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="aceitaPagamentoOnline">
                                        Aceitar Pagamento Online (via Asaas)
                                    </label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" id="aceitaPagamentoNaHora" <?php echo $aceitaPagamentoNaHora ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="aceitaPagamentoNaHora">
                                        Aceitar Pagamento na Hora
                                    </label>
                                </div>
                            </div>
                        </div>
                        
                        <hr class="my-4">
                        <h6 class="mb-3">
                            <i class="fas fa-chart-line me-2"></i>
                            Pixel de Rastreamento
                        </h6>
                        <p class="text-muted mb-3">Configure pixels de rastreamento (Facebook Pixel, Google Analytics, etc.) para medir tráfego e conversões no seu cardápio online</p>
                        
                        <?php
                        // Get pixel code from filial_settings
                        $pixelSetting = $db->fetch(
                            "SELECT setting_value FROM filial_settings WHERE tenant_id = ? AND filial_id = ? AND setting_key = 'pixel_rastreamento'",
                            [$tenant['id'], $filial['id']]
                        );
                        $pixelCode = $pixelSetting['setting_value'] ?? '';
                        ?>
                        
                        <div class="row mb-3">
                            <div class="col-md-12">
                                <label class="form-label">Código do Pixel de Rastreamento</label>
                                <textarea class="form-control" id="pixelRastreamento" rows="8" 
                                          placeholder="Cole aqui o código do pixel (Facebook Pixel, Google Analytics, etc.)&#10;&#10;Exemplo Facebook Pixel:&#10;&lt;script&gt;&#10;!function(f,b,e,v,n,t,s)&#10;{if(f.fbq)return;n=f.fbq=function(){n.callMethod?&#10;n.callMethod.apply(n,arguments):n.queue.push(arguments)};&#10;if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';&#10;n.queue=[];t=b.createElement(e);t.async=!0;&#10;t.src=v;s=b.getElementsByTagName(e)[0];&#10;s.parentNode.insertBefore(t,s)}(window, document,'script',&#10;'https://connect.facebook.net/en_US/fbevents.js');&#10;fbq('init', 'SEU_PIXEL_ID');&#10;fbq('track', 'PageView');&#10;&lt;/script&gt;&#10;&lt;noscript&gt;&lt;img height=&quot;1&quot; width=&quot;1&quot; style=&quot;display:none&quot;&#10;src=&quot;https://www.facebook.com/tr?id=SEU_PIXEL_ID&amp;ev=PageView&amp;noscript=1&quot;&#10;/&gt;&lt;/noscript&gt;"><?php echo htmlspecialchars($pixelCode); ?></textarea>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle me-1"></i>
                                    O código será inserido automaticamente no &lt;head&gt; do cardápio online. Suporta Facebook Pixel, Google Analytics, Google Tag Manager e outros pixels de rastreamento.
                                </small>
                            </div>
                        </div>
                        
                        <div class="d-flex justify-content-end gap-2">
                            <button type="button" class="btn btn-outline-secondary" onclick="previewCardapio()">
                                <i class="fas fa-eye me-2"></i>
                                Visualizar Cardápio
                            </button>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i>
                                Salvar Configurações
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Configurações de Taxa de Entrega por Bairro -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-motorcycle me-2"></i>
                        Taxas de Entrega por Bairro
                    </h5>
                    <p class="text-muted mb-3">Defina valores específicos de tele-entrega para cada bairro. Estes valores serão apresentados ao cliente no momento do fechamento do pedido no Cardápio Online.</p>
                    
                    <form id="formAddBairro" onsubmit="event.preventDefault(); salvarBairro();">
                        <input type="hidden" id="bairroId">
                        <div class="row align-items-end mb-4">
                            <div class="col-md-5">
                                <label class="form-label">Nome do Bairro</label>
                                <input type="text" class="form-control" id="bairroNome" placeholder="Ex: Centro" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Taxa (R$)</label>
                                <input type="number" class="form-control" id="bairroTaxa" step="0.01" min="0" placeholder="0.00" required>
                            </div>
                            <div class="col-md-2 mb-2">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="bairroAtivo" checked>
                                    <label class="form-check-label" for="bairroAtivo">Ativo</label>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <button type="submit" class="btn btn-primary w-100">
                                    <i class="fas fa-plus me-1" id="btnSalvarBairroIcon"></i> <span id="btnSalvarBairroText">Adicionar</span>
                                </button>
                            </div>
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Bairro</th>
                                    <th>Taxa</th>
                                    <th>Status</th>
                                    <th class="text-end">Ações</th>
                                </tr>
                            </thead>
                            <tbody id="listaBairros">
                                <tr><td colspan="4" class="text-center text-muted">Carregando bairros...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Integração GolPay (PIX + FGOL, cashback automático) -->
                <div class="config-card" id="golpay-card">
                    <h5 class="mb-3"><img src="assets/img/golpay-logo.png" alt="GolPay" width="28" height="28" style="border-radius:7px;margin-right:.5rem;vertical-align:middle">GolPay — pagamento com cashback</h5>
                    <p class="text-muted mb-3">Receba por PIX/FGOL via QR Code no fechamento do pedido. O cliente ganha cashback automático e o pedido é baixado sozinho quando o pagamento cai. Você entra na sua conta GolPay e autoriza; nenhuma senha ou chave passa por aqui.</p>
                    <div class="mb-2"><small class="text-muted" id="golpay-status">Verificando...</small></div>
                    <button class="btn btn-success" id="golpay-conectar" onclick="golpayConectar()"><i class="fas fa-link me-2"></i>Conectar com GolPay</button>
                    <button class="btn btn-outline-secondary" id="golpay-desconectar" style="display:none" onclick="golpayDesconectar()">Desconectar</button>
                    <div id="golpay-cats" style="display:none" class="mt-4">
                        <hr>
                        <h6 class="mb-1">Cardápio no marketplace do GolPay</h6>
                        <p class="text-muted small mb-1">Funciona como o seu cardápio online: o que aparece lá (produtos ativos e marcados para exibir no cardápio online, com o cardápio online ligado) aparece na vitrine de delivery do GolPay, com categoria, foto e preço. O que sai do cardápio online sai de lá. Tudo é automático: ao alterar um produto, a vitrine é atualizada em instantes.</p>
                        <p class="small mb-0" id="golpay-menu-status"></p>
                        <hr>
                        <h6 class="mb-1">Cashback por categoria</h6>
                        <p class="text-muted small mb-3">Crie um percentual e marque as categorias que recebem esse cashback. As categorias sem percentual usam o padrão (<span id="golpay-padrao">—</span>%). Em pedidos com várias categorias o cashback é a média ponderada pelo valor de cada item. Máximo de 30%.</p>
                        <div id="golpay-regras"></div>
                        <button type="button" class="btn btn-sm btn-outline-success" onclick="golpayNovaRegra()"><i class="fas fa-plus me-1"></i>Adicionar percentual</button>
                        <div class="mt-3">
                            <button type="button" class="btn btn-sm btn-success" onclick="golpaySalvarCategorias()"><i class="fas fa-save me-1"></i>Salvar</button>
                            <span class="small ms-2" id="golpay-cats-msg"></span>
                        </div>
                    </div>
                </div>
                <script>
                (function () {
                    const url = 'mvc/ajax/golpay.php';
                    const st = document.getElementById('golpay-status');
                    const q = new URLSearchParams(location.search);
                    function atualizar() {
                        fetch(url + '?action=getConfig').then(r => r.json()).then(d => {
                            const on = d.configured && d.config.ativo;
                            st.textContent = on ? 'Conectado a ' + (d.config.establishment_name || 'GolPay') : 'Não conectado.';
                            document.getElementById('golpay-desconectar').style.display = on ? '' : 'none';
                            document.getElementById('golpay-conectar').textContent = on ? 'Reconectar' : 'Conectar com GolPay';
                            if (on) carregarCategorias(); else document.getElementById('golpay-cats').style.display = 'none';
                            statusCardapio(d.menu);
                        }).catch(() => { st.textContent = ''; });
                    }
                    let timerMenu = null;
                    function statusCardapio(m) {
                        const el = document.getElementById('golpay-menu-status');
                        if (!el) return;
                        clearTimeout(timerMenu);
                        if (!m) { el.textContent = ''; return; }
                        const n = m.produtos + (m.produtos === 1 ? ' produto' : ' produtos') + ' na vitrine do GolPay';
                        if (m.pendentes > 0) {
                            el.className = 'small mb-0 text-muted';
                            el.textContent = n + ' · enviando… faltam ' + m.pendentes + ' (o GolPay aceita 100 envios por minuto, então pode levar alguns minutos)';
                            timerMenu = setTimeout(atualizar, 10000);
                        } else {
                            el.className = 'small mb-0 ' + (m.aviso ? 'text-warning' : 'text-success');
                            el.textContent = n + (m.aviso ? ' · aviso: ' + m.aviso : ' · atualizado');
                        }
                    }
                    // ---- Cashback por categoria: regras "percentual + categorias marcadas" ----
                    let catsGolpay = [];   // [{id, nome, produtos}]
                    let regrasGolpay = []; // [{pct: '10', ids: Set<number>}]
                    function msgCats(txt, ok) {
                        const m = document.getElementById('golpay-cats-msg');
                        m.textContent = txt; m.className = 'small ms-2 ' + (ok ? 'text-success' : 'text-danger');
                    }
                    function desenharRegras() {
                        const box = document.getElementById('golpay-regras');
                        box.innerHTML = '';
                        if (!regrasGolpay.length) {
                            const v = document.createElement('div');
                            v.className = 'text-muted small mb-2';
                            v.textContent = 'Nenhum percentual personalizado: todas as categorias usam o padrão.';
                            box.appendChild(v);
                        }
                        regrasGolpay.forEach((r, idx) => {
                            const card = document.createElement('div');
                            card.className = 'border rounded p-3 mb-3';
                            const topo = document.createElement('div');
                            topo.className = 'd-flex align-items-center mb-2 gap-2 flex-wrap';
                            const lbl = document.createElement('span'); lbl.className = 'fw-semibold'; lbl.textContent = 'Cashback de';
                            const inp = document.createElement('input');
                            inp.type = 'number'; inp.min = '0'; inp.max = '30'; inp.step = '0.5'; inp.inputMode = 'decimal';
                            inp.className = 'form-control form-control-sm'; inp.style.width = '90px'; inp.value = r.pct; inp.placeholder = 'ex.: 7,5';
                            inp.addEventListener('input', () => { r.pct = inp.value; });
                            const pc = document.createElement('span'); pc.textContent = '%';
                            const info = document.createElement('span'); info.className = 'text-muted small'; info.textContent = r.ids.size + ' categoria(s)';
                            const rem = document.createElement('button');
                            rem.type = 'button'; rem.className = 'btn btn-sm btn-outline-danger ms-auto'; rem.title = 'Remover este percentual';
                            rem.innerHTML = '<i class="fas fa-trash"></i>';
                            rem.addEventListener('click', () => { regrasGolpay.splice(idx, 1); desenharRegras(); });
                            topo.append(lbl, inp, pc, info, rem);
                            const grade = document.createElement('div'); grade.className = 'd-flex flex-wrap gap-2';
                            catsGolpay.forEach(c => {
                                const outra = regrasGolpay.findIndex((o, k) => k !== idx && o.ids.has(c.id));
                                const marcada = r.ids.has(c.id);
                                const item = document.createElement('label');
                                item.className = 'border rounded px-2 py-1 small d-flex align-items-center gap-1' + (outra >= 0 ? ' text-muted bg-light' : '') + (marcada ? ' border-success bg-success bg-opacity-10' : '');
                                item.style.cursor = outra >= 0 ? 'not-allowed' : 'pointer';
                                if (outra >= 0) item.title = 'Já está em outro percentual';
                                const cb = document.createElement('input'); cb.type = 'checkbox'; cb.checked = marcada; cb.disabled = outra >= 0;
                                cb.addEventListener('change', () => { cb.checked ? r.ids.add(c.id) : r.ids.delete(c.id); desenharRegras(); });
                                const nome = document.createElement('span'); nome.textContent = c.nome;
                                item.append(cb, nome);
                                if (c.produtos === 0) { const z = document.createElement('span'); z.className = 'text-muted'; z.textContent = '(sem produtos)'; item.append(z); }
                                grade.appendChild(item);
                            });
                            card.append(topo, grade); box.appendChild(card);
                        });
                    }
                    async function carregarCategorias() {
                        const d = await fetch(url + '?action=getCategorias').then(r => r.json());
                        if (!d.success) return;
                        document.getElementById('golpay-padrao').textContent = d.padrao ?? '—';
                        catsGolpay = d.categorias.map(c => ({ id: Number(c.id), nome: c.nome, produtos: Number(c.produtos) || 0 }));
                        // Agrupa as categorias que já têm o mesmo percentual numa única regra.
                        const grupos = new Map();
                        d.categorias.forEach(c => {
                            if (c.percentual === null || c.percentual === '') return;
                            const k = String(Number(c.percentual));
                            if (!grupos.has(k)) grupos.set(k, new Set());
                            grupos.get(k).add(Number(c.id));
                        });
                        regrasGolpay = [...grupos.entries()].sort((a, b) => Number(a[0]) - Number(b[0])).map(([pct, ids]) => ({ pct, ids }));
                        desenharRegras();
                        document.getElementById('golpay-cats').style.display = '';
                    }
                    window.golpayNovaRegra = function () { regrasGolpay.push({ pct: '', ids: new Set() }); desenharRegras(); };
                    window.golpaySalvarCategorias = async function () {
                        const dados = {};
                        catsGolpay.forEach(c => { dados[c.id] = ''; }); // quem não está em nenhuma regra volta ao padrão
                        for (const r of regrasGolpay) {
                            if (!r.ids.size) continue;
                            const v = parseFloat(String(r.pct).replace(',', '.'));
                            if (r.pct === '' || isNaN(v) || v < 0 || v > 30) { msgCats('Informe um percentual entre 0 e 30 em cada regra com categorias marcadas.', false); return; }
                            r.ids.forEach(id => { dados[id] = String(v); });
                        }
                        const fd = new FormData(); fd.append('categorias', JSON.stringify(dados));
                        try {
                            const d = await fetch(url + '?action=saveCategorias', { method: 'POST', body: fd }).then(r => r.json());
                            if (d.success) { msgCats('Salvo!', true); await carregarCategorias(); } else msgCats('Erro: ' + d.error, false);
                        } catch (e) { msgCats('Erro ao salvar.', false); }
                    };
                    if (q.get('golpay') === 'erro') alert('GolPay: ' + (q.get('golpay_msg') || 'não foi possível conectar.'));
                    atualizar();
                    let espera = null;
                    // Depois de abrir o GolPay em outra guia, confere o status até concluir (ou a guia fechar / 10 min).
                    function aguardarConexao(guia) {
                        clearInterval(espera);
                        const limite = Date.now() + 10 * 60 * 1000;
                        espera = setInterval(async () => {
                            try {
                                const d = await fetch(url + '?action=getConfig').then(r => r.json());
                                if (d.configured && d.config.ativo) { clearInterval(espera); atualizar(); return; }
                            } catch (e) {}
                            if (Date.now() > limite || (guia && guia.closed)) clearInterval(espera);
                        }, 3000);
                    }
                    window.golpayConectar = async function () {
                        // A guia precisa ser aberta já no clique (depois do fetch o navegador bloquearia o pop-up).
                        const guia = window.open('', '_blank');
                        if (guia) { try { guia.opener = null; guia.document.title = 'GolPay'; guia.document.body.innerHTML = '<p style="font:16px sans-serif;padding:2rem">Abrindo o GolPay…</p>'; } catch (e) {} }
                        try {
                            const d = await fetch(url + '?action=connectUrl').then(r => r.json());
                            if (!d.success) { if (guia) guia.close(); alert('GolPay: ' + d.error); return; }
                            if (guia) { guia.location.href = d.url; aguardarConexao(guia); }
                            else location.href = d.url; // pop-up bloqueado: segue na mesma guia
                        } catch (e) {
                            if (guia) guia.close();
                            alert('GolPay: não foi possível iniciar a conexão.');
                        }
                    };
                    window.golpayDesconectar = async function () {
                        if (!confirm('Desconectar o GolPay? Os pedidos deixam de poder ser cobrados por QR.')) return;
                        const d = await fetch(url + '?action=disable', { method: 'POST' }).then(r => r.json());
                        if (!d.success) alert('GolPay: ' + d.error);
                        atualizar();
                    };
                })();
                </script>

                <!-- Configurações Asaas -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-credit-card me-2"></i>
                        Integração Asaas
                    </h5>
                    <p class="text-muted mb-3">Configure sua integração com o Asaas para emissão de notas fiscais e cobrança de pedidos</p>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Status da Integração</label>
                                <div class="d-flex align-items-center">
                                    <span class="badge bg-success me-2" id="asaas-status-badge">
                                        <i class="fas fa-check-circle me-1"></i>
                                        Configurado
                                    </span>
                                    <button class="btn btn-sm btn-outline-primary" onclick="testarConexaoAsaas()">
                                        <i class="fas fa-plug me-1"></i>
                                        Testar Conexão
                                    </button>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Ambiente</label>
                                <select class="form-select" id="asaas-environment" onchange="atualizarConfiguracaoAsaas()">
                                    <option value="sandbox">Sandbox (Teste)</option>
                                    <option value="production">Produção</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Chave API</label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="asaas-api-key" placeholder="Digite sua chave API do Asaas">
                                    <button class="btn btn-outline-secondary" type="button" onclick="togglePasswordVisibility('asaas-api-key')">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </div>
                                <small id="asaas-api-key-help" class="form-text text-muted">
                                    Obtenha sua chave API em <a href="https://www.asaas.com/" target="_blank">www.asaas.com</a>
                                </small>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Cliente no Asaas</label>
                                <div class="d-flex align-items-center">
                                    <button class="btn btn-outline-primary" type="button" onclick="criarOuBuscarClienteAsaas()" title="Criar ou buscar cliente automaticamente no Asaas">
                                        <i class="fas fa-user-plus me-1"></i>
                                        Criar/Buscar Cliente
                                    </button>
                                    <span class="badge bg-info ms-2" id="asaas-customer-status" style="display: none;">
                                        <i class="fas fa-check-circle me-1"></i>
                                        Cliente configurado
                                    </span>
                                </div>
                                <small class="form-text text-muted">
                                    <i class="fas fa-info-circle me-1"></i>
                                    O cliente será criado automaticamente quando necessário. 
                                    Você pode clicar no botão acima para criar/buscar agora.
                                </small>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="asaas-enabled" onchange="atualizarConfiguracaoAsaas()">
                                    <label class="form-check-label" for="asaas-enabled">
                                        Habilitar integração com Asaas
                                    </label>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <button class="btn btn-success" onclick="salvarConfiguracaoAsaas()">
                                    <i class="fas fa-save me-2"></i>
                                    Salvar Configuração
                                </button>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Informações Fiscais SEFAZ (Direto para Restaurantes/Produtos) -->
                    <hr class="my-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0">
                            <i class="fas fa-file-invoice me-2"></i>
                            Configuração SEFAZ (NFC-e Direta)
                        </h6>
                        <span class="badge bg-primary">Recomendado para Restaurantes</span>
                    </div>
                    <hr class="my-4">
                    <h6 class="mb-3">
                        <i class="fas fa-file-invoice me-2"></i>
                        Configuração SEFAZ (NFe/NFCe)
                    </h6>
                    
                    <div class="row">
                        <div class="col-md-12 mb-4">
                            <div class="card bg-light border-0 shadow-sm">
                                <div class="card-body">
                                    <h6 class="card-title fw-bold text-primary mb-3 small uppercase">
                                        <i class="fas fa-certificate me-2"></i>Certificado Digital A1
                                    </h6>
                                    <div class="row align-items-end">
                                        <div class="col-md-5 mb-3">
                                            <label class="form-label small">Arquivo do Certificado (.pfx ou .p12)</label>
                                            <input type="file" class="form-control" id="certificado-file" accept=".pfx,.p12">
                                        </div>
                                        <div class="col-md-4 mb-3">
                                            <label class="form-label small">Senha do Certificado</label>
                                            <div class="input-group">
                                                <input type="password" class="form-control" id="certificado-senha" placeholder="Sua senha">
                                                <button class="btn btn-outline-secondary" type="button" onclick="togglePasswordVisibility('certificado-senha')">
                                                    <i class="fas fa-eye"></i>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="col-md-3 mb-3">
                                            <button type="button" class="btn btn-primary w-100" onclick="processarCertificadoDigital()">
                                                <i class="fas fa-magic me-1"></i> Extrair Dados
                                            </button>
                                        </div>
                                    </div>
                                    <div id="certificado-status" class="mt-2 small text-muted">
                                        Selecione o arquivo e digite a senha para carregar os dados automaticamente.
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <input type="hidden" id="fiscal-logradouro">
                    <input type="hidden" id="fiscal-numero">
                    <input type="hidden" id="fiscal-complemento">
                    <input type="hidden" id="fiscal-bairro">
                    <input type="hidden" id="fiscal-cidade">
                    <input type="hidden" id="fiscal-uf">
                    <input type="hidden" id="fiscal-cep">
                    <input type="hidden" id="fiscal-ibge">

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">CNPJ</label>
                                <input type="text" class="form-control" id="fiscal-cnpj" placeholder="00.000.000/0000-00" maxlength="18">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Razão Social</label>
                                <input type="text" class="form-control" id="fiscal-razao-social" placeholder="Nome da empresa">
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Nome Fantasia</label>
                                <input type="text" class="form-control" id="fiscal-nome-fantasia" placeholder="Nome comercial">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Inscrição Estadual</label>
                                <input type="text" class="form-control" id="fiscal-inscricao-estadual" placeholder="Inscrição estadual">
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Ambiente de Emissão</label>
                                <select class="form-select" id="fiscal-ambiente">
                                    <option value="1">Produção</option>
                                    <option value="2" selected>Homologação (Testes)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Regime Tributário</label>
                                    <select class="form-select" id="fiscal-regime">
                                        <option value="1">Simples Nacional</option>
                                        <option value="2">Simples Nacional - Excesso de Sublimite</option>
                                        <option value="3">Regime Normal</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card border-0 bg-light mb-3 shadow-sm">
                        <div class="card-body">
                            <h6 class="fw-bold mb-3 text-secondary small text-uppercase">
                                <i class="fas fa-key me-1"></i> Token CSC (Código de Segurança do Contribuinte)
                            </h6>
                            <p class="text-muted small mb-3">Obtido no portal da SEFAZ do seu estado ao cadastrar o emissor de NFC-e.</p>
                            <div class="row">
                                <div class="col-md-9">
                                    <div class="mb-0">
                                        <label class="form-label small">CSC</label>
                                        <input type="text" class="form-control" id="fiscal-csc" placeholder="Ex: C25A6815-2F73-4CA9-9918-4048519870A0">
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="mb-0">
                                        <label class="form-label small">ID do Token</label>
                                        <input type="text" class="form-control" id="fiscal-csc-id" placeholder="Ex: 000001">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card border-0 bg-light mb-3 shadow-sm">
                        <div class="card-body">
                            <h6 class="fw-bold mb-3 text-secondary small text-uppercase">
                                <i class="fas fa-hashtag me-1"></i> Numeração das Notas
                            </h6>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-0">
                                        <label class="form-label small">Próxima Nota (Número)</label>
                                        <input type="number" class="form-control" id="fiscal-proxima-nota" value="1" min="1">
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-0">
                                        <label class="form-label small">Série</label>
                                        <input type="number" class="form-control" id="fiscal-serie" value="1" min="1">
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Emissão Automática NFC-e -->
                    <hr class="my-4">
                    <div class="mb-3">
                        <h6 class="fw-semibold text-secondary mb-2">
                            <i class="fas fa-bolt me-2 text-warning"></i> Emissão Automática de NFC-e
                        </h6>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="fiscal-auto-emitir" checked>
                            <label class="form-check-label" for="fiscal-auto-emitir">
                                Emitir NFC-e automaticamente ao receber pagamento via <strong>PIX</strong> ou <strong>Cartão</strong>
                            </label>
                        </div>
                        <div class="text-muted small mt-1">Quando desativado, a nota fiscal precisará ser emitida manualmente.</div>
                    </div>

                    <!-- Envio Automático para Contador -->
                    <hr class="my-4">
                    <div class="mb-3">
                        <h6 class="fw-semibold text-secondary mb-3">
                            <i class="fas fa-paper-plane me-2 text-primary"></i> Envio Automático para Contador
                        </h6>
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label class="form-label small">E-mail do Contador</label>
                                <input type="email" class="form-control" id="fiscal-contador-email" placeholder="contador@escritorio.com.br">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small">Frequência de Envio</label>
                                <select class="form-select" id="fiscal-contador-frequencia">
                                    <option value="">Desativado</option>
                                    <option value="mensal">Mensal (dia 1º)</option>
                                    <option value="semanal">Semanal (segunda-feira)</option>
                                </select>
                            </div>
                            <div class="col-md-4 d-flex align-items-end">
                                <button class="btn btn-outline-primary btn-sm" onclick="enviarRelatorioManual()">
                                    <i class="fas fa-paper-plane me-1"></i> Enviar Agora (teste)
                                </button>
                            </div>
                        </div>
                        <div id="contador-smtp-section" class="mt-3">
                            <div class="alert alert-info py-2 px-3 mb-3 small">
                                <i class="fas fa-info-circle me-1"></i>
                                Configure o servidor SMTP para envio de e-mail. Deixe em branco para usar a configuração padrão do sistema.
                            </div>
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <label class="form-label small">Servidor SMTP</label>
                                    <input type="text" class="form-control form-control-sm" id="fiscal-smtp-host" placeholder="smtp.gmail.com">
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small">Porta</label>
                                    <input type="number" class="form-control form-control-sm" id="fiscal-smtp-port" placeholder="587">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small">Usuário SMTP</label>
                                    <input type="text" class="form-control form-control-sm" id="fiscal-smtp-user" placeholder="email@gmail.com">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small">Senha SMTP</label>
                                    <input type="password" class="form-control form-control-sm" id="fiscal-smtp-pass" placeholder="Senha ou App Password">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small">E-mail Remetente</label>
                                    <input type="email" class="form-control form-control-sm" id="fiscal-smtp-from" placeholder="nfce@seurestaurante.com.br">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small">Nome Remetente</label>
                                    <input type="text" class="form-control form-control-sm" id="fiscal-smtp-from-name" placeholder="Supremo Lanches">
                                </div>
                            </div>
                        </div>
                        <div id="contador-email-status" class="mt-2"></div>
                    </div>

                    <div class="row mt-3">
                        <div class="col-md-12">
                            <button class="btn btn-success px-4" onclick="salvarConfiguracaoSefaz()">
                                <i class="fas fa-save me-2"></i>
                                Salvar Configuração SEFAZ
                            </button>
                            <button class="btn btn-outline-info ms-2" onclick="testarConexaoSefaz()">
                                <i class="fas fa-plug me-2"></i>
                                Testar Conexão SEFAZ
                            </button>
                        </div>
                    </div>
                    
                </div>

                <!-- Configurações de Sistema -->
                <div class="config-card">
                    <h5 class="mb-3">
                        <i class="fas fa-info-circle me-2"></i>
                        Informações do Sistema
                    </h5>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Versão</label>
                                <input type="text" class="form-control" value="<?php echo $config->get('app.version'); ?>" readonly>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Ambiente</label>
                                <input type="text" class="form-control" value="<?php echo $config->get('app.env'); ?>" readonly>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        // Salvar configurações de aparência
        // Formulário de Informações do Estabelecimento
        const configEstabelecimentoForm = document.getElementById('configEstabelecimento');
        if (configEstabelecimentoForm) {
            configEstabelecimentoForm.addEventListener('submit', function(e) {
                e.preventDefault();
                
                const formData = new FormData();
                formData.append('action', 'salvar_estabelecimento');
                formData.append('nome', document.getElementById('nomeFilial').value);
                formData.append('endereco', document.getElementById('enderecoFilial').value);
                formData.append('telefone', document.getElementById('telefoneFilial').value);
                formData.append('email', document.getElementById('emailFilial').value);
                formData.append('cnpj', document.getElementById('cnpjFilial').value);
                
                Swal.fire({
                    title: 'Salvando...',
                    text: 'Aguarde enquanto salvamos as informações',
                    allowOutsideClick: false,
                    didOpen: () => {
                        Swal.showLoading();
                    }
                });
                
                fetch('mvc/ajax/configuracoes.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        Swal.fire({
                            title: 'Sucesso!',
                            text: data.message || 'Informações do estabelecimento salvas com sucesso!',
                            icon: 'success',
                            confirmButtonText: 'OK'
                        });
                    } else {
                        Swal.fire({
                            title: 'Erro',
                            text: data.message || 'Erro ao salvar informações',
                            icon: 'error',
                            confirmButtonText: 'OK'
                        });
                    }
                })
                .catch(error => {
                    console.error('Erro:', error);
                    Swal.fire('Erro', 'Erro ao salvar informações do estabelecimento', 'error');
                });
            });
        }
        
        document.getElementById('configAparencia').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const corPrimaria = document.getElementById('corPrimaria').value;
            const nomeEstabelecimento = document.getElementById('nomeEstabelecimento').value;
            
            const formData = new FormData();
            formData.append('action', 'salvar_aparencia');
            formData.append('cor_primaria', corPrimaria);
            formData.append('nome_estabelecimento', nomeEstabelecimento);
            
            fetch('index.php?action=configuracoes', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: new URLSearchParams(formData)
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
                console.error('Error:', error);
                Swal.fire('Erro', 'Erro ao salvar configurações', 'error');
            });
        });

        // Salvar configurações de mesas
        document.getElementById('configMesas').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const numeroMesas = document.getElementById('numeroMesas').value;
            const capacidadeMesa = document.getElementById('capacidadeMesa').value;
            
            const formData = new FormData();
            formData.append('action', 'salvar_mesas');
            formData.append('numero_mesas', numeroMesas);
            formData.append('capacidade_mesa', capacidadeMesa);
            
            fetch('index.php?action=configuracoes', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: new URLSearchParams(formData)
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
                console.error('Error:', error);
                Swal.fire('Erro', 'Erro ao salvar configurações', 'error');
            });
        });

        // Salvar Modo de Operação (Mesas/Comandas)
        document.getElementById('configModoOperacao').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const modoOperacao = document.querySelector('input[name="modo_operacao"]:checked').value;
            
            const formData = new FormData();
            formData.append('action', 'salvar_modo_operacao');
            formData.append('modo_operacao', modoOperacao);
            
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso', data.message, 'success');
                    setTimeout(() => location.reload(), 1500);
                } else {
                    Swal.fire('Erro', data.message || 'Erro ao salvar o modo de operação', 'error');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire('Erro', 'Erro ao salvar configurações de modo de operação', 'error');
            });
        });

        function alterarSenha() {
            Swal.fire({
                title: 'Alterar Senha',
                html: `
                    <div class="mb-3">
                        <label class="form-label">Senha Atual</label>
                        <input type="password" class="form-control" id="senhaAtual">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Nova Senha</label>
                        <input type="password" class="form-control" id="novaSenha">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Confirmar Nova Senha</label>
                        <input type="password" class="form-control" id="confirmarSenha">
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Alterar',
                cancelButtonText: 'Cancelar',
                preConfirm: () => {
                    const senhaAtual = document.getElementById('senhaAtual').value;
                    const novaSenha = document.getElementById('novaSenha').value;
                    const confirmarSenha = document.getElementById('confirmarSenha').value;
                    
                    if (!senhaAtual || !novaSenha || !confirmarSenha) {
                        Swal.showValidationMessage('Todos os campos são obrigatórios');
                        return false;
                    }
                    
                    if (novaSenha !== confirmarSenha) {
                        Swal.showValidationMessage('As senhas não coincidem');
                        return false;
                    }
                    
                    return { senhaAtual, novaSenha };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    Swal.fire('Sucesso', 'Senha alterada com sucesso!', 'success');
                }
            });
        }

        function fazerBackup() {
            Swal.fire('Info', 'Funcionalidade de backup será implementada', 'info');
        }

        function restaurarBackup() {
            Swal.fire('Info', 'Funcionalidade de restauração será implementada', 'info');
        }

        // ===== USUÁRIOS FUNCTIONS =====
        
        // Carregar dados ao carregar a página
        document.addEventListener('DOMContentLoaded', function() {
            console.log('Carregando página configurações - versão 4.0 (WuzAPI)');
            carregarUsuarios();
            carregarCaixasEntrada();
        });

        function carregarUsuarios() {
            console.log('🔍 Loading users...');
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: 'action=listar_usuarios'
            })
                .then(response => {
                    console.log('📡 Response received:', response.status);
                    return response.json();
                })
                .then(data => {
                    console.log('📊 Data received:', data);
                    const usuariosList = document.getElementById('usuariosList');
                    
                    if (data.success && data.usuarios.length > 0) {
                        let html = '<div class="table-responsive"><table class="table table-sm">';
                        html += '<thead><tr><th>Nome</th><th>Email</th><th>Tipo</th><th>Cargo</th><th>Status</th><th>Ações</th></tr></thead><tbody>';
                        
                        data.usuarios.forEach(usuario => {
                            console.log('Processing user:', usuario);
                            
                            const isAdminPrincipal = usuario.tipo_usuario === 'admin' && usuario.id == 1;
                            const statusText = usuario.ativo ? 'Ativo' : 'Inativo';
                            const statusClass = usuario.ativo ? 'bg-success' : 'bg-danger';
                            const actionStatusText = usuario.ativo ? 'Desativar' : 'Ativar';
                            const actionStatusIcon = usuario.ativo ? 'fa-user-slash' : 'fa-user-check';
                            
                            // Ensure usuario.id is a valid number
                            const usuarioId = parseInt(usuario.id);
                            console.log('User ID parsed:', usuarioId, 'from:', usuario.id);
                            
                            if (isNaN(usuarioId) || usuarioId <= 0) {
                                console.error('Invalid usuario ID:', usuario.id, usuario);
                                return; // Skip this user
                            }
                            
                            html += `
                                <tr>
                                    <td>${usuario.nome}</td>
                                    <td>${usuario.email || '-'}</td>
                                    <td>${usuario.tipo_usuario}</td>
                                    <td>${usuario.cargo || '-'}</td>
                                    <td>
                                        <span class="badge ${statusClass}">
                                            ${statusText}
                                        </span>
                                    </td>
                                    <td>
                                        <div class="btn-group btn-group-sm" role="group">
                                            <button class="btn btn-outline-primary" onclick="editarUsuario(${usuarioId})" title="Editar">
                                                <i class="fas fa-edit"></i>
                                            </button>
                                        ${!isAdminPrincipal ? `
                                            <button class="btn btn-outline-${usuario.ativo ? 'warning' : 'success'}" onclick="alterarStatusUsuario(${usuarioId}, '${usuario.ativo ? 'true' : 'false'}')" title="${actionStatusText}">
                                                <i class="fas ${actionStatusIcon}"></i>
                                            </button>
                                                <button class="btn btn-outline-danger" onclick="deletarUsuario(${usuarioId}, '${usuario.nome.replace(/'/g, "\\'")}')" title="Deletar">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            ` : `
                                                <button class="btn btn-outline-secondary" disabled title="Usuário protegido">
                                                    <i class="fas fa-shield-alt"></i>
                                                </button>
                                            `}
                                        </div>
                                    </td>
                                </tr>
                            `;
                        });
                        
                        html += '</tbody></table></div>';
                        usuariosList.innerHTML = html;
                    } else {
                        usuariosList.innerHTML = '<p class="text-muted">Nenhum usuário cadastrado.</p>';
                    }
                })
                .catch(error => {
                    console.error('Erro:', error);
                    document.getElementById('usuariosList').innerHTML = '<p class="text-danger">Erro ao carregar usuários.</p>';
                });
        }


        function abrirModalNovoUsuario() {
            Swal.fire({
                title: 'Novo Usuário',
                html: `
                    <div class="mb-3">
                        <label class="form-label">Nome *</label>
                        <input type="text" class="form-control" id="nomeUsuario" placeholder="Nome completo">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Email</label>
                        <input type="email" class="form-control" id="emailUsuario" placeholder="email@exemplo.com">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Telefone</label>
                        <input type="text" class="form-control" id="telefoneUsuario" placeholder="11999999999">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Tipo de Usuário</label>
                        <select class="form-control" id="tipoUsuario">
                            <option value="admin">Administrador</option>
                            <option value="cozinha">Cozinha</option>
                            <option value="garcom">Garçom</option>
                            <option value="caixa">Caixa</option>
                            <option value="entregador">Entregador</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">CPF</label>
                        <input type="text" class="form-control" id="cpfUsuario" placeholder="000.000.000-00">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">CNPJ</label>
                        <input type="text" class="form-control" id="cnpjUsuario" placeholder="00.000.000/0000-00">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Endereço</label>
                        <textarea class="form-control" id="enderecoUsuario" placeholder="Endereço completo"></textarea>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Criar Usuário',
                cancelButtonText: 'Cancelar',
                preConfirm: () => {
                    const nome = document.getElementById('nomeUsuario').value;
                    const email = document.getElementById('emailUsuario').value;
                    const telefone = document.getElementById('telefoneUsuario').value;
                    const tipoUsuario = document.getElementById('tipoUsuario').value;
                    const cpf = document.getElementById('cpfUsuario').value;
                    const cnpj = document.getElementById('cnpjUsuario').value;
                    const endereco = document.getElementById('enderecoUsuario').value;
                    
                    if (!nome) {
                        Swal.showValidationMessage('Nome é obrigatório');
                        return false;
                    }
                    
                    return { nome, email, telefone, tipo_usuario: tipoUsuario, cpf, cnpj, endereco };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    criarUsuario(result.value);
                }
            });
        }

        function criarUsuario(dados) {
            const formData = new FormData();
            formData.append('nome', dados.nome);
            formData.append('email', dados.email);
            formData.append('telefone', dados.telefone);
            formData.append('tipo_usuario', dados.tipo_usuario);
            formData.append('cpf', dados.cpf);
            formData.append('cnpj', dados.cnpj);
            formData.append('endereco', dados.endereco);

            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: `action=criar_usuario&${new URLSearchParams(formData).toString()}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso', 'Usuário criado com sucesso!', 'success').then(() => {
                        carregarUsuarios(); // Recarregar lista de usuários
                    });
                } else {
                    Swal.fire('Erro', data.message, 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao criar usuário', 'error');
            });
        }

        function abrirModalBuscarCliente() {
            Swal.fire({
                title: 'Buscar Cliente',
                html: `
                    <div class="mb-3">
                        <label class="form-label">Termo de busca</label>
                        <input type="text" class="form-control" id="termoBusca" placeholder="Nome, telefone, CPF ou email">
                    </div>
                    <div id="resultadosBusca" class="mt-3" style="max-height: 300px; overflow-y: auto;">
                        <!-- Resultados serão carregados aqui -->
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Buscar',
                cancelButtonText: 'Cancelar',
                didOpen: () => {
                    // Adicionar evento de busca em tempo real
                    document.getElementById('termoBusca').addEventListener('input', function() {
                        const termo = this.value.trim();
                        if (termo.length >= 2) {
                            buscarClientes(termo);
                        } else {
                            document.getElementById('resultadosBusca').innerHTML = '';
                        }
                    });
                }
            });
        }

        function buscarClientes(termo) {
            const formData = new FormData();
            formData.append('termo', termo);

            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `action=buscar_cliente&${new URLSearchParams(formData).toString()}`
            })
            .then(response => response.json())
            .then(data => {
                const resultadosDiv = document.getElementById('resultadosBusca');
                
                if (data.success && data.clientes.length > 0) {
                    let html = '<h6>Resultados:</h6>';
                    data.clientes.forEach(cliente => {
                        html += `
                            <div class="card mb-2 p-2">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <strong>${cliente.nome}</strong><br>
                                        <small class="text-muted">
                                            ${cliente.telefone ? 'Tel: ' + cliente.telefone : ''}
                                            ${cliente.cpf ? ' | CPF: ' + cliente.cpf : ''}
                                            ${cliente.email ? ' | Email: ' + cliente.email : ''}
                                        </small>
                                    </div>
                                    <button class="btn btn-sm btn-primary" onclick="selecionarCliente(${cliente.id})">
                                        Selecionar
                                    </button>
                                </div>
                            </div>
                        `;
                    });
                    resultadosDiv.innerHTML = html;
                } else {
                    resultadosDiv.innerHTML = '<p class="text-muted">Nenhum cliente encontrado.</p>';
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                document.getElementById('resultadosBusca').innerHTML = '<p class="text-danger">Erro ao buscar clientes.</p>';
            });
        }

        function selecionarCliente(clienteId) {
            // Implementar ação quando cliente é selecionado
            Swal.fire('Sucesso', 'Cliente selecionado!', 'success');
        }

        function editarUsuario(usuarioId) {
            console.log('✏️ Edit user clicked:', usuarioId);
            
            // Validate usuarioId
            if (!usuarioId || usuarioId <= 0 || isNaN(usuarioId)) {
                console.error('❌ Invalid user ID:', usuarioId);
                Swal.fire('Erro', 'ID do usuário inválido', 'error');
                return;
            }
            
            // Buscar dados do usuário
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: `action=buscar_usuario&usuario_id=${usuarioId}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const usuario = data.usuario;
                    
                    Swal.fire({
                        title: 'Editar Usuário',
                        html: `
                            <div class="mb-3">
                                <label class="form-label">Nome *</label>
                                <input type="text" class="form-control" id="editNomeUsuario" value="${usuario.nome}" placeholder="Nome completo">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Email</label>
                                <input type="email" class="form-control" id="editEmailUsuario" value="${usuario.email || ''}" placeholder="email@exemplo.com">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Telefone</label>
                                <input type="text" class="form-control" id="editTelefoneUsuario" value="${usuario.telefone || ''}" placeholder="11999999999">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Tipo de Usuário</label>
                                <select class="form-control" id="editTipoUsuario">
                                    <option value="admin" ${usuario.tipo_usuario === 'admin' ? 'selected' : ''}>Administrador</option>
                                    <option value="cozinha" ${usuario.tipo_usuario === 'cozinha' ? 'selected' : ''}>Cozinha</option>
                                    <option value="garcom" ${usuario.tipo_usuario === 'garcom' ? 'selected' : ''}>Garçom</option>
                                    <option value="caixa" ${usuario.tipo_usuario === 'caixa' ? 'selected' : ''}>Caixa</option>
                                    <option value="entregador" ${usuario.tipo_usuario === 'entregador' ? 'selected' : ''}>Entregador</option>
                                    <option value="cliente" ${usuario.tipo_usuario === 'cliente' ? 'selected' : ''}>Cliente</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">CPF</label>
                                <input type="text" class="form-control" id="editCpfUsuario" value="${usuario.cpf || ''}" placeholder="000.000.000-00">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">CNPJ</label>
                                <input type="text" class="form-control" id="editCnpjUsuario" value="${usuario.cnpj || ''}" placeholder="00.000.000/0000-00">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Endereço</label>
                                <textarea class="form-control" id="editEnderecoUsuario" placeholder="Endereço completo">${usuario.endereco_completo || ''}</textarea>
                            </div>
                        `,
                        showCancelButton: true,
                        confirmButtonText: 'Salvar Alterações',
                        cancelButtonText: 'Cancelar',
                        preConfirm: () => {
                            const nome = document.getElementById('editNomeUsuario').value;
                            const email = document.getElementById('editEmailUsuario').value;
                            const telefone = document.getElementById('editTelefoneUsuario').value;
                            const tipoUsuario = document.getElementById('editTipoUsuario').value;
                            const cpf = document.getElementById('editCpfUsuario').value;
                            const cnpj = document.getElementById('editCnpjUsuario').value;
                            const endereco = document.getElementById('editEnderecoUsuario').value;
                            
                            if (!nome) {
                                Swal.showValidationMessage('Nome é obrigatório');
                                return false;
                            }
                            
                            return { 
                                usuario_id: usuarioId,
                                nome, email, telefone, tipo_usuario: tipoUsuario, cpf, cnpj, endereco 
                            };
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            salvarEdicaoUsuario(result.value);
                        }
                    });
                } else {
                    Swal.fire('Erro', data.message, 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao carregar dados do usuário', 'error');
            });
        }

        function salvarEdicaoUsuario(dados) {
            const formData = new FormData();
            formData.append('usuario_id', dados.usuario_id);
            formData.append('nome', dados.nome);
            formData.append('email', dados.email);
            formData.append('telefone', dados.telefone);
            formData.append('tipo_usuario', dados.tipo_usuario);
            formData.append('cpf', dados.cpf);
            formData.append('cnpj', dados.cnpj);
            formData.append('endereco', dados.endereco);

            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: `action=editar_usuario&${new URLSearchParams(formData).toString()}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso', 'Usuário atualizado com sucesso!', 'success').then(() => {
                        carregarUsuarios(); // Recarregar lista de usuários
                    });
                } else {
                    Swal.fire('Erro', data.message, 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao atualizar usuário', 'error');
            });
        }

        function alterarStatusUsuario(usuarioId, statusAtual) {
            console.log('🔄 Change status clicked:', usuarioId, 'Current status:', statusAtual, 'Type:', typeof statusAtual);
            
            // Convert string to boolean if needed
            let statusBoolean;
            if (typeof statusAtual === 'string') {
                statusBoolean = statusAtual === 'true';
            } else {
                statusBoolean = Boolean(statusAtual);
            }
            
            const novoStatus = !statusBoolean;
            const acao = novoStatus ? 'ativar' : 'desativar';
            const confirmacao = novoStatus ? 'ativar' : 'desativar';
            
            // Validate usuarioId
            if (!usuarioId || usuarioId <= 0 || isNaN(usuarioId)) {
                console.error('❌ Invalid user ID:', usuarioId);
                Swal.fire('Erro', 'ID do usuário inválido', 'error');
                return;
            }
            
            Swal.fire({
                title: 'Confirmar Ação',
                text: `Deseja ${acao} este usuário?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: `Sim, ${acao}`,
                cancelButtonText: 'Cancelar',
                confirmButtonColor: novoStatus ? '#28a745' : '#dc3545'
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('usuario_id', usuarioId);
                    formData.append('novo_status', novoStatus ? 'true' : 'false');

                    fetch('mvc/ajax/configuracoes.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: `action=alterar_status_usuario&${new URLSearchParams(formData).toString()}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Sucesso', data.message, 'success').then(() => {
                                carregarUsuarios(); // Recarregar lista de usuários
                            });
                        } else {
                            Swal.fire('Erro', data.message, 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro:', error);
                        Swal.fire('Erro', 'Erro ao alterar status do usuário', 'error');
                    });
                }
            });
        }

        function deletarUsuario(usuarioId, nomeUsuario) {
            console.log('🗑️ Delete user clicked:', usuarioId, 'Name:', nomeUsuario);
            
            // Validate usuarioId
            if (!usuarioId || usuarioId <= 0 || isNaN(usuarioId)) {
                console.error('❌ Invalid user ID:', usuarioId);
                Swal.fire('Erro', 'ID do usuário inválido', 'error');
                return;
            }
            
            Swal.fire({
                title: 'Confirmar Exclusão',
                html: `Deseja realmente deletar o usuário <strong>${nomeUsuario}</strong>?<br><br>
                       <small class="text-danger">Esta ação não pode ser desfeita!</small>`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sim, deletar',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#dc3545'
            }).then((result) => {
                if (result.isConfirmed) {
                    const formData = new FormData();
                    formData.append('usuario_id', usuarioId);

                    fetch('mvc/ajax/configuracoes.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: `action=deletar_usuario&${new URLSearchParams(formData).toString()}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Sucesso', data.message, 'success').then(() => {
                                carregarUsuarios(); // Recarregar lista de usuários
                            });
                        } else {
                            Swal.fire('Erro', data.message, 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro:', error);
                        Swal.fire('Erro', 'Erro ao deletar usuário', 'error');
                    });
                }
            });
        }


        function abrirModalBuscarClienteOld() {
            Swal.fire({
                title: 'Buscar Cliente',
                html: `
                    <div class="mb-3">
                        <label class="form-label">Telefone do Cliente</label>
                        <input type="text" class="form-control" id="telefoneCliente" placeholder="11999999999">
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Buscar',
                cancelButtonText: 'Cancelar',
                preConfirm: () => {
                    const telefone = document.getElementById('telefoneCliente').value;
                    
                    if (!telefone) {
                        Swal.showValidationMessage('Telefone é obrigatório');
                        return false;
                    }
                    
                    return { telefone };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    buscarCliente(result.value.telefone);
                }
            });
        }

        function buscarCliente(telefone) {
            fetch(`mvc/ajax/auth.php?action=buscar_cliente&telefone=${telefone}`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        Swal.fire({
                            title: 'Cliente Encontrado',
                            html: `
                                <div class="text-start">
                                    <p><strong>Nome:</strong> ${data.cliente.nome || 'Não informado'}</p>
                                    <p><strong>Telefone:</strong> ${data.cliente.telefone}</p>
                                    <p><strong>Email:</strong> ${data.cliente.email || 'Não informado'}</p>
                                    <p><strong>CPF:</strong> ${data.cliente.cpf || 'Não informado'}</p>
                                    <p><strong>Endereços:</strong> ${data.cliente.enderecos || 'Nenhum'}</p>
                                </div>
                            `,
                            showConfirmButton: true,
                            confirmButtonText: 'Fechar'
                        });
                    } else {
                        Swal.fire('Cliente não encontrado', 'Este telefone não está cadastrado no sistema', 'info');
                    }
                })
                .catch(error => {
                    console.error('Erro:', error);
                    Swal.fire('Erro', 'Erro ao buscar cliente', 'error');
                });
        }

        // ===== WUZAPI FUNCTIONS =====

        const TENANT_BUSINESS_NAME = <?php echo json_encode($tenant['nome'] ?? 'Meu estabelecimento'); ?>;

        function htmlCamposPromptIA(prefix = '', values = {}) {
            const assistantName = values.assistant_name || 'Assistente';
            const businessName = values.business_name || TENANT_BUSINESS_NAME;
            const tone = values.tone || 'amigavel';
            const custom = values.custom_instructions || '';
            const ignoreStock = !!values.ignore_stock;

            return `
                <hr class="my-3">
                <h6 class="mb-2"><i class="fas fa-robot me-1"></i> Personalização da IA (WhatsApp)</h6>
                <p class="text-muted small mb-3">Defina como a IA se apresenta e atende seus clientes no WhatsApp.</p>
                <div class="mb-3 text-start">
                    <label class="form-label">Nome da assistente</label>
                    <input type="text" class="form-control" id="${prefix}aiAssistantName" value="${assistantName}" placeholder="ex: Ana, Bia, Assistente Divino">
                </div>
                <div class="mb-3 text-start">
                    <label class="form-label">Nome do estabelecimento</label>
                    <input type="text" class="form-control" id="${prefix}aiBusinessName" value="${businessName}" placeholder="ex: Meu Restaurante">
                </div>
                <div class="mb-3 text-start">
                    <label class="form-label">Tom de atendimento</label>
                    <select class="form-select" id="${prefix}aiTone">
                        <option value="amigavel" ${tone === 'amigavel' ? 'selected' : ''}>Amigável</option>
                        <option value="formal" ${tone === 'formal' ? 'selected' : ''}>Formal</option>
                        <option value="descontraido" ${tone === 'descontraido' ? 'selected' : ''}>Descontraído</option>
                        <option value="profissional" ${tone === 'profissional' ? 'selected' : ''}>Profissional</option>
                    </select>
                </div>
                <div class="mb-3 text-start">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="${prefix}aiIgnoreStock" ${ignoreStock ? 'checked' : ''}>
                        <label class="form-check-label" for="${prefix}aiIgnoreStock">
                            <strong>Ignorar estoque</strong>
                        </label>
                    </div>
                    <small class="form-text text-muted">
                        Desligado: a IA respeita o estoque ao informar produtos e lançar pedidos.<br>
                        Ligado: ignora estoque e aceita qualquer item do cardápio.
                    </small>
                </div>
                <div class="mb-2 text-start">
                    <label class="form-label">Instruções adicionais</label>
                    <textarea class="form-control" id="${prefix}aiCustomInstructions" rows="4" placeholder="Ex: Sempre ofereça delivery. Mencione que aceitamos Pix. Horário: 18h às 23h.">${custom}</textarea>
                    <small class="form-text text-muted">Regras extras: horário, delivery, formas de pagamento, promoções fixas, etc.</small>
                </div>
            `;
        }

        function lerCamposPromptIA(prefix = '') {
            return {
                ai_assistant_name: document.getElementById(prefix + 'aiAssistantName')?.value || '',
                ai_business_name: document.getElementById(prefix + 'aiBusinessName')?.value || '',
                ai_tone: document.getElementById(prefix + 'aiTone')?.value || 'amigavel',
                ai_custom_instructions: document.getElementById(prefix + 'aiCustomInstructions')?.value || '',
                ai_ignore_stock: document.getElementById(prefix + 'aiIgnoreStock')?.checked ? '1' : '0'
            };
        }


        // ===== WHATSAPP: ESCOLHA DO TIPO, API OFICIAL (META) VIA CONEXTBOT E TUTORIAL =====

        const CONEXTBOT_URL_PADRAO = 'https://app.conext.click/api/v1';
        const TEMPLATE_SUGERIDO = 'Olá! Mensagem do nosso atendimento:\n\n{{1}}\n\nResponda esta mensagem para falar com a gente.';

        function escHtml(t) {
            return String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        }

        function avisoWuzApiHtml() {
            return `
                <div class="alert alert-warning text-start" style="font-size:.9rem;">
                    <strong><i class="fas fa-exclamation-triangle"></i> Atenção: você pode perder o número.</strong><br>
                    O WuzAPI conecta como o WhatsApp Web (QR Code), que <b>não é um canal oficial</b>. A Meta está bloqueando
                    esse tipo de conexão e o número pode ser <b>banido ou perdido de forma definitiva</b>. Se usar, prefira um
                    número secundário, nunca o principal do negócio. Para o número principal, use a
                    <b>API Oficial da Meta</b>.
                </div>`;
        }

        function abrirEscolhaTipoInstancia() {
            Swal.fire({
                title: 'Como você quer conectar o WhatsApp?',
                width: 720,
                showConfirmButton: false,
                showCloseButton: true,
                html: `
                    <div class="row g-3 text-start">
                        <div class="col-md-6">
                            <div class="border rounded p-3 h-100 d-flex flex-column" style="border-color: rgba(25,135,84,.6) !important;">
                                <div class="mb-2"><span class="badge bg-success">Recomendado</span></div>
                                <h6 class="mb-1"><i class="fas fa-shield-alt text-success"></i> API Oficial da Meta</h6>
                                <p class="small text-muted flex-grow-1 mb-3">Pelo ConextBot. Número verificado, sem QR Code, sem risco de bloqueio por automação. Precisa de um plano no ConextBot e de uma chave de API.</p>
                                <button class="btn btn-success w-100 mb-2" onclick="Swal.close(); abrirModalConextBot();">Usar API Oficial</button>
                                <button class="btn btn-outline-success btn-sm w-100" onclick="Swal.close(); abrirTutorialMeta();"><i class="fas fa-book-open"></i> Ver o passo a passo</button>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="border rounded p-3 h-100 d-flex flex-column" style="border-color: rgba(255,193,7,.7) !important;">
                                <div class="mb-2"><span class="badge bg-warning text-dark">Risco de bloqueio</span></div>
                                <h6 class="mb-1"><i class="fas fa-qrcode text-warning"></i> WuzAPI (QR Code)</h6>
                                <p class="small text-muted flex-grow-1 mb-3">Conecta lendo um QR Code, como o WhatsApp Web. A Meta está bloqueando essas conexões e <b>você pode perder o número</b>.</p>
                                <button class="btn btn-outline-warning w-100" onclick="Swal.close(); abrirModalNovaCaixaEntrada();">Usar WuzAPI mesmo assim</button>
                            </div>
                        </div>
                    </div>`
            });
        }

        function camposTemplateHtml(prefix, cfg) {
            cfg = cfg || {};
            return `
                <div class="mb-3 text-start">
                    <label class="form-label">URL da API <small class="text-muted">(deixe como está)</small></label>
                    <input type="text" class="form-control" id="${prefix}BaseUrl" value="${escHtml(cfg.base_url || CONEXTBOT_URL_PADRAO)}">
                </div>
                <div class="row g-2 mb-1 text-start">
                    <div class="col-8">
                        <label class="form-label">Template padrão <small class="text-muted">(opcional)</small></label>
                        <input type="text" class="form-control" id="${prefix}Template" placeholder="ex: aviso_geral" value="${escHtml(cfg.template_padrao || '')}">
                    </div>
                    <div class="col-4">
                        <label class="form-label">Idioma</label>
                        <input type="text" class="form-control" id="${prefix}Idioma" value="${escHtml(cfg.idioma || 'pt_BR')}">
                    </div>
                </div>
                <small class="form-text text-muted d-block text-start mb-2">
                    A Meta só deixa o sistema escrever livremente até 24h depois da última mensagem do cliente. Para avisar primeiro
                    (cobrança, pedido pronto...), é preciso um <b>template aprovado</b> com uma variável <code>{{1}}</code> no corpo:
                    informe o nome dele aqui e o sistema passa a usá-lo quando o texto livre for recusado.
                </small>`;
        }

        function abrirModalConextBot() {
            Swal.fire({
                title: 'Nova Instância · API Oficial da Meta',
                width: 680,
                html: `
                    <div class="alert alert-light border text-start small">
                        Ainda não tem a chave? <a href="#" onclick="abrirTutorialMeta(); return false;">Veja o passo a passo</a>
                        (criar conta em <b>app.conext.click</b>, contratar o plano em Faturamento, conectar o número na Meta e gerar a API Key).
                    </div>
                    <div class="mb-3 text-start">
                        <label class="form-label">Nome da instância</label>
                        <input type="text" class="form-control" id="cbNome" placeholder="ex: atendimento_oficial">
                    </div>
                    <div class="mb-3 text-start">
                        <label class="form-label">Número do WhatsApp (o mesmo conectado na Meta)</label>
                        <input type="text" class="form-control" id="cbNumero" placeholder="5554999999999">
                    </div>
                    <div class="mb-3 text-start">
                        <label class="form-label">Chave da API (API Key)</label>
                        <input type="password" class="form-control" id="cbChave" placeholder="cxk_..." autocomplete="off">
                        <small class="form-text text-muted">Gerada em app.conext.click &gt; <b>API e templates</b> &gt; clique no número &gt; aba <b>API Keys</b> &gt; <b>Nova Key</b>. Ela aparece uma única vez.</small>
                    </div>
                    ${camposTemplateHtml('cb', {})}
                    ${htmlCamposPromptIA('cbIa')}
                `,
                showCancelButton: true,
                confirmButtonText: 'Criar instância',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#198754',
                preConfirm: () => {
                    const v = id => (document.getElementById(id) || {}).value || '';
                    if (!v('cbNome').trim() || !v('cbNumero').trim() || !v('cbChave').trim()) {
                        Swal.showValidationMessage('Nome, número e chave da API são obrigatórios');
                        return false;
                    }
                    if (!/^cxk_/.test(v('cbChave').trim())) {
                        Swal.showValidationMessage('A chave deve começar com "cxk_"');
                        return false;
                    }
                    return {
                        action: 'criar_caixa_entrada_conextbot',
                        instance_name: v('cbNome').trim(),
                        phone_number: v('cbNumero').trim(),
                        api_key: v('cbChave').trim(),
                        base_url: v('cbBaseUrl').trim(),
                        template_padrao: v('cbTemplate').trim(),
                        idioma: v('cbIdioma').trim(),
                        ...lerCamposPromptIA('cbIa')
                    };
                }
            }).then(r => { if (r.isConfirmed) postConextBot(r.value, 'Instância criada! Clique em "Testar chave" e depois em "Enviar" com o seu número para conferir.'); });
        }

        function configurarConextBot(instanceId) {
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                body: 'action=listar_caixas_entrada'
            }).then(r => r.json()).then(data => {
                const inst = (data.instances || []).find(i => Number(i.id) === Number(instanceId));
                if (!inst || !inst.conextbot) { Swal.fire('Erro', 'Instância não encontrada', 'error'); return; }
                Swal.fire({
                    title: 'Configurar API Oficial · ' + escHtml(inst.instance_name),
                    width: 640,
                    html: `
                        <div class="mb-3 text-start">
                            <label class="form-label">Chave da API</label>
                            <input type="password" class="form-control" id="cfChave" placeholder="Deixe em branco para manter (${escHtml(inst.conextbot.chave_final)})" autocomplete="off">
                        </div>
                        ${camposTemplateHtml('cf', inst.conextbot)}
                    `,
                    showCancelButton: true,
                    confirmButtonText: 'Salvar',
                    cancelButtonText: 'Cancelar',
                    confirmButtonColor: '#198754',
                    preConfirm: () => {
                        const v = id => (document.getElementById(id) || {}).value || '';
                        const chave = v('cfChave').trim();
                        if (chave && !/^cxk_/.test(chave)) { Swal.showValidationMessage('A chave deve começar com "cxk_"'); return false; }
                        return { action: 'salvar_conextbot', instance_id: instanceId, api_key: chave, base_url: v('cfBaseUrl').trim(), template_padrao: v('cfTemplate').trim(), idioma: v('cfIdioma').trim() };
                    }
                }).then(r => { if (r.isConfirmed) postConextBot(r.value, 'Configuração salva.'); });
            });
        }

        function postConextBot(payload, mensagemOk) {
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                body: new URLSearchParams(payload).toString()
            }).then(r => r.text()).then(t => {
                let d; try { d = JSON.parse(t); } catch (e) { Swal.fire('Erro', 'Resposta inválida do servidor.', 'error'); return; }
                if (d.success) { Swal.fire('Pronto', mensagemOk, 'success'); carregarCaixasEntrada(); }
                else { Swal.fire('Erro', d.message || d.error || 'Não foi possível salvar', 'error'); }
            }).catch(() => Swal.fire('Erro', 'Falha de conexão', 'error'));
        }

        function copiarTexto(texto, btn) {
            const ok = () => { if (btn) { const o = btn.innerHTML; btn.innerHTML = '<i class="fas fa-check"></i> Copiado'; setTimeout(() => btn.innerHTML = o, 1500); } };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(texto).then(ok); return; }
            const ta = document.createElement('textarea'); ta.value = texto; document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); ok(); } catch (e) {} ta.remove();
        }

        // Cria no número (via API do ConextBot) o template padrão e envia para aprovação da Meta
        function criarTemplatePadrao(instanceId) {
            Swal.fire({
                title: 'Criar o template padrão?',
                html: `<div class="text-start small">
                    A Meta só deixa o sistema falar <b>primeiro</b> com o cliente (cobrança, aviso de pedido, reserva...) usando um <b>template aprovado</b>.
                    Isto cria o template <code>aviso_geral</code> (categoria Utilidade, português) com este texto e o envia para a Meta analisar:
                    <pre class="border rounded p-2 mt-2 mb-2" style="white-space:pre-wrap; background:rgba(127,127,127,.1);">${escHtml(TEMPLATE_SUGERIDO)}</pre>
                    A análise leva de <b>algumas horas a 72h</b>, e a Meta pode mudar a categoria. Se o template já existir, ele só é definido como padrão.
                </div>`,
                showCancelButton: true,
                confirmButtonText: 'Criar e enviar para a Meta',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#198754',
                showLoaderOnConfirm: true,
                allowOutsideClick: () => !Swal.isLoading(),
                preConfirm: () => fetch('mvc/ajax/configuracoes.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: new URLSearchParams({ action: 'criar_template_conextbot', instance_id: instanceId, nome: 'aviso_geral' }).toString()
                }).then((r) => r.json()).then((d) => {
                    if (!d.success) throw new Error(d.message || d.error || 'Não foi possível criar o template');
                    return d;
                }).catch((e) => { Swal.showValidationMessage(e.message); return false; })
            }).then((r) => {
                if (r.isConfirmed && r.value) { Swal.fire({ icon: 'success', title: r.value.criado ? 'Enviado para a Meta' : 'Template padrão definido', text: r.value.message }); carregarCaixasEntrada(); }
            });
        }

        function abrirTutorialMeta() {
            const passo = (n, titulo, corpo) => `
                <div class="d-flex gap-3 mb-3 text-start">
                    <div class="flex-shrink-0 rounded-circle bg-success text-white d-flex align-items-center justify-content-center fw-bold" style="width:32px;height:32px;">${n}</div>
                    <div class="flex-grow-1"><div class="fw-bold mb-1">${titulo}</div><div class="small">${corpo}</div></div>
                </div>`;
            Swal.fire({
                title: 'WhatsApp Oficial (Meta) · passo a passo',
                width: 880,
                showCloseButton: true,
                confirmButtonText: 'Entendi',
                confirmButtonColor: '#198754',
                html: `
                    <div style="max-height:64vh; overflow:auto; padding-right:6px;">
                        <div class="alert alert-info text-start small">
                            Você vai usar o <b>ConextBot</b> (app.conext.click) como ponte oficial com a <b>Meta Cloud API</b>. O número fica homologado
                            pela própria Meta: <b>sem QR Code e sem risco de bloqueio por automação</b>, com os limites de envio e o selo de qualidade
                            geridos pela Meta. Não depende de celular ligado.
                        </div>

                        ${passo(1, 'Entrar no ConextBot', 'Acesse <a href="https://app.conext.click" target="_blank" rel="noopener">app.conext.click</a> e crie sua conta (ou entre com a que já tem).')}

                        ${passo(2, 'Contratar um plano', 'No menu do ConextBot, abra <b>Faturamento</b> e contrate o plano. Conclua o pagamento antes de seguir.')}

                        ${passo(3, 'Preparar o número e a conta na Meta', `
                            <ul class="mb-0">
                                <li>O número precisa <b>receber SMS ou ligação</b> (a Meta manda um código de confirmação).</li>
                                <li>Ele <b>não pode estar ativo</b> no app WhatsApp ou WhatsApp Business do celular: se estiver, apague a conta dentro do app antes. E precisa estar <b>desconectado do WuzAPI</b> (delete a instância WuzAPI desse número).</li>
                                <li>Tenha uma conta no <b>Gerenciador de Negócios</b> da Meta (business.facebook.com).</li>
                                <li><b>Verificação de Negócio</b> (CNPJ e documentos): confirma a empresa e libera limites maiores de envio. É uma etapa separada, com prazo próprio da Meta, e é preciso concluí-la antes de enviar para números reais fora do modo de teste.</li>
                            </ul>`)}

                        ${passo(4, 'Conectar o número', `
                            No ConextBot, abra <b>Números</b> (ou <b>API e templates</b>) e clique no botão verde <b>"Conectar Número"</b>, escolhendo a opção <b>WhatsApp Oficial (Meta)</b> e <b>"Conectar com Facebook"</b>.
                            Entre com a conta do Gerenciador de Negócios e escolha (ou crie) a conta do WhatsApp Business (WABA) e o número comercial.
                            O sistema registra o número, gera o PIN de 2 fatores e assina o webhook sozinho. O status vira <b>Conectado</b>.
                            <div class="mt-2"><b>Alternativa manual</b> (se já tiver um token permanente): informe <i>Phone Number ID</i>, <i>WABA ID</i> (obrigatório: sem ele as mensagens recebidas não chegam) e o <i>Access Token</i> do app da Meta.</div>`)}

                        ${passo(5, 'Gerar a chave da API', `
                            No ConextBot, abra <b>API e templates</b> e clique no seu número para expandir. Na aba <b>API Keys</b>, clique em <b>Nova Key</b> e gere a chave (formato <code>cxk_…</code>).
                            <div class="mt-1"><b>A chave completa aparece uma única vez:</b> copie e guarde em local seguro. Ela pertence àquele número: só envia pelo WhatsApp conectado a ele.</div>
                            <div class="mt-1 text-muted">Endereço da API: <code>${CONEXTBOT_URL_PADRAO}</code> (já vem preenchido no formulário).</div>`)}

                        ${passo(6, 'Cadastrar aqui e testar', `
                            Clique em <b>Nova Instância &gt; API Oficial da Meta</b>: informe o nome, o número e cole a chave <code>cxk_...</code>. Depois, na instância:
                            <ol class="mb-0 mt-1">
                                <li><b>Testar chave:</b> confere a chave e mostra quantos templates estão aprovados (não envia nada).</li>
                                <li><b>Enviar:</b> mande uma mensagem para o seu próprio número para confirmar.</li>
                            </ol>`)}

                        ${passo(7, 'Template padrão (para falar primeiro com o cliente)', `
                            A Meta só aceita texto livre até <b>24h depois da última mensagem do cliente</b>. Para avisar primeiro (cobrança, pedido, reserva...) é preciso um <b>template aprovado</b>.
                            <ul class="mb-2 mt-1">
                                <li><b>Mais fácil:</b> na instância, clique em <b>Template padrão</b>. O Divino cria o <code>aviso_geral</code> (Utilidade, português) no seu número e o envia para a Meta.</li>
                                <li><b>Ou pelo ConextBot:</b> em <b>API e templates</b>, expanda o número e use a aba <b>Templates</b> para criar um com este corpo (uma variável <code>{{1}}</code> entre dois trechos de texto: a Meta não aceita corpo que comece ou termine na variável). O nome usa só minúsculas, números e <code>_</code>:</li>
                            </ul>
                            <pre class="border rounded p-2 mb-1" style="white-space:pre-wrap; background:rgba(127,127,127,.1);">${escHtml(TEMPLATE_SUGERIDO)}</pre>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="copiarTexto(TEMPLATE_SUGERIDO, this)"><i class="fas fa-copy"></i> Copiar texto</button>
                            <div class="mt-2">A análise da Meta leva de <b>algumas horas a 72h</b> e ela pode mudar a categoria. Situações possíveis: <b>Aprovado</b>, <b>Em análise</b>, <b>Rejeitado</b> e <b>Pausado</b>. Use <b>Testar chave</b> para ver a situação do seu template padrão.</div>`)}

                        <div class="alert alert-warning text-start small mt-3 mb-2">
                            <b>Bom saber:</b>
                            <ul class="mb-0">
                                <li><b>Custos:</b> as mensagens são cobradas <b>pela Meta, na conta do WhatsApp Business</b> do seu estabelecimento. Cadastre a forma de pagamento lá. Se houver pendência de pagamento, a Meta <b>bloqueia o envio</b> (erro 131042) até regularizar; o ConextBot avisa no painel e o Divino mostra a mensagem ao tentar enviar.</li>
                                <li><b>Limites e qualidade:</b> o limite diário de envio e a qualidade do número aparecem no ConextBot, em <b>Números</b>.</li>
                                <li><b>Respostas dos clientes:</b> chegam ao ConextBot (webhook da chave). Por esta via o Divino Delivery <b>envia</b> as mensagens (pedidos, cobrança, reservas). A IA de atendimento do Divino responde hoje pelas instâncias WuzAPI.</li>
                            </ul>
                        </div>
                    </div>`
            });
        }

        function abrirModalNovaCaixaEntrada() {
            Swal.fire({
                title: 'Nova Instância WhatsApp (WuzAPI)',
                width: 650,
                html: `
                    ${avisoWuzApiHtml()}
                    <div class="mb-3 text-start">
                        <label class="form-label">Nome da Instância</label>
                        <input type="text" class="form-control" id="nomeCaixaEntrada" placeholder="ex: atendimento_loja1">
                    </div>
                    <div class="mb-3 text-start">
                        <label class="form-label">Número do WhatsApp</label>
                        <input type="text" class="form-control" id="numeroWhatsApp" placeholder="5511999999999">
                        <small class="form-text text-muted">Inclua o código do país (ex: 5511999999999)</small>
                    </div>
                    ${htmlCamposPromptIA('nova')}
                `,
                showCancelButton: true,
                confirmButtonText: 'Criar Instância',
                cancelButtonText: 'Cancelar',
                preConfirm: () => {
                    const nome = document.getElementById('nomeCaixaEntrada').value;
                    const numero = document.getElementById('numeroWhatsApp').value;
                    
                    if (!nome || !numero) {
                        Swal.showValidationMessage('Nome e número são obrigatórios');
                        return false;
                    }
                    
                    return {
                        instance_name: nome,
                        phone_number: numero,
                        ...lerCamposPromptIA('nova')
                    };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    criarCaixaEntrada(result.value);
                }
            });
        }

        function carregarCaixasEntrada() {
            console.log('Carregando instâncias...');
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: 'action=listar_caixas_entrada'
            })
                .then(response => {
                    console.log('Response status:', response.status);
                    return response.json();
                })
                .then(data => {
                    console.log('Response data:', data);
                    if (data.success) {
                        console.log('Data.instances:', data.instances);
                        const instancesToShow = data.instances || [];
                        console.log('Instâncias para exibir:', instancesToShow);
                        console.log('Quantidade:', instancesToShow.length);
                        exibirCaixasEntrada(instancesToShow);
                    } else {
                        console.error('Erro ao carregar instâncias:', data.error || data.message);
                    }
                })
                .catch(error => {
                    console.error('Erro na requisição:', error);
                });
        }

        function exibirCaixasEntrada(instances) {
            console.log('Exibindo instâncias:', instances);
            const container = document.getElementById('caixasEntradaList');
            
            if (!instances || !Array.isArray(instances) || instances.length === 0) {
                container.innerHTML = '<p class="text-muted">Nenhuma instância configurada</p>';
                return;
            }

            let html = '';
            instances.forEach(instance => {
                console.log('Processando instância:', instance);
                const statusClass = instance.status === 'connected' ? 'success' : 'danger';
                const statusText = instance.status === 'connected' ? 'Conectado' : 'Desconectado';
                const ignoreStock = !!(instance.ai_config && instance.ai_config.ignore_stock);
                
                const ehMeta = instance.provider === 'conextbot';
                const nomeJs = String(instance.instance_name).replace(/'/g, "\\'");
                const selo = ehMeta
                    ? '<span class="badge bg-success mb-1"><i class="fas fa-shield-alt"></i> API Oficial (Meta)</span>'
                    : '<span class="badge bg-warning text-dark mb-1" title="Conexão por QR Code: a Meta pode bloquear e você pode perder o número"><i class="fas fa-exclamation-triangle"></i> WuzAPI · pode perder o número</span>';
                const botoes = ehMeta
                    ? `<button class="btn btn-sm btn-outline-secondary me-1" onclick="configurarPromptIA(${instance.id}, '${nomeJs}')"><i class="fas fa-robot"></i> IA</button>
                       <button class="btn btn-sm btn-outline-primary me-1" onclick="configurarConextBot(${instance.id})"><i class="fas fa-key"></i> Configurar</button>
                       <button class="btn btn-sm btn-outline-info me-1" onclick="sincronizarStatus('${nomeJs}', ${instance.id})"><i class="fas fa-check-circle"></i> Testar chave</button>
                       <button class="btn btn-sm btn-outline-secondary me-1" onclick="criarTemplatePadrao(${instance.id})" title="Cria e envia para a Meta o template usado para falar primeiro com o cliente"><i class="fas fa-file-lines"></i> Template padrão</button>
                       <button class="btn btn-sm btn-outline-success me-1" onclick="enviarMensagem('${nomeJs}', ${instance.id})"><i class="fas fa-paper-plane"></i> Enviar</button>
                       <button class="btn btn-sm btn-outline-danger" onclick="deletarCaixaEntrada('${nomeJs}', ${instance.id})"><i class="fas fa-trash"></i> Deletar</button>`
                    : `<button class="btn btn-sm btn-outline-secondary me-1" onclick="configurarPromptIA(${instance.id}, '${nomeJs}')"><i class="fas fa-robot"></i> IA</button>
                       <button class="btn btn-sm btn-outline-primary me-1" onclick="conectarCaixaEntrada('${instance.instance_name}', ${instance.id})"><i class="fas fa-qrcode"></i> Conectar</button>
                       <button class="btn btn-sm btn-outline-info me-1" onclick="sincronizarStatus('${instance.instance_name}', ${instance.id})"><i class="fas fa-sync"></i> Sync</button>
                       <button class="btn btn-sm btn-outline-success me-1" onclick="enviarMensagem('${instance.instance_name}', ${instance.id})"><i class="fas fa-paper-plane"></i> Enviar</button>
                       <button class="btn btn-sm btn-outline-secondary me-1" onclick="verStatusInstancia('${instance.instance_name}', ${instance.id})"><i class="fas fa-info-circle"></i> Status</button>
                       <button class="btn btn-sm btn-outline-danger" onclick="deletarCaixaEntrada('${instance.instance_name}', ${instance.id})"><i class="fas fa-trash"></i> Deletar</button>`;
                const infoMeta = ehMeta && instance.conextbot
                    ? `<small class="text-muted d-block" style="font-size:11px;">Chave ${instance.conextbot.chave_final || '—'}${instance.conextbot.template_padrao ? ' · template: ' + instance.conextbot.template_padrao : ' · sem template padrão'}</small>`
                    : '';

                html += `
                    <div class="card mb-2">
                        <div class="card-body">
                            <div class="row align-items-center">
                                <div class="col-md-3">
                                    ${selo}
                                    <h6 class="mb-1">${instance.instance_name}</h6>
                                    <small class="text-muted">${instance.phone_number}</small>
                                    ${infoMeta}
                                </div>
                                <div class="col-md-3">
                                    <span class="badge bg-${statusClass}">${statusText}</span>
                                    <div class="form-check form-switch mt-2">
                                        <input class="form-check-input" type="checkbox" id="ignoreStock_${instance.id}"
                                            ${ignoreStock ? 'checked' : ''}
                                            onchange="toggleIgnorarEstoque(${instance.id}, this.checked)">
                                        <label class="form-check-label small" for="ignoreStock_${instance.id}">
                                            Ignorar estoque
                                        </label>
                                    </div>
                                    <small class="text-muted d-block" style="font-size: 11px;">
                                        ${ignoreStock ? 'IA ignora estoque' : 'IA respeita estoque'}
                                    </small>
                                </div>
                                <div class="col-md-6 text-end">
                                    ${botoes}
                                </div>
                            </div>
                        </div>
                    </div>
                `;
            });
            
            container.innerHTML = html;
        }

        function criarCaixaEntrada(payload) {
            const body = new URLSearchParams({
                action: 'criar_caixa_entrada',
                instance_name: payload.instance_name,
                phone_number: payload.phone_number,
                ai_assistant_name: payload.ai_assistant_name || '',
                ai_business_name: payload.ai_business_name || '',
                ai_tone: payload.ai_tone || 'amigavel',
                ai_custom_instructions: payload.ai_custom_instructions || '',
                ai_ignore_stock: payload.ai_ignore_stock || '0'
            });

            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: body.toString()
            })
            .then(response => {
                console.log('Response status:', response.status);
                return response.text();
            })
            .then(text => {
                console.log('Response text:', text);
                try {
                    const data = JSON.parse(text);
                    if (data.success) {
                        Swal.fire('Sucesso', 'Instância criada com sucesso!', 'success');
                        carregarCaixasEntrada();
                    } else {
                        Swal.fire('Erro', data.message, 'error');
                    }
                } catch (e) {
                    console.error('Erro ao parsear JSON:', e);
                    console.error('Texto recebido:', text);
                    Swal.fire('Erro', 'Resposta inválida do servidor. Verifique o console.', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao criar instância', 'error');
            });
        }

        function toggleIgnorarEstoque(instanceId, ignoreStock) {
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: `action=toggle_ignorar_estoque&instance_id=${instanceId}&ignore_stock=${ignoreStock ? '1' : '0'}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    const toast = Swal.mixin({
                        toast: true,
                        position: 'top-end',
                        showConfirmButton: false,
                        timer: 2000
                    });
                    toast.fire({
                        icon: 'success',
                        title: data.message
                    });
                    carregarCaixasEntrada();
                } else {
                    Swal.fire('Erro', data.message || 'N??o foi poss??vel atualizar', 'error');
                    carregarCaixasEntrada();
                }
            })
            .catch(() => {
                Swal.fire('Erro', 'Erro ao atualizar configura????o de estoque', 'error');
                carregarCaixasEntrada();
            });
        }

        function configurarPromptIA(instanceId, instanceName) {
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: `action=obter_prompt_ia&instance_id=${instanceId}`
            })
            .then(response => response.json())
            .then(data => {
                if (!data.success) {
                    Swal.fire('Erro', data.message || 'N??o foi poss??vel carregar a configura????o da IA', 'error');
                    return;
                }

                const cfg = data.ai_config || {};
                Swal.fire({
                    title: `IA ??? ${instanceName}`,
                    width: 650,
                    html: htmlCamposPromptIA('edit', cfg),
                    showCancelButton: true,
                    confirmButtonText: 'Salvar',
                    cancelButtonText: 'Cancelar',
                    preConfirm: () => lerCamposPromptIA('edit')
                }).then((result) => {
                    if (!result.isConfirmed) return;

                    const saveBody = new URLSearchParams({
                        action: 'salvar_prompt_ia',
                        instance_id: instanceId,
                        ai_assistant_name: result.value.ai_assistant_name || '',
                        ai_business_name: result.value.ai_business_name || '',
                        ai_tone: result.value.ai_tone || 'amigavel',
                        ai_custom_instructions: result.value.ai_custom_instructions || '',
                        ai_ignore_stock: result.value.ai_ignore_stock || '0'
                    });

                    fetch('mvc/ajax/configuracoes.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: saveBody.toString()
                    })
                    .then(r => r.json())
                    .then(saveData => {
                        if (saveData.success) {
                            Swal.fire('Salvo', 'Prompt da IA atualizado com sucesso!', 'success');
                            carregarCaixasEntrada();
                        } else {
                            Swal.fire('Erro', saveData.message || 'Erro ao salvar', 'error');
                        }
                    })
                    .catch(() => Swal.fire('Erro', 'Erro ao salvar prompt da IA', 'error'));
                });
            })
            .catch(() => Swal.fire('Erro', 'Erro ao carregar configura????o da IA', 'error'));
        }

        function conectarCaixaEntrada(nomeCaixa, instanceId) {
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: `action=conectar_caixa_entrada&instance_id=${instanceId}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    if (data.qr_code) {
                        // QR code disponível - exibir para conectar
                        Swal.fire({
                            title: 'Conectar WhatsApp',
                            html: `
                                <div class="text-center">
                                    <p class="mb-3"><strong>Escaneie o QR code com seu WhatsApp para conectar:</strong></p>
                                    <img src="${data.qr_code}" alt="QR Code" style="max-width: 300px; height: auto; border: 2px solid #25d366; border-radius: 8px; padding: 10px;">
                                    <div style="margin-top: 15px; padding: 10px; background: #f8f9fa; border-radius: 5px; text-align: left;">
                                        <p style="margin: 5px 0; font-size: 14px;"><strong>📱 Instruções:</strong></p>
                                        <p style="margin: 3px 0; font-size: 12px;">1. Abra o WhatsApp no seu celular</p>
                                        <p style="margin: 3px 0; font-size: 12px;">2. Toque em "Dispositivos conectados" (⋮)</p>
                                        <p style="margin: 3px 0; font-size: 12px;">3. Toque em "Conectar um dispositivo"</p>
                                        <p style="margin: 3px 0; font-size: 12px;">4. Escaneie este código</p>
                                    </div>
                                    <p class="text-muted mt-3">💡 Certifique-se que o WhatsApp está atualizado</p>
                                </div>
                            `,
                            showCancelButton: true,
                            confirmButtonText: 'Atualizar QR',
                            cancelButtonText: 'Fechar',
                            confirmButtonColor: '#25d366',
                            cancelButtonColor: '#6c757d',
                            width: 'auto'
                        }).then((result) => {
                            if (result.isConfirmed) {
                                // Atualizar QR code
                                conectarCaixaEntrada(nomeCaixa, instanceId);
                            } else if (result.dismiss === Swal.DismissReason.cancel) {
                                // Recarregar a lista para atualizar status
                                carregarCaixasEntrada();
                            }
                        });
                    } else if (data.status === 'connected') {
                        // Já conectado
                        Swal.fire({
                            title: 'WhatsApp Conectado!',
                            html: `
                                <div class="text-center">
                                    <i class="fas fa-check-circle text-success mb-3" style="font-size: 4rem;"></i>
                                    <p class="mb-3">Seu WhatsApp já está conectado e pronto para uso!</p>
                                    <div class="alert alert-success mt-3">
                                        <i class="fas fa-info-circle"></i>
                                        <strong>Status:</strong> Conectado<br>
                                        <strong>Pronto para:</strong> Enviar e receber mensagens
                                    </div>
                                </div>
                            `,
                            confirmButtonText: 'Ótimo!',
                            confirmButtonColor: '#25d366',
                            width: 400
                        });
                    } else {
                        // Sem QR code e sem URL - mostrar mensagem informativa
                        const retryAfter = data.retry_after || 5;
                        Swal.fire({
                            title: 'Gerando QR Code...',
                            html: `
                                <div class="text-center">
                                    <i class="fas fa-spinner fa-spin text-info mb-3" style="font-size: 4rem;"></i>
                                    <p class="mb-3">${data.message || 'Aguarde o QR code ser gerado automaticamente'}</p>
                                    <p class="text-muted">Status: ${data.status || 'desconhecido'}</p>
                                    <div class="alert alert-info mt-3">
                                        <i class="fas fa-clock"></i>
                                        <strong>Dica:</strong> O QR code é gerado automaticamente pela WuzAPI. 
                                        Tente novamente em alguns segundos.
                                    </div>
                                </div>
                            `,
                            showCancelButton: true,
                            confirmButtonText: 'Tentar Novamente',
                            cancelButtonText: 'Fechar',
                            width: 500,
                            timer: retryAfter * 1000,
                            timerProgressBar: true
                        }).then((result) => {
                            if (result.isConfirmed || result.dismiss === Swal.DismissReason.timer) {
                                // Tentar novamente
                                conectarCaixaEntrada(nomeCaixa, instanceId);
                            }
                        });
                    }
                } else {
                    Swal.fire('Erro', data.message || 'Erro ao conectar caixa de entrada', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao conectar caixa de entrada', 'error');
            });
        }

        function verStatusInstancia(instanceName, instanceId) {
            Swal.fire({
                title: `Status da Instância: ${instanceName}`,
                html: `
                    <div class="text-center">
                        <i class="fas fa-info-circle text-info mb-3" style="font-size: 3rem;"></i>
                        <p class="mb-3">Verificando status da instância...</p>
                        <div class="alert alert-info">
                            <strong>ID:</strong> ${instanceId}<br>
                            <strong>Nome:</strong> ${instanceName}<br>
                            <strong>Status:</strong> Verificando...
                        </div>
                    </div>
                `,
                confirmButtonText: 'OK',
                confirmButtonColor: '#25d366'
            });
        }

        function deletarCaixaEntrada(nomeCaixa, instanceId) {
            Swal.fire({
                title: 'Confirmar Exclusão',
                text: `Tem certeza que deseja deletar a caixa de entrada "${nomeCaixa}"?`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sim, deletar!',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#d33'
            }).then((result) => {
                if (result.isConfirmed) {
                    fetch('mvc/ajax/configuracoes.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: `action=deletar_caixa_entrada&instance_id=${instanceId}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Sucesso', 'Caixa de entrada deletada com sucesso!', 'success');
                            carregarCaixasEntrada();
                        } else {
                            Swal.fire('Erro', data.message, 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro:', error);
                        Swal.fire('Erro', 'Erro ao deletar caixa de entrada', 'error');
                    });
                }
            });
        }
        
        function sincronizarStatus(instanceName, instanceId) {
            Swal.fire({
                title: 'Sincronizando Status',
                text: `Sincronizando status da instância "${instanceName}"...`,
                icon: 'info',
                showConfirmButton: false,
                allowOutsideClick: false
            });
            
            fetch('mvc/ajax/configuracoes.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: `action=sincronizar_status&instance_id=${instanceId}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        title: 'Status Sincronizado!',
                        text: data.message || `Status atualizado para: ${data.status}`,
                        icon: 'success',
                        confirmButtonText: 'OK'
                    }).then(() => {
                        carregarCaixasEntrada();
                    });
                } else {
                    Swal.fire('Erro', data.message || 'Erro ao sincronizar status', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao sincronizar status', 'error');
            });
        }
        
        function enviarMensagem(instanceName, instanceId) {
            Swal.fire({
                title: `Enviar Mensagem - ${instanceName}`,
                html: `
                    <div class="mb-3">
                        <label for="phone_number" class="form-label">Número do WhatsApp</label>
                        <input type="text" id="phone_number" class="form-control" placeholder="Ex: 5554999999999" value="5554997092223">
                        <small class="form-text text-muted">Digite o número com código do país (ex: 5554999999999)</small>
                    </div>
                    <div class="mb-3">
                        <label for="message_text" class="form-label">Mensagem</label>
                        <textarea id="message_text" class="form-control" rows="4" placeholder="Digite sua mensagem aqui...">Olá! Esta é uma mensagem de teste do sistema Divino Delivery.</textarea>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Enviar',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#25d366',
                preConfirm: () => {
                    const phoneNumber = document.getElementById('phone_number').value;
                    const message = document.getElementById('message_text').value;
                    
                    if (!phoneNumber || !message) {
                        Swal.showValidationMessage('Preencha todos os campos');
                        return false;
                    }
                    
                    return { phoneNumber, message };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    // Enviar mensagem
                    Swal.fire({
                        title: 'Enviando Mensagem',
                        text: 'Enviando mensagem via WhatsApp...',
                        icon: 'info',
                        showConfirmButton: false,
                        allowOutsideClick: false
                    });
                    
                    fetch('mvc/ajax/configuracoes.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: `action=enviar_mensagem&instance_id=${instanceId}&phone_number=${encodeURIComponent(result.value.phoneNumber)}&message=${encodeURIComponent(result.value.message)}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                title: 'Mensagem Enviada!',
                                text: 'Sua mensagem foi enviada com sucesso via WhatsApp.',
                                icon: 'success',
                                confirmButtonText: 'OK'
                            });
                        } else {
                            Swal.fire('Erro', data.message || 'Erro ao enviar mensagem', 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro:', error);
                        Swal.fire('Erro', 'Erro ao enviar mensagem', 'error');
                    });
                }
            });
        }

        // ===== FUNÇÕES PARA GERENCIAR FILIAIS =====
        
        // Carregar filiais ao carregar a página
        document.addEventListener('DOMContentLoaded', function() {
            carregarFiliais();
            carregarConfiguracaoAsaas();
            carregarInformacoesFiscais();
        });

        function carregarFiliais() {
            fetch('mvc/ajax/filiais.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: 'action=listar_filiais'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    preencherFiliais(data.filiais);
                } else {
                    document.getElementById('filiaisList').innerHTML = '<p class="text-danger">Erro ao carregar filiais.</p>';
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                document.getElementById('filiaisList').innerHTML = '<p class="text-danger">Erro ao carregar filiais.</p>';
            });
        }

        function preencherFiliais(filiais) {
            const container = document.getElementById('filiaisList');
            
            if (filiais.length === 0) {
                container.innerHTML = '<p class="text-muted">Nenhuma filial cadastrada.</p>';
                return;
            }

            let html = '<div class="table-responsive"><table class="table table-sm">';
            html += '<thead><tr><th>Estabelecimento</th><th>Login Admin</th><th>Status</th><th>Ações</th></tr></thead><tbody>';
            
            filiais.forEach(filial => {
                const statusText = filial.status === 'ativo' ? 'Ativo' : 'Inativo';
                const statusClass = filial.status === 'ativo' ? 'bg-success' : 'bg-danger';
                
                html += `
                    <tr>
                        <td><strong>${filial.nome}</strong><br><small class="text-muted">${filial.endereco || 'Endereço não informado'}</small></td>
                        <td><code>${filial.login || 'N/A'}</code></td>
                        <td><span class="badge ${statusClass}">${statusText}</span></td>
                        <td>
                            <div class="btn-group btn-group-sm">
                                <button class="btn btn-outline-primary" onclick="verCredenciaisFilial('${filial.login || ''}')" title="Ver Credenciais">
                                    <i class="fas fa-key"></i>
                                </button>
                                <button class="btn btn-outline-danger" onclick="excluirFilial(${filial.id}, '${filial.nome.replace(/'/g, "\\'")}')" title="Excluir">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                `;
            });
            
            html += '</tbody></table></div>';
            container.innerHTML = html;
        }

        function abrirModalNovaFilial() {
            Swal.fire({
                title: 'Nova Filial',
                html: `
                    <div class="mb-3">
                        <label class="form-label">Nome da Filial *</label>
                        <input type="text" class="form-control" id="nomeFilial" placeholder="Ex: Filial Centro">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Login do Usuário *</label>
                        <input type="text" class="form-control" id="loginFilial" placeholder="Ex: filial_centro">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Senha *</label>
                        <input type="password" class="form-control" id="senhaFilial" placeholder="Senha forte">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Nome Completo *</label>
                        <input type="text" class="form-control" id="nomeCompletoFilial" placeholder="Nome do responsável">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Endereço da Filial</label>
                        <textarea class="form-control" id="enderecoFilial" rows="2" placeholder="Endereço completo da filial"></textarea>
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Criar Filial',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#007bff',
                preConfirm: () => {
                    const nomeFilial = document.getElementById('nomeFilial').value;
                    const login = document.getElementById('loginFilial').value;
                    const senha = document.getElementById('senhaFilial').value;
                    const nome = document.getElementById('nomeCompletoFilial').value;
                    const endereco = document.getElementById('enderecoFilial').value;
                    
                    if (!nomeFilial || !login || !senha || !nome) {
                        Swal.showValidationMessage('Preencha todos os campos obrigatórios');
                        return false;
                    }
                    
                    return { nomeFilial, login, senha, nome, endereco };
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    criarFilial(result.value);
                }
            });
        }

        function criarFilial(dados) {
            Swal.fire({
                title: 'Criando Filial',
                text: 'Criando usuário para a filial...',
                icon: 'info',
                showConfirmButton: false,
                allowOutsideClick: false
            });
            
            fetch('mvc/ajax/filiais.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: `action=criar_filial&nome_filial=${encodeURIComponent(dados.nomeFilial)}&login=${encodeURIComponent(dados.login)}&senha=${encodeURIComponent(dados.senha)}&nome=${encodeURIComponent(dados.nome)}&endereco=${encodeURIComponent(dados.endereco)}`
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        title: 'Filial Criada!',
                        html: `
                            <div class="text-start">
                                <p><strong>Estabelecimento:</strong> ${dados.nomeFilial}</p>
                                <p><strong>Login:</strong> <code>${dados.login}</code></p>
                                <p><strong>Senha:</strong> <code>${dados.senha}</code></p>
                                <hr>
                                <div class="alert alert-info">
                                    <i class="fas fa-info-circle"></i>
                                    <strong>Como funciona:</strong><br>
                                    • A filial é um <strong>estabelecimento independente</strong><br>
                                    • Terá seu próprio dashboard <strong>zerado</strong><br>
                                    • Pode configurar cardápio, produtos, etc.<br>
                                    • Acessa o sistema normalmente com estas credenciais
                                </div>
                            </div>
                        `,
                        icon: 'success',
                        confirmButtonText: 'OK'
                    }).then(() => {
                        carregarFiliais(); // Recarregar lista
                    });
                } else {
                    Swal.fire('Erro', data.message || 'Erro ao criar filial', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao criar filial', 'error');
            });
        }

        function verCredenciaisFilial(login) {
            Swal.fire({
                title: 'Credenciais de Acesso',
                html: `
                    <div class="text-start">
                        <p><strong>URL de Acesso:</strong></p>
                        <code>http://localhost:8080/index.php?view=login_admin</code>
                        <hr>
                        <p><strong>Login:</strong> <code>${login}</code></p>
                        <p><strong>Senha:</strong> <code>123456</code> (padrão)</p>
                        <hr>
                        <div class="alert alert-info">
                            <i class="fas fa-info-circle"></i>
                            <strong>Como usar:</strong><br>
                            1. O usuário da filial faz logout do sistema atual<br>
                            2. Acessa a URL acima<br>
                            3. Usa o login e senha para fazer login<br>
                            4. Terá acesso ao sistema da filial (zerado)
                        </div>
                    </div>
                `,
                icon: 'info',
                confirmButtonText: 'Entendi'
            });
        }

        function excluirFilial(filialId, nome) {
            Swal.fire({
                title: 'Confirmar Exclusão',
                html: `Deseja realmente excluir a filial <strong>${nome}</strong>?<br><br>
                       <small class="text-danger">Esta ação não pode ser desfeita!</small>`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#dc3545'
            }).then((result) => {
                if (result.isConfirmed) {
                    fetch('mvc/ajax/filiais.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: `action=excluir_filial&filial_id=${filialId}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire('Sucesso', 'Filial excluída com sucesso!', 'success').then(() => {
                                carregarFiliais(); // Recarregar lista
                            });
                        } else {
                            Swal.fire('Erro', data.message, 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro:', error);
                        Swal.fire('Erro', 'Erro ao excluir filial', 'error');
                    });
                }
            });
        }

        // ============================================
        // FUNÇÕES CARDÁPIO ONLINE
        // ============================================
        
        // Initialize cardápio online functions when DOM is ready
        document.addEventListener('DOMContentLoaded', function() {
            // Toggle time inputs based on "aberto" checkbox
            document.querySelectorAll('.horario-aberto').forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    const dia = this.dataset.dia;
                    const card = document.querySelector(`.horario-dia-card[data-dia="${dia}"]`);
                    if (card) {
                        const inputs = card.querySelectorAll('.periodo-inicio, .periodo-fim, .adicionar-periodo, .remover-periodo');
                        inputs.forEach(input => {
                            input.disabled = !this.checked;
                        });
                    }
                });
            });
            
            // Add period button
            document.querySelectorAll('.adicionar-periodo').forEach(btn => {
                btn.addEventListener('click', function() {
                    const dia = this.dataset.dia;
                    const container = document.querySelector(`.periodos-container[data-dia="${dia}"]`);
                    if (container) {
                        const index = container.querySelectorAll('.periodo-item').length;
                        
                        const periodoHtml = `
                            <div class="periodo-item mb-2 d-flex align-items-center gap-2">
                                <input type="time" class="form-control periodo-inicio" 
                                       data-dia="${dia}" 
                                       data-index="${index}"
                                       value="08:00"
                                       style="width: 120px;">
                                <span>até</span>
                                <input type="time" class="form-control periodo-fim" 
                                       data-dia="${dia}" 
                                       data-index="${index}"
                                       value="22:00"
                                       style="width: 120px;">
                                <button type="button" class="btn btn-sm btn-danger remover-periodo" 
                                        data-dia="${dia}" 
                                        data-index="${index}">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                        `;
                        
                        container.insertAdjacentHTML('beforeend', periodoHtml);
                        
                        // Add remove event listener to new button
                        const newBtn = container.querySelector(`.remover-periodo[data-index="${index}"]`);
                        if (newBtn) {
                            newBtn.addEventListener('click', function() {
                                this.closest('.periodo-item').remove();
                            });
                        }
                    }
                });
            });
            
            // Remove period button
            document.querySelectorAll('.remover-periodo').forEach(btn => {
                btn.addEventListener('click', function() {
                    this.closest('.periodo-item').remove();
                });
            });
            
            // --- Funções de Taxa de Entrega por Bairro ---
            function carregarBairros() {
                const tbody = document.getElementById('listaBairros');
                tbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted">Carregando bairros...</td></tr>';
                
                const formData = new FormData();
                formData.append('action', 'listar_bairros');
                
                fetch('/mvc/ajax/configuracoes.php', { method: 'POST', body: formData })
                .then(r => r.json())
                .then(data => {
                    if(data.success) {
                        tbody.innerHTML = '';
                        if(data.bairros.length === 0) {
                            tbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted">Nenhum bairro cadastrado.</td></tr>';
                            return;
                        }
                        
                        data.bairros.forEach(b => {
                            const taxaFmt = parseFloat(b.taxa).toFixed(2).replace('.', ',');
                            const statusBadge = b.ativo == 1 || b.ativo === true || b.ativo === 'true' || b.ativo === 't' ? '<span class="badge bg-success">Ativo</span>' : '<span class="badge bg-danger">Inativo</span>';
                            
                            tbody.innerHTML += `
                                <tr>
                                    <td>${b.bairro}</td>
                                    <td>R$ ${taxaFmt}</td>
                                    <td>${statusBadge}</td>
                                    <td class="text-end">
                                        <button class="btn btn-sm btn-outline-primary" onclick="editarBairro(${b.id}, '${b.bairro.replace(/'/g, "\\'")}', ${b.taxa}, ${b.ativo})"><i class="fas fa-edit"></i></button>
                                        <button class="btn btn-sm btn-outline-danger ms-1" onclick="excluirBairro(${b.id})"><i class="fas fa-trash"></i></button>
                                    </td>
                                </tr>
                            `;
                        });
                    }
                }).catch(e => console.error('Erro ao carregar bairros', e));
            }

            window.editarBairro = function(id, nome, taxa, ativo) {
                document.getElementById('bairroId').value = id;
                document.getElementById('bairroNome').value = nome;
                document.getElementById('bairroTaxa').value = taxa;
                document.getElementById('bairroAtivo').checked = (ativo == 1 || ativo === true || ativo === 'true' || ativo === 't');
                
                document.getElementById('btnSalvarBairroText').innerText = 'Atualizar';
                document.getElementById('btnSalvarBairroIcon').className = 'fas fa-save me-1';
                
                // Rolar para o form
                document.getElementById('formAddBairro').scrollIntoView({behavior: 'smooth', block: 'center'});
            };

            window.salvarBairro = function() {
                const id = document.getElementById('bairroId').value;
                const bairro = document.getElementById('bairroNome').value;
                const taxa = document.getElementById('bairroTaxa').value;
                const ativo = document.getElementById('bairroAtivo').checked;
                
                if(!bairro || taxa === '') return;
                
                const formData = new FormData();
                formData.append('action', 'salvar_bairro');
                if(id) formData.append('id', id);
                formData.append('bairro', bairro);
                formData.append('taxa', taxa);
                formData.append('ativo', ativo);
                
                fetch('/mvc/ajax/configuracoes.php', { method: 'POST', body: formData })
                .then(r => r.json())
                .then(data => {
                    if(data.success) {
                        Swal.fire({icon: 'success', title: 'Sucesso', text: data.message, timer: 1500, showConfirmButton: false});
                        
                        // Reset form
                        document.getElementById('formAddBairro').reset();
                        document.getElementById('bairroId').value = '';
                        document.getElementById('btnSalvarBairroText').innerText = 'Adicionar';
                        document.getElementById('btnSalvarBairroIcon').className = 'fas fa-plus me-1';
                        
                        carregarBairros();
                    } else {
                        Swal.fire({icon: 'error', title: 'Erro', text: data.message});
                    }
                }).catch(e => {
                    Swal.fire({icon: 'error', title: 'Erro', text: 'Erro de comunicação'});
                });
            };

            window.excluirBairro = function(id) {
                Swal.fire({
                    title: 'Excluir bairro?',
                    text: 'Você tem certeza que deseja excluir esta taxa de entrega?',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Sim, excluir',
                    cancelButtonText: 'Cancelar'
                }).then((result) => {
                    if(result.isConfirmed) {
                        const formData = new FormData();
                        formData.append('action', 'excluir_bairro');
                        formData.append('id', id);
                        
                        fetch('/mvc/ajax/configuracoes.php', { method: 'POST', body: formData })
                        .then(r => r.json())
                        .then(data => {
                            if(data.success) {
                                Swal.fire({icon: 'success', title: 'Excluído', text: data.message, timer: 1500, showConfirmButton: false});
                                carregarBairros();
                            } else {
                                Swal.fire({icon: 'error', title: 'Erro', text: data.message});
                            }
                        });
                    }
                });
            };
            
            // Carregar bairros se a aba Cardápio Online estiver ativa ou quando clicar nela
            document.addEventListener('DOMContentLoaded', function() {
                // Tenta carregar inicialmente se estiver na aba certa, ou só carrega direto
                setTimeout(carregarBairros, 1000); // Aguarda a renderização
            });
            // ----------------------------------------------------

            // Salvar configurações do cardápio online
            const configForm = document.getElementById('configCardapioOnline');
            if (configForm) {
                configForm.addEventListener('submit', function(e) {
                    e.preventDefault();
                    
                    const formData = new FormData();
                    formData.append('action', 'salvar_cardapio_online');
                    formData.append('cardapio_online_ativo', document.getElementById('cardapioOnlineAtivo').checked ? '1' : '0');
                    formData.append('taxa_delivery_fixa', document.getElementById('taxaDeliveryFixa').value);
                    formData.append('usar_calculo_distancia', document.getElementById('usarCalculoDistancia').checked ? '1' : '0');
                    formData.append('raio_entrega_km', document.getElementById('raioEntrega').value);
                    formData.append('tempo_medio_preparo', document.getElementById('tempoPreparo').value);
                    formData.append('aceita_pagamento_online', document.getElementById('aceitaPagamentoOnline').checked ? '1' : '0');
                    formData.append('aceita_pagamento_na_hora', document.getElementById('aceitaPagamentoNaHora').checked ? '1' : '0');
                    formData.append('dominio_cardapio_online', document.getElementById('dominioCardapio').value.trim());
                    
                    // Add opening hours with multiple periods
                    const horarios = {};
                    document.querySelectorAll('.horario-dia-card').forEach(card => {
                        const dia = card.dataset.dia;
                        const aberto = card.querySelector('.horario-aberto').checked;
                        const periodos = [];
                        
                        card.querySelectorAll('.periodo-item').forEach(item => {
                            const inicio = item.querySelector('.periodo-inicio').value;
                            const fim = item.querySelector('.periodo-fim').value;
                            if (inicio && fim) {
                                periodos.push({ inicio: inicio, fim: fim });
                            }
                        });
                        
                        horarios[dia] = {
                            aberto: aberto,
                            periodos: periodos.length > 0 ? periodos : [{ inicio: '08:00', fim: '22:00' }]
                        };
                    });
                    formData.append('horario_funcionamento', JSON.stringify(horarios));
                    
                    // Add pixel code
                    const pixelCode = document.getElementById('pixelRastreamento')?.value || '';
                    formData.append('pixel_rastreamento', pixelCode);
                    
                    // Add logo file if selected
                    const logoFile = document.getElementById('logoUpload').files[0];
                    if (logoFile) {
                        formData.append('logo', logoFile);
                    }
                    
                    Swal.fire({
                        title: 'Salvando...',
                        text: 'Aguarde enquanto salvamos as configurações',
                        allowOutsideClick: false,
                        didOpen: () => {
                            Swal.showLoading();
                        }
                    });
                    
                    fetch('index.php?action=configuracoes', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => {
                        console.log('Response status:', response.status);
                        console.log('Response headers:', response.headers);
                        return response.text().then(text => {
                            console.log('Response text:', text);
                            try {
                                return JSON.parse(text);
                            } catch (e) {
                                console.error('Erro ao parsear JSON:', e);
                                console.error('Texto recebido:', text);
                                throw new Error('Resposta inválida do servidor: ' + text.substring(0, 200));
                            }
                        });
                    })
                    .then(data => {
                        console.log('Data recebida:', data);
                        if (data.success) {
                            Swal.fire('Sucesso', data.message || 'Configurações do cardápio online salvas com sucesso!', 'success').then(() => {
                                location.reload();
                            });
                        } else {
                            Swal.fire('Erro', data.message || 'Erro ao salvar configurações', 'error');
                        }
                    })
                    .catch(error => {
                        console.error('Erro completo:', error);
                        Swal.fire('Erro', 'Erro ao salvar configurações: ' + error.message, 'error');
                    });
                });
            }
        });
        
        // Preview cardápio
        function previewCardapio() {
            const tenantId = <?php echo $tenant['id']; ?>;
            const filialId = <?php echo $filial['id'] ?? 'null'; ?>;
            const url = `index.php?view=cardapio_online&tenant=${tenantId}&filial=${filialId}`;
            window.open(url, '_blank');
        }

        // ============================================
        // FUNÇÕES ASAAS
        // ============================================

        // Carregar configuração atual do Asaas
        function carregarConfiguracaoAsaas() {
            const tenantId = <?php echo $tenant['id']; ?>;
            const filialId = <?php echo $filial['id'] ?? 'null'; ?>;
            
            fetch(`mvc/ajax/asaas_config.php?action=getConfig&tenant_id=${tenantId}&filial_id=${filialId}`, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                }
            })
            .then(response => response.json())
            .then(data => {
                if (data.success && data.data) {
                    const config = data.data;
                    // Show masked API key if it exists
                    const apiKeyInput = document.getElementById('asaas-api-key');
                    if (config.has_api_key && config.asaas_api_key_masked) {
                        // Key exists - show masked version in the field
                        apiKeyInput.value = config.asaas_api_key_masked;
                        apiKeyInput.placeholder = 'Digite uma nova chave para alterar';
                        // Add a small indicator that key is saved
                        const keyHelp = document.getElementById('asaas-api-key-help');
                        if (keyHelp) {
                            keyHelp.textContent = '✓ Chave API salva (digite uma nova para alterar)';
                            keyHelp.className = 'form-text text-success';
                        }
                    } else {
                        apiKeyInput.placeholder = 'Digite sua chave API do Asaas';
                        apiKeyInput.value = '';
                        const keyHelp = document.getElementById('asaas-api-key-help');
                        if (keyHelp) {
                            keyHelp.textContent = 'Obtenha sua chave API em www.asaas.com';
                            keyHelp.className = 'form-text text-muted';
                        }
                    }
                    
                    document.getElementById('asaas-environment').value = config.asaas_environment || 'sandbox';
                    document.getElementById('asaas-enabled').checked = config.asaas_enabled || false;
                    
                    // Update customer status badge
                    const customerStatusBadge = document.getElementById('asaas-customer-status');
                    if (config.asaas_customer_id) {
                        customerStatusBadge.style.display = 'inline-block';
                    } else {
                        customerStatusBadge.style.display = 'none';
                    }
                    
                    // Update status badge
                    const statusBadge = document.getElementById('asaas-status-badge');
                    if (config.asaas_enabled) {
                        statusBadge.className = 'badge bg-success me-2';
                        statusBadge.innerHTML = '<i class="fas fa-check-circle me-1"></i>Configurado';
                    } else {
                        statusBadge.className = 'badge bg-warning me-2';
                        statusBadge.innerHTML = '<i class="fas fa-exclamation-triangle me-1"></i>Não Configurado';
                    }
                }
            })
            .catch(error => {
                console.error('Erro ao carregar configuração Asaas:', error);
            });
        }

        // Salvar configuração do Asaas
        function salvarConfiguracaoAsaas() {
            const data = {
                tenant_id: <?php echo $tenant['id']; ?>,
                filial_id: <?php echo $filial['id'] ?? 'null'; ?>,
                asaas_api_key: document.getElementById('asaas-api-key').value,
                asaas_customer_id: null, // Será criado automaticamente quando necessário
                asaas_environment: document.getElementById('asaas-environment').value,
                asaas_enabled: document.getElementById('asaas-enabled').checked
            };

            fetch('mvc/ajax/asaas_config.php?action=saveConfig', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(data)
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso', 'Configuração do Asaas salva com sucesso!', 'success');
                    // Recarregar configuração após salvar para garantir que o ambiente está atualizado
                    setTimeout(() => {
                        carregarConfiguracaoAsaas();
                    }, 500);
                } else {
                    Swal.fire('Erro', data.error || 'Erro ao salvar configuração', 'error');
                    // Recarregar configuração mesmo em caso de erro para mostrar estado atual
                    setTimeout(() => {
                        carregarConfiguracaoAsaas();
                    }, 500);
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao salvar configuração', 'error');
            });
        }

        // Testar conexão com Asaas (via PHP endpoint to avoid CORS)
        function testarConexaoAsaas() {
            const tenantId = <?php echo $tenant['id']; ?>;
            const filialId = <?php echo $filial['id'] ?? 'null'; ?>;
            
            Swal.fire({
                title: 'Testando Conexão...',
                html: '<p>Aguarde enquanto testamos a conexão com a API do Asaas</p><p class="text-muted small mt-2">Timeout: 10 segundos</p>',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            // Call PHP endpoint that uses cURL to test connection (avoids CORS issues)
            fetch(`mvc/ajax/asaas_config.php?action=testConnection&tenant_id=${tenantId}&filial_id=${filialId}`, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                }
            })
            .then(response => response.json())
            .then(result => {
                if (result.success) {
                    Swal.fire({
                        title: 'Conexão Bem-sucedida!',
                        html: `
                            <p class="mb-2">${result.message}</p>
                            <p class="text-muted small">${result.details}</p>
                            <div class="mt-3 p-2 bg-light rounded">
                                <small><strong>Status:</strong> ${result.statusCode} OK</small>
                            </div>
                        `,
                        icon: 'success',
                        confirmButtonText: 'Ótimo!'
                    });
                } else {
                    throw new Error(result.error || 'Erro desconhecido ao testar conexão');
                }
            })
            .catch(error => {
                console.error('Erro no teste:', error);
                
                Swal.fire({
                    title: 'Erro na Conexão',
                    html: `
                        <p class="mb-2">Não foi possível conectar com a API do Asaas</p>
                        <div class="mt-3 p-2 bg-light rounded text-start">
                            <small><strong>Erro:</strong> ${error.message}</small>
                        </div>
                    `,
                    icon: 'error',
                    confirmButtonText: 'Entendi'
                });
            });
        }

        // Atualizar configuração automaticamente
        function atualizarConfiguracaoAsaas() {
            // Esta função pode ser chamada quando campos são alterados
            // Por enquanto, apenas atualiza o status visual
            const apiKey = document.getElementById('asaas-api-key').value;
            const enabled = document.getElementById('asaas-enabled').checked;
            
            const statusBadge = document.getElementById('asaas-status-badge');
            if (enabled && apiKey) {
                statusBadge.className = 'badge bg-success me-2';
                statusBadge.innerHTML = '<i class="fas fa-check-circle me-1"></i>Configurado';
            } else {
                statusBadge.className = 'badge bg-warning me-2';
                statusBadge.innerHTML = '<i class="fas fa-exclamation-triangle me-1"></i>Não Configurado';
            }
        }

        // Criar ou buscar cliente no Asaas automaticamente
        function criarOuBuscarClienteAsaas() {
            const tenantId = <?php echo $tenant['id']; ?>;
            const filialId = <?php echo $filial['id'] ?? 'null'; ?>;
            
            Swal.fire({
                title: 'Criando/Buscando Cliente...',
                text: 'Aguarde enquanto criamos ou buscamos o cliente no Asaas',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            fetch(`mvc/ajax/asaas_config.php?action=createOrFindCustomer&tenant_id=${tenantId}&filial_id=${filialId}`, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                }
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Atualizar badge de status do cliente
                    const customerStatusBadge = document.getElementById('asaas-customer-status');
                    if (data.customer_id) {
                        customerStatusBadge.style.display = 'inline-block';
                    }
                    
                    Swal.fire({
                        title: 'Sucesso!',
                        text: data.message || 'Cliente criado/buscado com sucesso!',
                        icon: 'success',
                        confirmButtonText: 'Ótimo!'
                    });
                    
                    // Recarregar configuração para garantir sincronização
                    carregarConfiguracaoAsaas();
                } else {
                    Swal.fire({
                        title: 'Erro',
                        text: data.error || 'Erro ao criar/buscar cliente no Asaas',
                        icon: 'error',
                        confirmButtonText: 'Entendi'
                    });
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire({
                    title: 'Erro',
                    text: 'Erro ao criar/buscar cliente no Asaas',
                    icon: 'error',
                    confirmButtonText: 'Entendi'
                });
            });
        }

        // Load fiscal information
        function carregarInformacoesFiscais() {
            const tenantId = <?php echo $tenant['id']; ?>;
            const filialId = <?php echo $filial['id'] ?? 'null'; ?>;
            
            fetch(`mvc/ajax/fiscal_info.php?action=getFiscalInfo&tenant_id=${tenantId}&filial_id=${filialId}&source=db`, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                }
            })
            .then(response => response.json())
            .then(data => {
                if (data.success && data.data) {
                    const info = data.data;
                    if (document.getElementById('fiscal-cnpj')) {
                        document.getElementById('fiscal-cnpj').value = info.cnpj || '';
                        document.getElementById('fiscal-razao-social').value = info.razao_social || '';
                        document.getElementById('fiscal-nome-fantasia').value = info.nome_fantasia || '';
                        document.getElementById('fiscal-inscricao-estadual').value = info.inscricao_estadual || '';
                        
                        // New SEFAZ fields
                        if (info.ambiente) document.getElementById('fiscal-ambiente').value = info.ambiente;
                        if (info.regime_tributario) document.getElementById('fiscal-regime').value = info.regime_tributario;
                        if (info.csc) document.getElementById('fiscal-csc').value = info.csc;
                        if (info.csc_id) document.getElementById('fiscal-csc-id').value = info.csc_id;
                        if (info.proxima_nota) document.getElementById('fiscal-proxima-nota').value = info.proxima_nota;
                        if (info.serie) document.getElementById('fiscal-serie').value = info.serie;
                        
                        // Address fields
                        if (info.endereco) {
                            try {
                                const end = typeof info.endereco === 'string' ? JSON.parse(info.endereco) : info.endereco;
                                document.getElementById('fiscal-logradouro').value = end.logradouro || '';
                                document.getElementById('fiscal-numero').value = end.numero || '';
                                document.getElementById('fiscal-complemento').value = end.complemento || '';
                                document.getElementById('fiscal-bairro').value = end.bairro || '';
                                document.getElementById('fiscal-cidade').value = end.cidade || '';
                                document.getElementById('fiscal-uf').value = end.uf || '';
                                document.getElementById('fiscal-cep').value = end.cep || '';
                                document.getElementById('fiscal-ibge').value = end.codigo_ibge || '';
                            } catch (e) { console.error('Erro ao parsear endereço:', e); }
                        }
                        
                        if (info.certificado_vencimento) {
                            document.getElementById('certificado-status').innerHTML =
                                `<span class="text-success"><i class="fas fa-check-circle"></i> Certificado configurado (Vencimento: ${info.certificado_vencimento})</span>`;
                        }

                        // Contador / SMTP
                        if (info.auto_emitir_nfce !== undefined) document.getElementById('fiscal-auto-emitir').checked = info.auto_emitir_nfce;

                        if (info.contador_email)      document.getElementById('fiscal-contador-email').value      = info.contador_email;
                        if (info.contador_frequencia) document.getElementById('fiscal-contador-frequencia').value = info.contador_frequencia;
                        if (info.smtp_host)           document.getElementById('fiscal-smtp-host').value           = info.smtp_host;
                        if (info.smtp_port)           document.getElementById('fiscal-smtp-port').value           = info.smtp_port;
                        if (info.smtp_user)           document.getElementById('fiscal-smtp-user').value           = info.smtp_user;
                        if (info.smtp_pass)           document.getElementById('fiscal-smtp-pass').value           = info.smtp_pass;
                        if (info.smtp_from)           document.getElementById('fiscal-smtp-from').value           = info.smtp_from;
                        if (info.smtp_from_name)      document.getElementById('fiscal-smtp-from-name').value      = info.smtp_from_name;
                        if (info.contador_email)      document.getElementById('contador-smtp-section').style.display = '';
                        if (info.contador_frequencia) {
                            const freq = info.contador_frequencia;
                            const label = freq === 'mensal' ? 'Mensal (dia 1º)' : freq === 'semanal' ? 'Semanal (segunda-feira)' : '';
                            const hist = info.ultimo_envio ? ` • Último envio: ${info.ultimo_envio}` : '';
                            document.getElementById('contador-email-status').innerHTML =
                                `<span class="text-success small"><i class="fas fa-check-circle me-1"></i>${label} ativado${hist}</span>`;
                        }
                    }
                }
            })
            .catch(error => {
                console.error('Erro ao carregar informações fiscais:', error);
            });
        }

        function processarCertificadoDigital() {
            const fileInput = document.getElementById('certificado-file');
            const senha = document.getElementById('certificado-senha').value;
            
            if (!fileInput.files.length) {
                Swal.fire('Erro', 'Selecione o arquivo do certificado (.pfx ou .p12)', 'error');
                return;
            }
            
            if (!senha) {
                Swal.fire('Erro', 'Informe a senha do certificado', 'error');
                return;
            }
            
            const formData = new FormData();
            formData.append('certificado', fileInput.files[0]);
            formData.append('senha', senha);
            formData.append('tenant_id', <?php echo $tenant['id']; ?>);
            
            Swal.fire({
                title: 'Processando Certificado...',
                text: 'Extraindo dados e consultando CNPJ',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });
            
            fetch('mvc/ajax/fiscal_info.php?action=processar_certificado', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Preencher campos
                    document.getElementById('fiscal-cnpj').value = data.dados.cnpj || '';
                    document.getElementById('fiscal-razao-social').value = data.dados.razao_social || '';
                    document.getElementById('fiscal-nome-fantasia').value = data.dados.nome_fantasia || '';
                    
                    if (data.dados.inscricao_estadual) {
                        document.getElementById('fiscal-inscricao-estadual').value = data.dados.inscricao_estadual;
                    }

                    // Preencher endereço
                    if (data.dados.endereco) {
                        const end = data.dados.endereco;
                        document.getElementById('fiscal-logradouro').value = end.logradouro || '';
                        document.getElementById('fiscal-numero').value = end.numero || '';
                        document.getElementById('fiscal-complemento').value = end.complemento || '';
                        document.getElementById('fiscal-bairro').value = end.bairro || '';
                        document.getElementById('fiscal-cidade').value = end.cidade || '';
                        document.getElementById('fiscal-uf').value = end.uf || '';
                        document.getElementById('fiscal-cep').value = end.cep || '';
                        document.getElementById('fiscal-ibge').value = end.codigo_ibge || '';
                    }
                    
                    document.getElementById('certificado-status').innerHTML = 
                        `<span class="text-success"><i class="fas fa-check-circle"></i> Certificado válido até ${data.dados.vencimento}</span>`;
                    
                    Swal.fire('Sucesso', 'Dados extraídos com sucesso!', 'success');
                } else {
                    Swal.fire('Erro', data.error || 'Erro ao processar certificado', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro na comunicação com o servidor', 'error');
            });
        }

        function salvarConfiguracaoSefaz() {
            const data = {
                tenant_id: <?php echo $tenant['id']; ?>,
                filial_id: <?php echo $filial['id'] ?? 'null'; ?>,
                cnpj: document.getElementById('fiscal-cnpj').value,
                razao_social: document.getElementById('fiscal-razao-social').value,
                nome_fantasia: document.getElementById('fiscal-nome-fantasia').value,
                inscricao_estadual: document.getElementById('fiscal-inscricao-estadual').value,
                ambiente: document.getElementById('fiscal-ambiente').value,
                regime_tributario: document.getElementById('fiscal-regime').value,
                csc: document.getElementById('fiscal-csc').value,
                csc_id: document.getElementById('fiscal-csc-id').value,
                proxima_nota: document.getElementById('fiscal-proxima-nota').value,
                serie: document.getElementById('fiscal-serie').value,
                auto_emitir_nfce:    document.getElementById('fiscal-auto-emitir').checked,
                contador_email:      document.getElementById('fiscal-contador-email').value,
                contador_frequencia: document.getElementById('fiscal-contador-frequencia').value,
                smtp_host:           document.getElementById('fiscal-smtp-host').value,
                smtp_port:           document.getElementById('fiscal-smtp-port').value,
                smtp_user:           document.getElementById('fiscal-smtp-user').value,
                smtp_pass:           document.getElementById('fiscal-smtp-pass').value,
                smtp_from:           document.getElementById('fiscal-smtp-from').value,
                smtp_from_name:      document.getElementById('fiscal-smtp-from-name').value,
                endereco: {
                    logradouro: document.getElementById('fiscal-logradouro').value,
                    numero: document.getElementById('fiscal-numero').value,
                    complemento: document.getElementById('fiscal-complemento').value,
                    bairro: document.getElementById('fiscal-bairro').value,
                    cidade: document.getElementById('fiscal-cidade').value,
                    uf: document.getElementById('fiscal-uf').value,
                    cep: document.getElementById('fiscal-cep').value,
                    codigo_ibge: document.getElementById('fiscal-ibge').value
                }
            };
            
            Swal.fire({
                title: 'Salvando...',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });
            
            fetch('mvc/ajax/fiscal_info.php?action=salvar_config_sefaz', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data)
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso', 'Configuração SEFAZ salva com sucesso!', 'success');
                } else {
                    Swal.fire('Erro', data.error || 'Erro ao salvar', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro na comunicação', 'error');
            });
        }

        // Mostra/oculta seção SMTP quando e-mail é preenchido
        document.addEventListener('DOMContentLoaded', () => {
            const emailInput = document.getElementById('fiscal-contador-email');
            if (emailInput) {
                emailInput.addEventListener('input', () => {
                    document.getElementById('contador-smtp-section').style.display =
                        emailInput.value.trim() ? '' : 'none';
                });
            }
        });

        function enviarRelatorioManual() {
            const email = document.getElementById('fiscal-contador-email').value.trim();
            if (!email) { Swal.fire('Atenção', 'Informe o e-mail do contador antes.', 'warning'); return; }
            Swal.fire({
                title: 'Enviar relatório agora?',
                html: `Será enviado o relatório do <strong>mês atual</strong> para <strong>${email}</strong>.`,
                icon: 'question', showCancelButton: true,
                confirmButtonText: 'Enviar', cancelButtonText: 'Cancelar'
            }).then(r => {
                if (!r.isConfirmed) return;
                Swal.fire({ title: 'Enviando...', text: 'Pode levar até 30 segundos...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
                const controller = new AbortController();
                const timeoutId  = setTimeout(() => controller.abort(), 35000);
                fetch('mvc/ajax/fiscal_info.php?action=enviar_relatorio_contador', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ tenant_id: <?php echo $tenant['id']; ?> }),
                    signal: controller.signal
                })
                .then(r => { clearTimeout(timeoutId); return r.json(); })
                .then(d => {
                    if (d.success) Swal.fire('Enviado!', d.message || 'Relatório enviado com sucesso.', 'success');
                    else           Swal.fire('Erro', d.error || 'Falha ao enviar.', 'error');
                })
                .catch(e => {
                    clearTimeout(timeoutId);
                    const msg = e.name === 'AbortError' ? 'Tempo esgotado. Verifique as configurações de SMTP e tente novamente.' : 'Falha de comunicação.';
                    Swal.fire('Erro', msg, 'error');
                });
            });
        }

        function testarConexaoSefaz() {
            Swal.fire({
                title: 'Testando Status SEFAZ...',
                text: 'Consultando servidores do governo',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });
            
            const tenantId = <?php echo $tenant['id']; ?>;
            fetch(`mvc/ajax/fiscal_info.php?action=testar_status_sefaz&tenant_id=${tenantId}`)
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Online', data.message || 'Servidores SEFAZ respondendo corretamente!', 'success');
                } else {
                    Swal.fire('Erro', data.error || 'Servidores SEFAZ indisponíveis ou erro de configuração', 'error');
                }
            })
            .catch(error => {
                Swal.fire('Erro', 'Falha ao testar conexão', 'error');
            });
        }

        // Salvar informações fiscais
        function salvarInformacoesFiscais() {
            const cnpj = document.getElementById('fiscal-cnpj').value;
            const razaoSocial = document.getElementById('fiscal-razao-social').value;
            const municipalServiceId = document.getElementById('fiscal-municipal-service-id').value;
            const municipalServiceCode = document.getElementById('fiscal-municipal-service-code').value;

            if (!cnpj || !razaoSocial || !municipalServiceId || !municipalServiceCode) {
                Swal.fire('Atenção', 'Preencha todos os campos obrigatórios (CNPJ, Razão Social, ID e Código do Serviço Municipal)', 'warning');
                return;
            }

            const data = {
                tenant_id: <?php echo $tenant['id']; ?>,
                filial_id: <?php echo $filial['id'] ?? 'null'; ?>,
                cnpj: cnpj,
                razao_social: razaoSocial,
                nome_fantasia: document.getElementById('fiscal-nome-fantasia').value,
                inscricao_estadual: document.getElementById('fiscal-inscricao-estadual').value,
                municipal_service_id: municipalServiceId,
                municipal_service_code: municipalServiceCode,
                endereco: {
                    logradouro: '',
                    numero: '',
                    complemento: '',
                    bairro: '',
                    cidade: '',
                    uf: '',
                    cep: ''
                }
            };

            Swal.fire({
                title: 'Salvando...',
                text: 'Aguarde enquanto salvamos suas informações fiscais',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            fetch('mvc/ajax/fiscal_info.php?action=createOrUpdateFiscalInfo', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(data)
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire('Sucesso', 'Informações fiscais salvas com sucesso!', 'success');
                    carregarInformacoesFiscais(); // Reload data
                } else {
                    Swal.fire('Erro', data.error || 'Erro ao salvar informações fiscais', 'error');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao salvar informações fiscais', 'error');
            });
        }

        // Carregar opções municipais
        function carregarOpcoesMunicipais() {
            Swal.fire({
                title: 'Carregando Opções Municipais...',
                text: 'Aguarde enquanto carregamos as opções disponíveis',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            fetch('mvc/ajax/fiscal_info.php?action=listMunicipalOptions', {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                }
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        title: 'Opções Municipais Carregadas',
                        text: 'As opções municipais foram carregadas com sucesso. Verifique os campos de serviço municipal.',
                        icon: 'success',
                        confirmButtonText: 'Ótimo!'
                    });
                } else {
                    Swal.fire({
                        title: 'Erro',
                        text: data.error || 'Não foi possível carregar as opções municipais',
                        icon: 'error',
                        confirmButtonText: 'Entendi'
                    });
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                Swal.fire('Erro', 'Erro ao carregar opções municipais', 'error');
            });
        }

        // Abrir gestão de notas fiscais
        function abrirGestaoNotasFiscais() {
            window.location.href = 'index.php?view=notas_fiscais';
        }

        // Criar nota fiscal de pedido
        function criarNotaFiscalPedido() {
            Swal.fire({
                title: 'Criar Nota Fiscal',
                text: 'Esta funcionalidade abrirá uma lista de pedidos para seleção',
                icon: 'info',
                showCancelButton: true,
                confirmButtonText: 'Continuar',
                cancelButtonText: 'Cancelar'
            }).then((result) => {
                if (result.isConfirmed) {
                    // Aqui você pode implementar a lógica para selecionar pedidos
                    Swal.fire('Info', 'Funcionalidade será implementada em breve', 'info');
                }
            });
        }

        // Abrir configuração avançada
        function abrirConfiguracaoAvancada() {
            window.open('index.php?view=asaas_config', '_blank');
        }

        // Toggle password visibility
        function togglePasswordVisibility(inputId) {
            const input = document.getElementById(inputId);
            const button = input.nextElementSibling;
            const icon = button.querySelector('i');
            
            if (input.type === 'password') {
                input.type = 'text';
                icon.className = 'fas fa-eye-slash';
            } else {
                input.type = 'password';
                icon.className = 'fas fa-eye';
            }
        }

        // Formatação de CNPJ
        function formatarCNPJ(input) {
            let value = input.value.replace(/\D/g, '');
            if (value.length <= 14) {
                value = value.replace(/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/, '$1.$2.$3/$4-$5');
                input.value = value;
            }
        }

        // Adicionar event listeners quando a página carregar
        document.addEventListener('DOMContentLoaded', function() {
            // Carregar configuração do Asaas
            carregarConfiguracaoAsaas();
            
            // Carregar informações fiscais
            carregarInformacoesFiscais();
            
            // Adicionar formatação de CNPJ
            const cnpjInput = document.getElementById('fiscal-cnpj');
            if (cnpjInput) {
                cnpjInput.addEventListener('input', function() {
                    formatarCNPJ(this);
                });
            }
        });

    </script>
    
    <!-- Sidebar JavaScript -->
    <script src="assets/js/sidebar.js"></script>
    
    <!-- Mobile Menu Component -->
    <?php include __DIR__ . '/components/mobile_menu.php'; ?>
                </div>
            </div>
        </div>
    </div>
    <script>
    // Seções de Configurações recolhíveis (todas fechadas ao abrir a tela).
    (function () {
        function alterna(card, abrir) {
            var aberto = abrir === undefined ? !card.classList.contains('cc-open') : abrir;
            card.classList.toggle('cc-open', aberto);
            card.firstElementChild.setAttribute('aria-expanded', aberto ? 'true' : 'false');
        }
        var cards = [].filter.call(document.querySelectorAll('.config-card'), function (c) {
            return c.firstElementChild && c.firstElementChild.tagName === 'H5';
        });
        cards.forEach(function (card) {
            var h = card.firstElementChild;
            h.setAttribute('role', 'button');
            h.setAttribute('tabindex', '0');
            h.setAttribute('aria-expanded', 'false');
            h.addEventListener('click', function (e) {
                if (e.target.closest('a,button,input,select')) return;
                alterna(card);
            });
            h.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); alterna(card); }
            });
        });
        // Abre a seção certa quando a página é aberta com um destino: ?golpay=ok|erro ou #id (dentro de uma seção).
        var alvo = null;
        if (/[?&]golpay=/.test(location.search)) alvo = document.getElementById('golpay-card');
        else if (location.hash.length > 1) {
            try { var el = document.querySelector(location.hash); alvo = el && el.closest('.config-card'); } catch (e) {}
        }
        if (alvo && cards.indexOf(alvo) !== -1) {
            alterna(alvo, true);
            setTimeout(function () { alvo.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 100);
        }
    })();
    </script>
</body>
</html>

