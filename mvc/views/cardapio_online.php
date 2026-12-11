<?php
// Página pública: erros vão para o log, nunca para a tela do cliente
error_reporting(E_ALL);
ini_set('display_errors', 0);

$config = null;
$db = null;

try {
    $config = \System\Config::getInstance();
    $db = \System\Database::getInstance();

    // Get filial_id from URL parameter
    $filialId = $_GET['filial'] ?? null;
    $tenantId = $_GET['tenant'] ?? null;
    $mesaId = $_GET['mesa'] ?? $_GET['comanda'] ?? null;
    $modoOperacaoLocal = isset($_GET['comanda']) ? 'comanda' : (isset($_GET['mesa']) ? 'mesa' : null);

    if (!$filialId || !$tenantId) {
        http_response_code(404);
        die('Parâmetros inválidos. Acesso: ?view=cardapio_online&tenant=ID&filial=ID');
    }

    // Get filial data with tenant info
    $filial = $db->fetch(
        "SELECT f.*, t.nome as tenant_nome, t.cor_primaria as tenant_cor_primaria, t.asaas_api_key, t.asaas_enabled, t.asaas_api_url
         FROM filiais f
         INNER JOIN tenants t ON f.tenant_id = t.id
         WHERE f.id = ? AND f.tenant_id = ? AND f.cardapio_online_ativo = true AND f.status = 'ativo'",
        [$filialId, $tenantId]
    );

    if (!$filial) {
        http_response_code(404);
        die('Cardápio online não disponível para esta filial.');
    }
} catch (\Exception $e) {
    error_log('Cardapio Online Error: ' . $e->getMessage());
    error_log('Stack trace: ' . $e->getTraceAsString());
    
    http_response_code(500);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Erro</title></head><body>';
    echo '<h1>Erro ao carregar cardápio online</h1>';
    echo '<p><strong>Erro:</strong> ' . htmlspecialchars($e->getMessage()) . '</p>';
    echo '</body></html>';
    exit;
}

// GolPay: pagamento por PIX/FGOL com cashback (só se a filial estiver conectada)
$golpayAtivo = false;
try {
    $golpayAtivo = (bool) $db->fetch("SELECT 1 FROM golpay_config WHERE tenant_id = ? AND filial_id = ? AND ativo = TRUE", [$tenantId, $filialId]);
} catch (\Throwable $e) { $golpayAtivo = false; }

// Get color from filial_settings or use tenant/filial default
$corSetting = $db->fetch(
    "SELECT setting_value FROM filial_settings WHERE tenant_id = ? AND filial_id = ? AND setting_key = 'cor_primaria'",
    [$tenantId, $filialId]
);

if ($corSetting && $corSetting['setting_value']) {
    $filial['cor_primaria'] = $corSetting['setting_value'];
} elseif (!$filial['cor_primaria']) {
    $filial['cor_primaria'] = $filial['tenant_cor_primaria'] ?? '#FFD700';
}

// Fetch Bairros for delivery
$bairrosEntrega = [];
try {
    $bairrosEntrega = $db->fetchAll(
        "SELECT * FROM taxa_entrega_bairros WHERE tenant_id = ? AND filial_id = ? AND ativo = true ORDER BY bairro ASC",
        [$tenantId, $filialId]
    );
} catch (\Exception $e) {
    // Tabela não existe ou erro, ignorar
}

// Get products - check if column exists first
$hasExibirCardapioColumn = false;
try {
    $columnCheck = $db->fetch("
        SELECT 1 
        FROM information_schema.columns 
        WHERE table_schema = 'public' 
          AND table_name = 'produtos' 
          AND column_name = 'exibir_cardapio_online'
        LIMIT 1
    ");
    $hasExibirCardapioColumn = !empty($columnCheck);
} catch (\Exception $e) {
    // Column check failed, assume it doesn't exist
    $hasExibirCardapioColumn = false;
}

// Build query based on whether column exists
if ($hasExibirCardapioColumn) {
    $produtos = $db->fetchAll(
        "SELECT p.*, c.nome as categoria_nome 
         FROM produtos p 
         LEFT JOIN categorias c ON p.categoria_id = c.id 
         WHERE p.tenant_id = ? AND p.filial_id = ? AND p.ativo = true 
           AND (p.exibir_cardapio_online IS NULL OR p.exibir_cardapio_online = true)
         ORDER BY c.nome, p.nome",
        [$tenantId, $filialId]
    );
} else {
    // Column doesn't exist yet - query without it
    $produtos = $db->fetchAll(
        "SELECT p.*, c.nome as categoria_nome 
         FROM produtos p 
         LEFT JOIN categorias c ON p.categoria_id = c.id 
         WHERE p.tenant_id = ? AND p.filial_id = ? AND p.ativo = true
         ORDER BY c.nome, p.nome",
        [$tenantId, $filialId]
    );
}

// Get most sold products - baseado em quantidades vendidas nos últimos 15 dias
$produtosMaisVendidos = [];
try {
    // Build WHERE clause for exibir_cardapio_online
    $whereExibirCardapio = '';
    if ($hasExibirCardapioColumn) {
        $whereExibirCardapio = 'AND (p.exibir_cardapio_online IS NULL OR p.exibir_cardapio_online = true)';
    }
    
    // Query para buscar os 10 produtos mais vendidos baseado em QUANTIDADE vendida nos últimos 15 dias
    // Ordenar por total_quantidade DESC (quantidade total vendida) como critério principal
    $produtosMaisVendidos = $db->fetchAll(
        "SELECT p.*, c.nome as categoria_nome, 
                COALESCE(SUM(pi.quantidade), 0) as total_quantidade,
                COUNT(DISTINCT pi.pedido_id) as total_pedidos
         FROM produtos p
         LEFT JOIN categorias c ON p.categoria_id = c.id
         LEFT JOIN pedido_itens pi ON p.id = pi.produto_id AND pi.tenant_id = ? AND pi.filial_id = ?
         LEFT JOIN pedido ped ON pi.pedido_id = ped.idpedido 
             AND ped.status_pagamento = 'quitado'
             AND ped.data >= CURRENT_DATE - INTERVAL '15 days'
         WHERE p.tenant_id = ? AND p.filial_id = ? AND p.ativo = true
           $whereExibirCardapio
         GROUP BY p.id, c.nome
         HAVING COALESCE(SUM(pi.quantidade), 0) > 0
         ORDER BY total_quantidade DESC, total_pedidos DESC
         LIMIT 10",
        [$tenantId, $filialId, $tenantId, $filialId]
    );
    
    error_log("Cardapio Online - Produtos mais vendidos encontrados: " . count($produtosMaisVendidos));
} catch (\Exception $e) {
    error_log("Erro ao buscar produtos mais vendidos: " . $e->getMessage());
    $produtosMaisVendidos = [];
}

// Se não houver produtos com vendas nos últimos 15 dias, usar fallback: produtos mais recentes
if (empty($produtosMaisVendidos)) {
    try {
        $whereExibirCardapio = '';
        if ($hasExibirCardapioColumn) {
            $whereExibirCardapio = 'AND (p.exibir_cardapio_online IS NULL OR p.exibir_cardapio_online = true)';
        }
        
        // Fallback: produtos mais recentes primeiro
        $produtosMaisVendidos = $db->fetchAll(
            "SELECT p.*, c.nome as categoria_nome 
             FROM produtos p 
             LEFT JOIN categorias c ON p.categoria_id = c.id 
             WHERE p.tenant_id = ? AND p.filial_id = ? AND p.ativo = true 
               $whereExibirCardapio
             ORDER BY p.id DESC
             LIMIT 10",
            [$tenantId, $filialId]
        );
        error_log("Cardapio Online - Usando fallback (produtos recentes): " . count($produtosMaisVendidos));
    } catch (\Exception $e) {
        error_log("Erro ao buscar produtos fallback mais vendidos: " . $e->getMessage());
        $produtosMaisVendidos = [];
    }
}

// Get promotional products (products with em_promocao = true and preco_promocional set)
$hasEmPromocao = false;
$hasPrecoPromocional = false;
try {
    $columnCheck = $db->fetch("
        SELECT 1 
        FROM information_schema.columns 
        WHERE table_schema = 'public' 
          AND table_name = 'produtos' 
          AND column_name = 'em_promocao'
        LIMIT 1
    ");
    $hasEmPromocao = !empty($columnCheck);
    
    $columnCheck = $db->fetch("
        SELECT 1 
        FROM information_schema.columns 
        WHERE table_schema = 'public' 
          AND table_name = 'produtos' 
          AND column_name = 'preco_promocional'
        LIMIT 1
    ");
    $hasPrecoPromocional = !empty($columnCheck);
} catch (\Exception $e) {
    $hasEmPromocao = false;
    $hasPrecoPromocional = false;
}

// Get promotional products - SIMPLIFICADO: query direta
$produtosPromocao = [];
try {
    // Query simples e direta
    if ($hasExibirCardapioColumn) {
        $produtosPromocao = $db->fetchAll(
            "SELECT p.*, c.nome as categoria_nome 
             FROM produtos p 
             LEFT JOIN categorias c ON p.categoria_id = c.id 
             WHERE p.tenant_id = ? AND p.filial_id = ? 
               AND p.ativo = true 
               AND (p.exibir_cardapio_online IS NULL OR p.exibir_cardapio_online = true)
               AND p.em_promocao = true
               AND p.preco_promocional IS NOT NULL 
               AND p.preco_promocional > 0
             ORDER BY RANDOM()
             LIMIT 10",
            [$tenantId, $filialId]
        );
    } else {
        $produtosPromocao = $db->fetchAll(
            "SELECT p.*, c.nome as categoria_nome 
             FROM produtos p 
             LEFT JOIN categorias c ON p.categoria_id = c.id 
             WHERE p.tenant_id = ? AND p.filial_id = ? 
               AND p.ativo = true
               AND p.em_promocao = true
               AND p.preco_promocional IS NOT NULL 
               AND p.preco_promocional > 0
             ORDER BY RANDOM()
             LIMIT 10",
            [$tenantId, $filialId]
        );
    }
} catch (\Exception $e) {
    error_log("Erro ao buscar produtos em promoção: " . $e->getMessage());
    $produtosPromocao = [];
}

// Não usar fallback - só mostrar produtos realmente em promoção

// Debug simples
error_log("Cardapio Online - Mais Vendidos: " . count($produtosMaisVendidos) . ", Promoção: " . count($produtosPromocao));

// Group products by category
$produtosPorCategoria = [];
$categoriasInfo = [];
foreach ($produtos as $produto) {
    $categoria = $produto['categoria_nome'] ?? 'Outros';
    $categoriaId = $produto['categoria_id'] ?? 0;
    
    if (!isset($produtosPorCategoria[$categoria])) {
        $produtosPorCategoria[$categoria] = [];
        $categoriasInfo[$categoria] = [
            'id' => $categoriaId,
            'nome' => $categoria,
            'imagem' => null // Can be extended later
        ];
    }
    $produtosPorCategoria[$categoria][] = $produto;
}

// Sort categories in descending order (Z to A)
require_once __DIR__ . '/../../system/CategoriaHelper.php';
$ordemCategorias = \System\CategoriaHelper::ordenarNomes(
    array_keys($produtosPorCategoria),
    \System\CategoriaHelper::ordensDoCardapio($db, $tenantId, $filialId)
);
$produtosPorCategoria = array_replace(array_flip($ordemCategorias), $produtosPorCategoria);
$categoriasInfo = array_replace(array_flip($ordemCategorias), $categoriasInfo);

// Parse opening hours - support multiple periods per day
$horarios = json_decode($filial['horario_funcionamento'] ?? '{}', true);
if (empty($horarios)) {
    $horarios = [
        'segunda' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
        'terca' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
        'quarta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
        'quinta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
        'sexta' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
        'sabado' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]],
        'domingo' => ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]]
    ];
} else {
    foreach ($horarios as $dia => $horarioConfig) {
        if (!is_array($horarioConfig)) {
            $horarios[$dia] = ['aberto' => true, 'periodos' => [['inicio' => '08:00', 'fim' => '22:00']]];
            continue;
        }
        
        if (isset($horarioConfig['inicio']) && isset($horarioConfig['fim']) && !isset($horarioConfig['periodos'])) {
            $horarios[$dia] = [
                'aberto' => $horarioConfig['aberto'] ?? true,
                'periodos' => [['inicio' => $horarioConfig['inicio'], 'fim' => $horarioConfig['fim']]]
            ];
        } elseif (!isset($horarioConfig['periodos'])) {
            $horarios[$dia]['periodos'] = [['inicio' => '08:00', 'fim' => '22:00']];
        }
    }
}

// Check if currently open - using establishment timezone
$isOpen = false;
$diaAtualKey = \System\TimeHelper::currentDayName($filialId);
$horarioHoje = $horarios[$diaAtualKey] ?? null;

if ($horarioHoje && $horarioHoje['aberto'] && isset($horarioHoje['periodos'])) {
    $horaAtual = \System\TimeHelper::currentHour($filialId);
    foreach ($horarioHoje['periodos'] as $periodo) {
        if ($horaAtual >= $periodo['inicio'] && $horaAtual <= $periodo['fim']) {
            $isOpen = true;
            break;
        }
    }
}

// Format opening hours for display
$diasSemana = [
    'segunda' => 'Segunda',
    'terca' => 'Terça',
    'quarta' => 'Quarta',
    'quinta' => 'Quinta',
    'sexta' => 'Sexta',
    'sabado' => 'Sábado',
    'domingo' => 'Domingo'
];

// Use filial logo or tenant logo
$logoUrl = $filial['logo_url'] ?? null;
if (!$logoUrl) {
    $tenant = $db->fetch("SELECT logo_url FROM tenants WHERE id = ?", [$tenantId]);
    $logoUrl = $tenant['logo_url'] ?? null;
}

// Get primary color
$primaryColor = $filial['cor_primaria'] ?? '#FFD700';

// Cor do texto sobre a cor primária (contraste automático)
$onPrimary = '#fff';
$hexCor = ltrim($primaryColor, '#');
if (strlen($hexCor) === 3) {
    $hexCor = $hexCor[0] . $hexCor[0] . $hexCor[1] . $hexCor[1] . $hexCor[2] . $hexCor[2];
}
if (preg_match('/^[0-9a-fA-F]{6}$/', $hexCor)) {
    $lum = (0.299 * hexdec(substr($hexCor, 0, 2)) + 0.587 * hexdec(substr($hexCor, 2, 2)) + 0.114 * hexdec(substr($hexCor, 4, 2))) / 255;
    $onPrimary = $lum > 0.6 ? '#111' : '#fff';
}

// Dados enxutos para o cardápio moderno (JS)
function mmSlim($p) {
    return [
        'id' => (int)($p['id'] ?? 0),
        'nome' => $p['nome'] ?? '',
        'descricao' => $p['descricao'] ?? '',
        'imagem' => $p['imagem'] ?? null,
        'preco_normal' => (float)($p['preco_normal'] ?? 0),
        'preco_promocional' => isset($p['preco_promocional']) ? (float)$p['preco_promocional'] : null,
        'em_promocao' => !empty($p['em_promocao']),
        'categoria_nome' => $p['categoria_nome'] ?? null,
    ];
}
$mmCategorias = [];
foreach ($produtosPorCategoria as $mmNome => $mmLista) {
    $mmImg = null;
    foreach ($mmLista as $mmP) {
        if (!empty($mmP['imagem'])) { $mmImg = $mmP['imagem']; break; }
    }
    $mmCategorias[] = ['nome' => $mmNome, 'imagem' => $mmImg, 'produtos' => array_map('mmSlim', $mmLista)];
}
$mmPromocoes = array_map('mmSlim', $produtosPromocao ?? []);
$mmMaisVendidos = array_map('mmSlim', $produtosMaisVendidos ?? []);
$mmJsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

// Get payment methods - check if there's a configuration
$formasPagamento = [];
if ($filial['aceita_pagamento_online'] || $filial['aceita_pagamento_na_hora']) {
    $formasPagamento[] = ['nome' => 'Dinheiro', 'icone' => 'money-bill'];
    $formasPagamento[] = ['nome' => 'Pix', 'icone' => 'qrcode', 'chave' => 'CNPJ ' . ($filial['cnpj'] ?? '')];
    if ($filial['aceita_pagamento_online']) {
        $formasPagamento[] = ['nome' => 'Cartão de Crédito', 'icone' => 'credit-card'];
        $formasPagamento[] = ['nome' => 'Cartão de Débito', 'icone' => 'credit-card'];
    }
}

// Get delivery maps webhook URL
$deliveryMapsWebhookUrl = $config->getEnv('DELIVERY_MAPS_WEBHOOK_URL') ?? '';

// Parse address for display
$enderecoCompleto = $filial['endereco'] ?? '';
$enderecoParts = explode(',', $enderecoCompleto);
$enderecoRua = trim($enderecoParts[0] ?? '');
$enderecoBairro = '';
$enderecoCidade = '';
if (count($enderecoParts) > 1) {
    $enderecoBairro = trim($enderecoParts[1] ?? '');
}
if (count($enderecoParts) > 2) {
    $enderecoCidade = trim($enderecoParts[2] ?? '');
}

// Dados do cabeçalho
if ($horarioHoje && !empty($horarioHoje['aberto']) && !empty($horarioHoje['periodos'])) {
    $heroHorario = implode(' · ', array_map(function ($per) { return $per['inicio'] . '–' . $per['fim']; }, $horarioHoje['periodos']));
} else {
    $heroHorario = 'Fechado hoje';
}
$heroEntregaMin = (int)($filial['tempo_medio_preparo'] ?? 20) + 10;
$heroEndereco = trim($enderecoRua . ($enderecoBairro ? ' · ' . $enderecoBairro : ''));
$heroFone = preg_replace('/\D/', '', $filial['telefone'] ?? '');
if (strlen($heroFone) >= 10 && strlen($heroFone) <= 11) {
    $heroFone = '55' . $heroFone;
}

// ---------- SEO: título, descrição, canonical, Open Graph e dados estruturados (Restaurant + Menu) ----------
try {
    $seoBase = \System\Tema::baseUrl();
    $seoUrl = $seoBase['url'] . 'index.php?view=cardapio_online&tenant=' . (int)$tenantId . '&filial=' . (int)$filialId;
    $seoAbs = function ($u) use ($seoBase) {
        if (!$u) { return null; }
        return preg_match('~^https?://~i', $u) ? $u : $seoBase['url'] . ltrim($u, '/');
    };
    $seoNome = trim((string)$filial['nome']);
    $seoCidade = trim((string)($filial['cidade'] ?? ''));
    $seoQtdProd = count($produtos);
    $seoQtdCat = count($produtosPorCategoria);
    $seoNomesCat = array_slice(array_values(array_filter(array_keys($produtosPorCategoria), fn($c) => $c && $c !== 'Outros')), 0, 5);
    $seoDesc = 'Veja o cardápio online do ' . $seoNome . ($seoCidade ? ' em ' . $seoCidade : '')
        . ' e faça seu pedido pelo celular, para entrega ou retirada.'
        . ($seoQtdProd ? ' ' . $seoQtdProd . ' produtos em ' . $seoQtdCat . ' categorias' . ($seoNomesCat ? ': ' . implode(', ', $seoNomesCat) : '') . '.' : '');
    $seoDesc = mb_strimwidth($seoDesc, 0, 300, '…');
    $seoImagem = $seoAbs($logoUrl);
    if (!$seoImagem) {
        foreach ($produtos as $seoP) { if (!empty($seoP['imagem'])) { $seoImagem = $seoAbs($seoP['imagem']); break; } }
    }

    $seoDias = ['segunda' => 'Monday', 'terca' => 'Tuesday', 'quarta' => 'Wednesday', 'quinta' => 'Thursday', 'sexta' => 'Friday', 'sabado' => 'Saturday', 'domingo' => 'Sunday'];
    $seoHorarios = [];
    foreach ($horarios as $seoDia => $seoCfg) {
        if (!isset($seoDias[$seoDia]) || empty($seoCfg['aberto'])) { continue; }
        foreach ((array)($seoCfg['periodos'] ?? []) as $seoPer) {
            if (!empty($seoPer['inicio']) && !empty($seoPer['fim'])) {
                $seoHorarios[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $seoDias[$seoDia], 'opens' => $seoPer['inicio'], 'closes' => $seoPer['fim']];
            }
        }
    }

    $seoSecoes = [];
    $seoItensTotal = 0;
    foreach ($produtosPorCategoria as $seoCatNome => $seoLista) {
        if ($seoItensTotal >= 150 || count($seoSecoes) >= 20) { break; }
        $seoItens = [];
        foreach ($seoLista as $seoP) {
            if ($seoItensTotal >= 150) { break; }
            $seoPreco = (!empty($seoP['em_promocao']) && !empty($seoP['preco_promocional']) && $seoP['preco_promocional'] > 0) ? $seoP['preco_promocional'] : $seoP['preco_normal'];
            $seoItem = ['@type' => 'MenuItem', 'name' => (string)$seoP['nome'], 'offers' => ['@type' => 'Offer', 'price' => number_format((float)$seoPreco, 2, '.', ''), 'priceCurrency' => 'BRL']];
            if (!empty($seoP['descricao'])) { $seoItem['description'] = mb_strimwidth(trim(strip_tags($seoP['descricao'])), 0, 200, '…'); }
            if (!empty($seoP['imagem'])) { $seoItem['image'] = $seoAbs($seoP['imagem']); }
            $seoItens[] = $seoItem;
            $seoItensTotal++;
        }
        if ($seoItens) { $seoSecoes[] = ['@type' => 'MenuSection', 'name' => (string)$seoCatNome, 'hasMenuItem' => $seoItens]; }
    }

    $seoRestaurante = array_filter([
        '@context' => 'https://schema.org',
        '@type' => 'Restaurant',
        '@id' => $seoUrl . '#restaurante',
        'name' => $seoNome,
        'url' => $seoUrl,
        'image' => $seoImagem,
        'description' => $seoDesc,
        'telephone' => strlen($heroFone) >= 12 ? '+' . $heroFone : null,
        'address' => !empty($filial['endereco']) ? ['@type' => 'PostalAddress', 'streetAddress' => $filial['endereco'], 'addressCountry' => 'BR'] : null,
        'openingHoursSpecification' => $seoHorarios ?: null,
        'hasMenu' => $seoSecoes ? ['@type' => 'Menu', 'name' => 'Cardápio de ' . $seoNome, 'url' => $seoUrl, 'hasMenuSection' => $seoSecoes] : null,
        'potentialAction' => ['@type' => 'OrderAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $seoUrl, 'actionPlatform' => ['http://schema.org/DesktopWebPlatform', 'http://schema.org/MobileWebPlatform']], 'deliveryMethod' => ['http://purl.org/goodrelations/v1#DeliveryModeOwnFleet', 'http://purl.org/goodrelations/v1#DeliveryModePickUp']],
    ], fn($v) => $v !== null && $v !== '');

    \System\Tema::seo([
        'title' => $seoNome . ' · Cardápio online' . ($seoCidade ? ' em ' . $seoCidade : ''),
        'description' => $seoDesc,
        'canonical' => $seoUrl,
        'image' => $seoImagem,
        'icone' => $logoUrl,
        'site_name' => $seoNome,
        'type' => 'restaurant.restaurant',
        // links de mesa/comanda são de uso interno do salão: não entram no Google
        'robots' => $mesaId ? 'noindex, follow' : 'index, follow, max-image-preview:large',
        'jsonld' => [$seoRestaurante],
    ]);
} catch (\Throwable $seoErro) {
    error_log('Cardapio SEO: ' . $seoErro->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($filial['nome']); ?> - Cardápio Online</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.1/src/bold/style.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.1/src/fill/style.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.1/src/duotone/style.css">
    
    <?php
    // Get pixel code from filial_settings
    $pixelSetting = $db->fetch(
        "SELECT setting_value FROM filial_settings WHERE tenant_id = ? AND filial_id = ? AND setting_key = 'pixel_rastreamento'",
        [$tenantId, $filialId]
    );
    
    if ($pixelSetting && !empty($pixelSetting['setting_value'])) {
        // Output pixel code directly (it should already be valid HTML/JavaScript)
        echo $pixelSetting['setting_value'];
    }
    ?>
    <style>
        :root {
            --primary-color: <?php echo $primaryColor; ?>;
            --header-bg: <?php echo $primaryColor; ?>;
            --on-primary: <?php echo $onPrimary; ?>;
        }
        
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #ffffff;
            overflow-x: hidden;
        }
        
        img, video, iframe {
            max-width: 100%;
            height: auto;
        }
        
        /* Header Styles */
        .header-yellow {
            background-color: var(--header-bg);
            padding: 2rem 0;
            text-align: center;
            position: relative;
        }
        
        .header-yellow .logo-container {
            margin-bottom: 1rem;
        }
        
        .header-yellow .logo-img {
            width: 120px;
            height: 120px;
            border-radius: 50%;
            object-fit: cover;
            border: 4px solid #000;
            background: white;
            padding: 5px;
            margin: 0 auto;
            display: block;
        }
        
        .header-yellow .logo-initials {
            width: 120px;
            height: 120px;
            border-radius: 50%;
            background: #000;
            color: var(--header-bg);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.5rem;
            font-weight: bold;
            margin: 0 auto;
            border: 4px solid #000;
        }
        
        .header-yellow .restaurant-name {
            font-size: 2.5rem;
            font-weight: bold;
            color: white;
            text-shadow: 2px 2px 4px rgba(0,0,0,0.3);
            margin-bottom: 0.5rem;
        }
        
        .status-badge {
            display: inline-block;
            padding: 0.5rem 1.5rem;
            border-radius: 25px;
            font-weight: bold;
            font-size: 0.9rem;
            margin-top: 0.5rem;
        }
        
        .status-badge.fechado {
            background-color: #dc3545;
            color: white;
        }
        
        .status-badge.aberto {
            background-color: #28a745;
            color: white;
        }
        
        /* Navigation Tabs */
        .nav-tabs-container {
            background: white;
            border-bottom: 2px solid #e0e0e0;
            padding: 0;
        }
        
        .nav-tabs-custom {
            display: flex;
            list-style: none;
            margin: 0;
            padding: 0;
            max-width: 1200px;
            margin: 0 auto;
        }
        
        .nav-tabs-custom .nav-item {
            flex: 1;
        }
        
        .nav-tabs-custom .nav-link {
            padding: 1rem 1.5rem;
            color: #666;
            text-decoration: none;
            border: none;
            border-bottom: 3px solid transparent;
            background: none;
            cursor: pointer;
            transition: all 0.3s;
            text-align: center;
            font-weight: 500;
        }
        
        .nav-tabs-custom .nav-link:hover {
            color: #333;
            background-color: #f5f5f5;
        }
        
        .nav-tabs-custom .nav-link.active {
            color: #000;
            border-bottom-color: var(--primary-color);
            font-weight: 600;
        }
        
        /* Main Content */
        .main-content-wrapper {
            max-width: 1200px;
            margin: 0 auto;
            padding: 2rem;
        }
        
        /* Permitir que carrosséis ultrapassem o padding do container quando necessário */
        .carousel-section {
            margin-left: -2rem;
            margin-right: -2rem;
            padding-left: 2rem;
            padding-right: 2rem;
        }
        
        .tab-content {
            display: none;
        }
        
        .tab-content.active {
            display: block;
        }
        
        /* Search Box */
        .search-container {
            margin-bottom: 2rem;
            position: relative;
        }
        
        .search-box {
            width: 100%;
            padding: 1rem 1rem 1rem 3.5rem;
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            font-size: 1rem;
            transition: border-color 0.3s;
        }
        
        .search-box:focus {
            outline: none;
            border-color: var(--primary-color);
        }
        
        .search-icon {
            position: absolute;
            left: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: #666;
            font-size: 1.2rem;
        }
        
        .search-box:focus + .search-icon {
            color: var(--primary-color);
        }
        
        .no-results {
            text-align: center;
            padding: 3rem 1rem;
            color: #666;
        }
        
        .no-results i {
            font-size: 3rem;
            margin-bottom: 1rem;
            color: #ccc;
        }
        
        /* Products Grid */
            .products-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
                gap: 1.5rem;
            margin-top: 2rem;
            overflow: visible;
        }
        
        .category-section {
            margin-bottom: 3rem;
        }
        
        .category-section.hidden {
            display: none;
        }
        
        .product-card {
            background: white;
            border-radius: 10px;
            overflow: visible;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            cursor: pointer;
            transition: transform 0.3s;
            position: relative;
        }
        
        .product-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }
        
        /* Tooltip para descrição do produto */
        
        .product-tooltip {
            position: absolute;
            bottom: calc(100% + 10px);
            left: 50%;
            transform: translateX(-50%) translateY(-10px);
            background: rgba(0, 0, 0, 0.9);
            color: white;
            padding: 10px 15px;
            border-radius: 8px;
            font-size: 0.9rem;
            white-space: normal;
            max-width: 250px;
            min-width: 150px;
            width: max-content;
            z-index: 1000;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.3s, transform 0.3s;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
            word-wrap: break-word;
            line-height: 1.4;
        }
        
        .product-tooltip::after {
            content: '';
            position: absolute;
            top: 100%;
            left: 50%;
            transform: translateX(-50%);
            border: 6px solid transparent;
            border-top-color: rgba(0, 0, 0, 0.9);
        }
        
        .product-card:hover .product-tooltip,
        .product-card-carousel:hover .product-tooltip {
            opacity: 1 !important;
            transform: translateX(-50%) translateY(0) !important;
            pointer-events: auto !important;
        }
        
        .product-card[data-has-description="true"]:hover {
            z-index: 1001;
        }
        
        .product-card-carousel[data-has-description="true"]:hover {
            z-index: 1001;
        }
        
        /* Tooltip ativo (mobile - quando clicado) */
        .product-tooltip.active {
            opacity: 1 !important;
            transform: translateX(-50%) translateY(0) !important;
            pointer-events: auto !important;
        }
        
        .product-card.tooltip-active,
        .product-card-carousel.tooltip-active {
            z-index: 1001;
        }
        
        /* Ícone de informação para mobile */
        .product-info-icon {
            position: absolute;
            top: 8px;
            right: 8px;
            width: 24px;
            height: 24px;
            background: rgba(0, 0, 0, 0.6);
            color: white;
            border-radius: 50%;
            display: none;
            align-items: center;
            justify-content: center;
            font-size: 0.75rem;
            cursor: pointer;
            z-index: 10;
            transition: background 0.2s;
        }
        
        .product-info-icon:hover {
            background: rgba(0, 0, 0, 0.8);
        }
        
        .product-info-icon.active {
            background: var(--primary-color, #FFD700);
        }
        
        /* Mostrar ícone apenas no mobile e quando houver descrição */
        @media (max-width: 768px) {
            .product-tooltip {
                max-width: 200px;
                font-size: 0.85rem;
                padding: 8px 12px;
            }
            
            .product-card[data-has-description="true"] .product-info-icon,
            .product-card-carousel[data-has-description="true"] .product-info-icon {
                display: flex;
            }
            
            /* Ajustar posição do tooltip no mobile para não sair da tela */
            .product-tooltip {
                bottom: auto;
                top: calc(100% + 10px);
                left: 50%;
                transform: translateX(-50%) translateY(10px);
            }
            
            .product-tooltip.active {
                transform: translateX(-50%) translateY(0) !important;
            }
            
            .product-tooltip::after {
                top: auto;
                bottom: 100%;
                border-top-color: transparent;
                border-bottom-color: rgba(0, 0, 0, 0.9);
            }
            
            /* Garantir que o tooltip não saia da tela no mobile */
            .product-card,
            .product-card-carousel {
                overflow: visible;
            }
        }
        
        /* Desktop: esconder ícone */
        @media (min-width: 769px) {
            .product-info-icon {
                display: none !important;
            }
        }
        
        .product-image {
            width: 100%;
            height: 150px;
            object-fit: cover;
            background: #f5f5f5;
        }
        
        .product-info {
            padding: 1rem;
        }
        
        .product-name {
            font-weight: 600;
            margin-bottom: 0.5rem;
            color: #333;
        }
        
        .product-price {
            font-size: 1.2rem;
            font-weight: bold;
            color: var(--primary-color);
        }
        
        .product-price-promo {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }
        
        .price-old {
            font-size: 0.9rem;
            color: #999;
            text-decoration: line-through;
        }
        
        .price-new {
            font-size: 1.2rem;
            font-weight: bold;
            color: #dc3545;
        }
        
        /* Carousel Styles - Implementação SIMPLES com grid */
        .carousel-section {
            margin: 3rem 0;
        }
        
        .carousel-title {
            font-size: 1.5rem;
            font-weight: 600;
            margin-bottom: 1.5rem;
            color: #333;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .carousel-title i {
            color: var(--primary-color);
        }
        
        .carousel-wrapper-simple {
            position: relative;
            width: 100%;
            max-width: 1200px;
            margin: 0 auto;
            overflow: visible;
        }
        
        .carousel-slider {
            position: relative;
            width: 100%;
            overflow: visible;
        }
        
        .carousel-slide {
            display: none;
        }
        
        .carousel-slide.active {
            display: grid !important;
            grid-template-columns: repeat(5, 1fr);
            gap: 1.5rem;
            width: 100%;
            animation: fadeIn 0.3s;
        }
        
        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        
        .carousel-item-simple {
            width: 100%;
            min-width: 0;
            display: block;
        }
        
        .product-card-carousel {
            background: white;
            border-radius: 10px;
            overflow: visible;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            cursor: pointer;
            transition: transform 0.3s;
            height: 100%;
            display: flex;
            flex-direction: column;
            align-items: center;
            position: relative;
            padding: 1rem;
        }
        
        .product-card-carousel:hover {
            transform: translateY(-5px);
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }
        
        .product-card-carousel .product-image {
            height: 150px;
            width: 150px;
            border-radius: 50%;
            object-fit: cover;
            border: 4px solid var(--primary-color);
            margin: 0 auto 1rem auto;
            display: block;
        }
        
        .product-card-carousel .product-info {
            padding: 0;
            flex: 1;
            display: flex;
            flex-direction: column;
            width: 100%;
            text-align: center;
        }
        
        .product-card-carousel .product-name {
            font-size: 0.95rem;
            margin-bottom: 0.5rem;
        }
        
        .product-card-carousel .product-price {
            font-size: 1.1rem;
            margin-top: auto;
        }
        
        /* Fallback image container também redondo */
        .product-card-carousel .product-image[style*="display: flex"],
        .product-card-carousel div.product-image {
            height: 150px !important;
            width: 150px !important;
            border-radius: 50% !important;
            border: 4px solid var(--primary-color) !important;
            margin: 0 auto 1rem auto !important;
            flex-shrink: 0;
        }
        
        .carousel-btn {
            background: var(--primary-color);
            border: none;
            width: 40px;
            height: 40px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.3s;
            color: #000;
            font-size: 1.2rem;
            flex-shrink: 0;
        }
        
        .carousel-btn:hover {
            background: #ffd700;
            transform: scale(1.1);
        }
        
        .carousel-btn:active {
            transform: scale(0.95);
        }
        
        /* Categories Grid */
        .categories-section {
            margin: 4rem 0;
        }
        
        .section-title {
            font-size: 1.5rem;
            font-weight: 600;
            margin-bottom: 2rem;
            color: #333;
        }
        
        .categories-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
            gap: 2rem;
        }
        
        .category-card {
            background: white;
            border-radius: 15px;
            overflow: hidden;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            cursor: pointer;
            transition: all 0.3s;
            display: flex;
            flex-direction: column;
        }
        
        .category-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 6px 20px rgba(0,0,0,0.15);
        }
        
        .category-image {
            width: 100%;
            height: 200px;
            object-fit: cover;
            background: linear-gradient(135deg, var(--primary-color), #ffd700);
        }
        
        .category-info {
            padding: 1.5rem;
            text-align: center;
        }
        
        .category-name {
            font-size: 1.2rem;
            font-weight: 600;
            color: #333;
            margin-bottom: 0.5rem;
        }
        
        .category-count {
            font-size: 0.9rem;
            color: #666;
        }
        
        /* Category Products Section */
        .category-header {
            display: flex;
            align-items: center;
            gap: 1rem;
            margin-bottom: 2rem;
        }
        
        .btn-back-category {
            background: #f5f5f5;
            border: none;
            padding: 0.75rem 1.5rem;
            border-radius: 8px;
            cursor: pointer;
            font-size: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            transition: all 0.3s;
        }
        
        .btn-back-category:hover {
            background: #e0e0e0;
        }
        
        .category-products-title {
            font-size: 1.8rem;
            font-weight: 600;
            color: #333;
            margin: 0;
        }
        
        /* Cart Button */
        .cart-button {
            position: fixed !important;
            bottom: 2rem;
            right: 2rem;
            width: 60px;
            height: 60px;
            background-color: var(--primary-color);
            border-radius: 50%;
            display: flex !important;
            visibility: visible !important;
            opacity: 1 !important;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 12px rgba(0,0,0,0.2);
            cursor: pointer;
            z-index: 1000;
            transition: transform 0.3s;
        }
        
        .cart-button:hover {
            transform: scale(1.1);
        }
        
        .cart-button i {
            font-size: 1.5rem;
            color: #000;
        }
        
        .cart-badge {
            position: absolute;
            top: -5px;
            right: -5px;
            background-color: #dc3545;
            color: white;
            border-radius: 50%;
            width: 24px;
            height: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.75rem;
            font-weight: bold;
        }
        
        /* Sidebar */
        .sidebar-right {
            position: fixed;
            right: -400px;
            top: 0;
            width: 400px;
            height: 100vh;
            background: white;
            box-shadow: -2px 0 10px rgba(0,0,0,0.1);
            z-index: 1001;
            overflow-y: auto;
            padding: 1.5rem;
            transition: right 0.3s ease;
        }
        
        .sidebar-right.open {
            right: 0;
        }
        
        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
        }
        
        .sidebar-overlay.show {
            display: block;
        }
        
        .sidebar-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            padding-bottom: 1rem;
            border-bottom: 2px solid #e0e0e0;
        }
        
        .sidebar-header h3 {
            margin: 0;
            font-size: 1.3rem;
        }
        
        .close-sidebar {
            background: none;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
            color: #666;
        }
        
        .close-sidebar:hover {
            color: #000;
        }
        
        .sidebar-section {
            margin-bottom: 2rem;
            padding-bottom: 1.5rem;
            border-bottom: 1px solid #e0e0e0;
        }
        
        .sidebar-section:last-child {
            border-bottom: none;
        }
        
        .sidebar-section h4 {
            font-size: 1.1rem;
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .sidebar-section .icon {
            width: 30px;
            height: 30px;
            background: var(--primary-color);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #000;
        }
        
        .cart-items {
            min-height: 100px;
        }
        
        .cart-item {
            display: flex;
            justify-content: space-between;
            padding: 0.75rem 0;
            border-bottom: 1px solid #f0f0f0;
        }
        
        .cart-item:last-child {
            border-bottom: none;
        }
        
        .cart-item textarea {
            width: 100%;
            margin-top: 0.5rem;
            font-size: 0.85rem;
            resize: vertical;
            min-height: 50px;
        }
        
        .delivery-options select {
            width: 100%;
            padding: 0.5rem;
            border: 1px solid #ddd;
            border-radius: 5px;
        }
        
        .alert-closed {
            background-color: #dc3545;
            color: white;
            padding: 0.75rem;
            border-radius: 5px;
            margin-top: 1rem;
            font-size: 0.9rem;
        }
        
        /* Hours Tab */
        .hours-list {
            list-style: none;
            padding: 0;
        }
        
        .hours-list li {
            padding: 0.75rem 0;
            border-bottom: 1px solid #e0e0e0;
            display: flex;
            justify-content: space-between;
        }
        
        .hours-list li:last-child {
            border-bottom: none;
        }
        
        /* Reservation Form */
        .reservation-form {
            max-width: 600px;
        }
        
        .reservation-form .form-group {
            margin-bottom: 1.5rem;
        }
        
        .reservation-form label {
            display: block;
            margin-bottom: 0.5rem;
            font-weight: 500;
        }
        
        .reservation-form input,
        .reservation-form textarea,
        .reservation-form select {
            width: 100%;
            padding: 0.75rem;
            border: 1px solid #ddd;
            border-radius: 5px;
        }
        
        .reservation-form textarea {
            min-height: 100px;
            resize: vertical;
        }
        
        .btn-reserve {
            background-color: var(--primary-color);
            color: #000;
            border: none;
            padding: 0.75rem 2rem;
            border-radius: 5px;
            font-weight: 600;
            cursor: pointer;
            width: 100%;
        }
        
        .btn-reserve:hover {
            opacity: 0.9;
        }
        
        /* Botões primários usando cor configurada */
        .btn-primary {
            background-color: var(--primary-color) !important;
            border-color: var(--primary-color) !important;
            color: #000 !important;
        }
        
        .btn-primary:hover,
        .btn-primary:focus,
        .btn-primary:active {
            background-color: var(--primary-color) !important;
            border-color: var(--primary-color) !important;
            opacity: 0.9;
            color: #000 !important;
        }
        
        /* Checkout Modal */
        .checkout-modal {
            display: flex;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 2000;
            align-items: center;
            justify-content: center;
        }
        
        .checkout-content {
            background: white;
            border-radius: 15px;
            padding: 2rem;
            max-width: 500px;
            width: 90%;
            max-height: 90vh;
            overflow-y: auto;
            position: relative;
        }
        
        .close-checkout {
            position: absolute;
            top: 1rem;
            right: 1rem;
            background: none;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
            color: #666;
        }
        
        .checkout-step {
            display: block;
        }
        
        .payment-option {
            display: flex;
            align-items: center;
            gap: 1rem;
            padding: 1rem;
            border: 2px solid #eee;
            border-radius: 10px;
            margin-bottom: 1rem;
            cursor: pointer;
            transition: border-color 0.3s;
        }
        
        .payment-option:hover {
            border-color: var(--primary-color);
        }
        
        .payment-option input[type="radio"]:checked + label {
            color: var(--primary-color);
        }
        
        .payment-option input[type="radio"] {
            width: 20px;
            height: 20px;
        }
        
        .payment-option label {
            flex: 1;
            cursor: pointer;
        }
        
        /* Info Tab */
        .info-section {
            margin-bottom: 2rem;
        }
        
        .info-section h5 {
            margin-bottom: 1rem;
            color: #333;
        }
        
        .info-item {
            display: flex;
            align-items: start;
            gap: 0.75rem;
            margin-bottom: 1rem;
        }
        
        .info-item i {
            color: var(--primary-color);
            margin-top: 0.25rem;
        }
        
        .payment-methods {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 1rem;
            margin-top: 1rem;
        }
        
        .payment-method {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.75rem;
            background: #f9f9f9;
            border-radius: 5px;
        }
        
        .payment-method i {
            font-size: 1.5rem;
            color: #666;
        }
        
        /* Garantir que carrinho apareça no desktop */
        @media (min-width: 769px) {
            .cart-button {
                display: flex !important;
                visibility: visible !important;
                opacity: 1 !important;
            }
        }
        
        /* Responsive */
        @media (max-width: 768px) {
            .header-yellow {
                padding: 1.5rem 1rem;
            }
            
            .header-yellow .logo-img,
            .header-yellow .logo-initials {
                width: 80px;
                height: 80px;
                font-size: 1.8rem;
            }
            
            .header-yellow .restaurant-name {
                font-size: 1.5rem;
                margin-bottom: 0.5rem;
            }
            
            .status-badge {
                padding: 0.4rem 1rem;
                font-size: 0.8rem;
            }
            
            .nav-tabs-custom {
                flex-wrap: wrap;
            }
            
            .nav-tabs-custom .nav-link {
                padding: 0.75rem 0.5rem;
                font-size: 0.9rem;
            }
            
            .main-content-wrapper {
                padding: 1rem;
            }
            
            .search-box {
                padding: 0.75rem 0.75rem 0.75rem 3rem;
                font-size: 0.9rem;
            }
            
            .search-icon {
                left: 0.75rem;
                font-size: 1rem;
            }
            
            .products-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 1rem;
            }
            
            .product-card {
                border-radius: 8px;
            }
            
            .product-image {
                height: 120px;
            }
            
            .product-info {
                padding: 0.75rem;
            }
            
            .product-name {
                font-size: 0.9rem;
            }
            
            .product-price {
                font-size: 1rem;
            }
            
            .sidebar-right {
                width: 100%;
                right: -100%;
                padding: 1rem;
            }
            
            .sidebar-header h3 {
                font-size: 1.1rem;
            }
            
            .cart-button {
                bottom: 1rem;
                right: 1rem;
                width: 50px;
                height: 50px;
                display: flex !important;
                visibility: visible !important;
                opacity: 1 !important;
            }
            
            .cart-button i {
                font-size: 1.2rem;
            }
            
            .cart-badge {
                width: 20px;
                height: 20px;
                font-size: 0.7rem;
            }
            
            .reservation-form {
                max-width: 100%;
            }
            
            .hours-list li {
                flex-direction: column;
                gap: 0.5rem;
            }
            
            .checkout-content {
                width: 95%;
                padding: 1.5rem;
                max-height: 95vh;
            }
            
            .checkout-step h5 {
                font-size: 1.1rem;
            }
            
            .payment-option {
                padding: 0.75rem;
            }
            
            .info-section {
                margin-bottom: 1.5rem;
            }
            
            .payment-methods {
                grid-template-columns: 1fr;
            }
            
            /* Carousel responsive */
            .carousel-section {
                margin: 2rem 0;
            }
            
            .carousel-title {
                font-size: 1.2rem;
                margin-bottom: 1rem;
            }
            
            .carousel-slide.active {
                grid-template-columns: repeat(4, 1fr) !important;
            }
            
            .product-card-carousel .product-image {
                height: 120px;
            }
            
            .product-card-carousel .product-info {
                padding: 0.75rem;
            }
            
            .product-card-carousel .product-name {
                font-size: 0.85rem;
            }
            
            .product-card-carousel .product-price {
                font-size: 1rem;
            }
            
            .carousel-btn {
                width: 35px;
                height: 35px;
                font-size: 1rem;
            }
            
            /* Categories responsive */
            .categories-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 1rem;
            }
            
            .category-image {
                height: 150px;
            }
            
            .category-info {
                padding: 1rem;
            }
            
            .category-name {
                font-size: 1rem;
            }
            
            .category-count {
                font-size: 0.8rem;
            }
        }
        
        @media (max-width: 480px) {
            .header-yellow {
                padding: 1rem 0.5rem;
            }
            
            .header-yellow .logo-img,
            .header-yellow .logo-initials {
                width: 60px;
                height: 60px;
                font-size: 1.5rem;
            }
            
            .header-yellow .restaurant-name {
                font-size: 1.2rem;
            }
            
            .nav-tabs-custom .nav-link {
                padding: 0.6rem 0.3rem;
                font-size: 0.8rem;
            }
            
            .main-content-wrapper {
                padding: 0.75rem;
            }
            
            .search-box {
                padding: 0.6rem 0.6rem 0.6rem 2.5rem;
                font-size: 0.85rem;
            }
            
            .search-icon {
                left: 0.6rem;
                font-size: 0.9rem;
            }
            
            .products-grid {
                grid-template-columns: repeat(2, 1fr) !important; /* 2 colunas no mobile, igual aos carrosséis */
                gap: 0.5rem !important; /* Gap menor para encaixar melhor */
            }
            
            .product-card {
                padding: 0.75rem;
                box-sizing: border-box;
            }
            
            .product-image {
                height: 120px;
                width: 100%;
            }
            
            .product-name {
                font-size: 0.85rem;
                line-height: 1.2;
            }
            
            .product-price {
                font-size: 0.9rem;
            }
            
            .price-new {
                font-size: 0.95rem;
            }
            
            h3 {
                font-size: 1.2rem;
            }
            
            .cart-button {
                width: 45px;
                height: 45px;
                bottom: 0.75rem;
                right: 0.75rem;
            }
            
            .sidebar-right {
                padding: 0.75rem;
            }
            
            .checkout-content {
                width: 98%;
                padding: 1rem;
                border-radius: 10px;
            }
            
            .checkout-step h5 {
                font-size: 1rem;
            }
            
            /* Carousel mobile */
            .main-content-wrapper {
                padding: 1rem 0.5rem !important; /* Padding menor no mobile */
            }
            
            .carousel-wrapper-simple {
                padding: 0;
                max-width: 100%;
                margin: 0;
            }
            
            .carousel-slider {
                width: 100%;
            }
            
            .carousel-slide.active {
                grid-template-columns: repeat(2, 1fr) !important;
                gap: 0.5rem !important; /* Gap menor no mobile para encaixar melhor */
                width: 100%;
            }
            
            .carousel-item-simple {
                min-width: 0;
                width: 100%;
                box-sizing: border-box;
            }
            
            .product-card-carousel {
                padding: 0.75rem;
                width: 100%;
                box-sizing: border-box;
            }
            
            .product-card-carousel .product-image {
                height: 100px;
                width: 100px;
            }
            
            .product-card-carousel .product-name {
                font-size: 0.8rem;
                line-height: 1.2;
            }
            
            .product-card-carousel .product-price {
                font-size: 0.9rem;
            }
            
            .product-card-carousel .price-new {
                font-size: 0.95rem;
            }
            
            .carousel-btn {
                width: 30px;
                height: 30px;
                font-size: 0.9rem;
            }
            
            /* Categories mobile */
            .categories-grid {
                grid-template-columns: repeat(2, 1fr) !important; /* 2 colunas no mobile, igual aos produtos */
                gap: 0.75rem !important; /* Gap menor para encaixar melhor */
            }
            
            .category-card {
                box-sizing: border-box;
            }
            
            .category-image {
                height: 120px; /* Altura menor para encaixar melhor */
            }
            
            .category-info {
                padding: 0.75rem;
            }
            
            .category-name {
                font-size: 0.9rem;
            }
            
            .category-count {
                font-size: 0.8rem;
            }
            
            .close-checkout {
                top: 0.5rem;
                right: 0.5rem;
                font-size: 1.2rem;
            }
        }

        /* ===== Cardápio moderno ===== */
        :root {
            --mm-bg: #f4f5f8; --mm-line: #e9ebf0; --mm-soft: #f1f2f6; --mm-text: #0f1115; --mm-muted: #6b7280;
            --mm-tint: color-mix(in srgb, var(--primary-color) 10%, #fff);
            --mm-shadow: 0 1px 2px rgba(15,17,21,.04), 0 10px 28px rgba(15,17,21,.07);
            --mm-font: 'Plus Jakarta Sans', 'Segoe UI', Tahoma, sans-serif;
        }
        body { background-color: var(--mm-bg); font-family: var(--mm-font); color: var(--mm-text); }
        #tab-itens .search-container,
        #tab-itens .carousel-section,
        #tab-itens .categories-section,
        #tab-itens #categoryProductsSection { display: none !important; }
        .mm, .mm-ov, .mm-cartbar, .hero, .nav-tabs-container { font-family: var(--mm-font); }

        /* Cabeçalho */
        .hero { position: relative; overflow: hidden; color: #fff; text-align: center; padding: 34px 20px 64px;
            background:
                radial-gradient(120% 90% at 88% -15%, color-mix(in srgb, var(--primary-color) 62%, transparent), transparent 62%),
                radial-gradient(90% 80% at -10% 110%, color-mix(in srgb, var(--primary-color) 34%, transparent), transparent 58%),
                linear-gradient(180deg, #0c0e14, #12151d); }
        .hero-orb { position: absolute; border-radius: 50%; filter: blur(60px); opacity: .5; pointer-events: none; }
        .hero-orb-a { width: 220px; height: 220px; right: -60px; top: -80px; background: var(--primary-color); }
        .hero-orb-b { width: 180px; height: 180px; left: -70px; bottom: -90px; background: color-mix(in srgb, var(--primary-color) 60%, #ff7a00); opacity: .3; }
        .hero-inner { position: relative; z-index: 1; max-width: 760px; margin: 0 auto; }
        .hero-logo { width: 96px; height: 96px; margin: 0 auto 14px; border-radius: 50%; background: #fff; display: flex; align-items: center; justify-content: center; overflow: hidden;
            box-shadow: 0 0 0 5px rgba(255,255,255,.1), 0 0 0 1px rgba(255,255,255,.35), 0 18px 40px rgba(0,0,0,.5), 0 0 50px color-mix(in srgb, var(--primary-color) 45%, transparent); }
        .hero-logo img { width: 100%; height: 100%; object-fit: cover; }
        .hero-initials { width: 100%; height: 100%; align-items: center; justify-content: center; display: flex; font-weight: 800; font-size: 1.9rem; color: #0c0e14; background: #fff; }
        .hero-name { margin: 0 0 6px; font-size: 1.65rem; font-weight: 800; letter-spacing: -.02em; line-height: 1.15; text-shadow: none; color: #fff; }
        .hero-tag { margin: 0 auto 16px; max-width: 460px; font-size: .92rem; line-height: 1.45; color: rgba(255,255,255,.72); }
        .hero-chips { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; }
        .hero-chip { display: inline-flex; align-items: center; gap: 7px; max-width: 100%; padding: 8px 13px; border-radius: 999px; font-size: .8rem; font-weight: 600; color: #fff; text-decoration: none;
            background: rgba(255,255,255,.09); border: 1px solid rgba(255,255,255,.16); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }
        .hero-chip i { font-size: 1.05rem; color: color-mix(in srgb, var(--primary-color) 55%, #fff); flex: none; }
        .hero-chip-addr span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 210px; }
        .hero-status .dot { width: 8px; height: 8px; border-radius: 50%; background: #34d399; box-shadow: 0 0 0 4px rgba(52,211,153,.25); }
        .hero-status.fechado .dot { background: #f87171; box-shadow: 0 0 0 4px rgba(248,113,113,.25); }
        .hero-cta { background: #25d366; border-color: #25d366; color: #fff; }
        .hero-cta i { color: #fff; }
        .hero-cta:hover { color: #fff; filter: brightness(1.05); }
        .hero-name, .mm-title, .mm-sh-body h3 { word-spacing: .06em; }
        @media (max-width: 639px) {
            .hero { padding: 24px 14px 52px; }
            .hero-logo { width: 78px; height: 78px; margin-bottom: 10px; }
            .hero-name { font-size: 1.35rem; }
            .hero-tag { font-size: .8rem; margin-bottom: 12px; }
            .hero-chips { gap: 6px; }
            .hero-chip { padding: 6px 10px; font-size: .72rem; gap: 5px; }
            .hero-chip i { font-size: .95rem; }
            .hero-chip-addr span { max-width: 150px; }
        }

        /* Abas */
        .nav-tabs-container { background: transparent; border: 0; padding: 0 16px; margin-top: -28px; position: relative; z-index: 5; }
        .nav-tabs-custom { max-width: 560px; margin: 0 auto; padding: 5px; gap: 4px; background: #fff; border-radius: 18px; box-shadow: 0 12px 32px rgba(15,17,21,.16); }
        .nav-tabs-custom .nav-link { padding: 11px 4px; border: 0; border-radius: 13px; font-size: .84rem; font-weight: 700; color: var(--mm-muted); background: none; }
        .nav-tabs-custom .nav-link:hover { background: var(--mm-soft); color: var(--mm-text); }
        .nav-tabs-custom .nav-link.active { background: var(--primary-color); color: var(--on-primary); box-shadow: 0 8px 18px color-mix(in srgb, var(--primary-color) 38%, transparent); }
        .main-content-wrapper { padding-top: 22px; }

        /* Busca e categorias */
        .mm-search { position: relative; margin-bottom: 12px; }
        .mm-search i { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: #8b93a1; font-size: 1.2rem; pointer-events: none; }
        .mm-search input { width: 100%; height: 52px; border: 0; border-radius: 16px; padding: 0 16px 0 46px; background: #fff; box-shadow: var(--mm-shadow); font-family: var(--mm-font); font-size: .95rem; font-weight: 500; color: var(--mm-text); transition: box-shadow .15s; }
        .mm-search input::placeholder { color: #9aa2af; }
        .mm-search input:focus { outline: none; box-shadow: 0 0 0 2px var(--primary-color), var(--mm-shadow); }

        .mm-layout { display: block; }
        .mm-nav { position: sticky; top: 0; z-index: 20; display: flex; gap: 6px; overflow-x: auto; padding: 10px 0 12px; margin-bottom: 6px; background: var(--mm-bg); scrollbar-width: none; -webkit-overflow-scrolling: touch; }
        .mm-nav::-webkit-scrollbar { display: none; }
        .mm-chip { flex: none; display: flex; flex-direction: column; align-items: center; gap: 7px; width: 78px; padding: 0; background: none; border: 0; cursor: pointer; color: var(--mm-muted); font-family: var(--mm-font); font-size: .74rem; font-weight: 600; -webkit-tap-highlight-color: transparent; }
        .mm-chip-img { width: 64px; height: 64px; border-radius: 22px; background: #fff center / cover no-repeat; display: flex; align-items: center; justify-content: center; border: 2px solid #fff; color: #9aa2af; font-size: 1.5rem; transition: .18s; overflow: hidden; box-shadow: 0 4px 14px rgba(15,17,21,.1); }
        .mm-chip.fav .mm-chip-img { background: linear-gradient(135deg, var(--primary-color), color-mix(in srgb, var(--primary-color) 50%, #ff6a00)); color: var(--on-primary); border-color: transparent; }
        .mm-chip.active { color: var(--mm-text); }
        .mm-chip.active .mm-chip-img { border-color: var(--primary-color); box-shadow: 0 10px 22px color-mix(in srgb, var(--primary-color) 38%, transparent); transform: translateY(-2px); }
        .mm-chip-label { max-width: 78px; text-align: center; line-height: 1.15; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

        .mm-title { display: flex; align-items: center; gap: 9px; margin: 8px 0 14px; font-size: 1.2rem; font-weight: 800; letter-spacing: -.01em; color: var(--mm-text); }
        .mm-title small { font-size: .8rem; font-weight: 600; color: var(--mm-muted); }
        .mm-title i { font-size: 1.35rem; }
        .mm-section + .mm-section { margin-top: 26px; }
        .mm-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }

        /* Cards */
        .mm-card { position: relative; display: flex; align-items: stretch; justify-content: space-between; gap: 14px; padding: 12px; background: #fff; border-radius: 22px; box-shadow: var(--mm-shadow); cursor: pointer; transition: transform .15s, box-shadow .15s; -webkit-tap-highlight-color: transparent; }
        .mm-card:hover { transform: translateY(-2px); box-shadow: 0 2px 4px rgba(15,17,21,.05), 0 18px 38px rgba(15,17,21,.12); }
        .mm-card:active { transform: scale(.985); }
        .mm-card-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4px; padding: 2px 0; }
        .mm-card-txt h4 { margin: 0; font-size: 1rem; font-weight: 700; letter-spacing: -.01em; color: var(--mm-text); line-height: 1.25; }
        .mm-card-txt p { margin: 0; font-size: .82rem; color: var(--mm-muted); line-height: 1.4; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .mm-price { margin-top: auto; padding-top: 6px; font-weight: 800; font-size: 1.05rem; letter-spacing: -.01em; color: var(--mm-text); }
        .mm-price s { font-weight: 500; font-size: .8rem; color: #a0a7b4; margin-right: 6px; }
        .mm-price .mm-new { color: #e11d74; }
        .mm-card-img { position: relative; flex: none; width: 108px; height: 108px; border-radius: 18px; background: var(--mm-soft); overflow: visible; }
        .mm-card-img img { width: 100%; height: 100%; object-fit: cover; border-radius: 18px; display: block; }
        .mm-card-img .mm-noimg { display: flex; align-items: center; justify-content: center; width: 100%; height: 100%; border-radius: 18px; background: var(--mm-soft); }
        .mm-card-img .mm-noimg img.mm-arte { width: 86%; height: 86%; object-fit: contain; border-radius: 0; }
        .mm-noimg { width: 100%; height: 100%; border-radius: 18px; display: flex; align-items: center; justify-content: center; color: #c3c8d1; font-size: 2rem; background: linear-gradient(135deg, #f4f5f8, #e9ebf0); }
        .mm-add { position: absolute; right: -7px; bottom: -7px; min-width: 40px; height: 40px; padding: 0 6px; border-radius: 14px; background: linear-gradient(135deg, var(--primary-color), color-mix(in srgb, var(--primary-color) 68%, #000)); color: var(--on-primary); display: flex; align-items: center; justify-content: center; font-size: 1.15rem; font-weight: 800; box-shadow: 0 10px 20px color-mix(in srgb, var(--primary-color) 45%, transparent); border: 3px solid #fff; cursor: pointer; transition: transform .12s, background .2s; }
        .mm-add:active { transform: scale(.88); }
        .mm-add .n { font-size: .95rem; }
        .mm-add.ok { background: #16a34a; box-shadow: 0 10px 20px rgba(22,163,74,.4); }
        .mm-tag { position: absolute; left: 7px; top: 7px; background: linear-gradient(135deg, #f43f8e, #e11d74); color: #fff; font-size: .62rem; font-weight: 800; letter-spacing: .05em; padding: 4px 9px; border-radius: 999px; box-shadow: 0 4px 10px rgba(225,29,116,.35); }

        .mm-carousel { position: relative; }
        .mm-hscroll { display: flex; gap: 12px; overflow-x: auto; padding: 4px 2px 18px; margin-bottom: -6px; scrollbar-width: none; -webkit-overflow-scrolling: touch;
            -webkit-mask-image: linear-gradient(to right, transparent, #000 18px, #000 calc(100% - 18px), transparent); mask-image: linear-gradient(to right, transparent, #000 18px, #000 calc(100% - 18px), transparent); }
        .mm-hscroll::-webkit-scrollbar { display: none; }
        .mm-drag { cursor: grab; }
        .mm-drag.arrastando { cursor: grabbing; user-select: none; -webkit-user-select: none; }
        .mm-drag img { -webkit-user-drag: none; user-select: none; }
        .mm-car-btn { display: none; position: absolute; top: calc(50% - 14px); z-index: 3; width: 42px; height: 42px; border: 0; border-radius: 50%; background: #fff; color: var(--mm-text); font-size: 1.1rem; align-items: center; justify-content: center; cursor: pointer; box-shadow: 0 8px 22px rgba(15,17,21,.2); transition: transform .12s; }
        .mm-car-btn:hover { transform: scale(1.08); }
        .mm-car-btn.prev { left: -8px; }
        .mm-car-btn.next { right: -8px; }
        @media (hover: hover) and (min-width: 768px) { .mm-car-btn { display: flex; } }
        .mm-mini { position: relative; flex: none; width: 156px; background: #fff; border-radius: 22px; padding: 8px 8px 14px; box-shadow: var(--mm-shadow); cursor: pointer; }
        .mm-mini .mm-card-img { width: 100%; height: 122px; }
        .mm-mini h4 { margin: 12px 4px 2px; font-size: .9rem; font-weight: 700; color: var(--mm-text); line-height: 1.2; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; min-height: 2.4em; }
        .mm-mini .mm-price { padding: 4px 4px 0; font-size: .98rem; }
        .mm-empty { text-align: center; color: var(--mm-muted); padding: 44px 10px; }
        .mm-empty i { font-size: 2.2rem; display: block; margin-bottom: 8px; color: #b4bac6; }

        @media (min-width: 640px) { .mm-grid { grid-template-columns: repeat(2, 1fr); } .hero-name { font-size: 2rem; } }
        @media (min-width: 992px) {
            .hero { padding: 48px 24px 78px; }
            .hero-logo { width: 112px; height: 112px; }
            .hero-name { font-size: 2.4rem; }
            .mm-layout { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 28px; align-items: start; }
            #mmContent { min-width: 0; }
            .mm-nav { flex-direction: column; gap: 4px; overflow: visible; top: 16px; padding: 4px 0; margin: 0; max-height: calc(100vh - 32px); overflow-y: auto; background: transparent; }
            .mm-chip { flex-direction: row; width: 100%; gap: 12px; padding: 8px; border-radius: 18px; text-align: left; font-size: .9rem; }
            .mm-chip:hover { background: #fff; }
            .mm-chip.active { background: #fff; box-shadow: var(--mm-shadow); }
            .mm-chip-img { width: 46px; height: 46px; border-radius: 15px; font-size: 1.15rem; box-shadow: none; }
            .mm-chip.active .mm-chip-img { transform: none; box-shadow: none; }
            .mm-chip-label { max-width: none; text-align: left; -webkit-line-clamp: 1; font-size: .92rem; }
        }

        /* Tela de detalhe do produto */
        .mm-ov { position: fixed; inset: 0; z-index: 2600; background: rgba(8,10,16,.6); -webkit-backdrop-filter: blur(4px); backdrop-filter: blur(4px); opacity: 0; visibility: hidden; transition: opacity .2s, visibility .2s; display: flex; align-items: flex-end; justify-content: center; }
        .mm-ov.open { opacity: 1; visibility: visible; }
        .mm-sheet { position: relative; width: 100%; max-width: 560px; max-height: 92vh; display: flex; flex-direction: column; background: #fff; border-radius: 28px 28px 0 0; transform: translateY(40px); transition: transform .28s cubic-bezier(.2,.8,.2,1); overflow: hidden; }
        .mm-ov.open .mm-sheet { transform: none; }
        .mm-sh-hero { position: relative; flex: none; height: 230px; background: var(--mm-soft) center / cover no-repeat; display: flex; align-items: center; justify-content: center; color: #c3c8d1; font-size: 3.4rem; }
        .mm-sh-hero::after { content: ''; position: absolute; inset: auto 0 0 0; height: 80px; background: linear-gradient(to top, #fff, transparent); }
        .mm-sh-close { position: absolute; top: 14px; left: 14px; z-index: 2; width: 42px; height: 42px; border-radius: 50%; border: 0; background: rgba(255,255,255,.92); -webkit-backdrop-filter: blur(8px); backdrop-filter: blur(8px); color: #111; box-shadow: 0 6px 16px rgba(0,0,0,.2); cursor: pointer; font-size: 1.15rem; display: flex; align-items: center; justify-content: center; }
        .mm-sh-body { flex: 1; overflow-y: auto; padding: 2px 22px 18px; -webkit-overflow-scrolling: touch; overscroll-behavior: contain; }
        .mm-sh-body h3 { margin: 0 0 6px; font-size: 1.45rem; font-weight: 800; letter-spacing: -.02em; color: var(--mm-text); }
        .mm-sh-desc { margin: 0 0 10px; font-size: .92rem; color: var(--mm-muted); line-height: 1.5; }
        .mm-sh-price { font-size: 1.25rem; font-weight: 800; color: var(--mm-text); }
        .mm-sh-price s { font-weight: 500; font-size: .9rem; color: #a0a7b4; margin-right: 8px; }
        .mm-sh-price .mm-new { color: #e11d74; }
        .mm-ing-h { display: flex; justify-content: space-between; align-items: baseline; margin: 22px 0 6px; padding-top: 16px; border-top: 1px solid var(--mm-line); font-weight: 800; color: var(--mm-text); }
        .mm-ing-h small { font-weight: 500; color: var(--mm-muted); font-size: .76rem; }
        .mm-row { display: flex; align-items: center; gap: 10px; padding: 12px 2px; border-bottom: 1px solid #f1f2f5; cursor: pointer; -webkit-tap-highlight-color: transparent; }
        .mm-row:last-child { border-bottom: 0; }
        .mm-row-name { flex: 1; font-size: .94rem; font-weight: 500; color: var(--mm-text); transition: .15s; }
        .mm-row.off .mm-row-name { color: #aab0bb; text-decoration: line-through; }
        .mm-row-price { font-size: .8rem; font-weight: 700; color: var(--mm-muted); }
        .mm-switch { appearance: none; -webkit-appearance: none; flex: none; position: relative; width: 50px; height: 30px; border-radius: 20px; background: #d3d7de; border: 0; outline: none; cursor: pointer; transition: background .18s; }
        .mm-switch::after { content: ''; position: absolute; top: 3px; left: 3px; width: 24px; height: 24px; border-radius: 50%; background: #fff; box-shadow: 0 2px 6px rgba(0,0,0,.28); transition: transform .18s; }
        .mm-switch:checked { background: var(--primary-color); }
        .mm-switch:checked::after { transform: translateX(20px); }
        .mm-more { width: 100%; margin-top: 6px; padding: 11px; border: 1px dashed #cfd4dc; border-radius: 14px; background: none; color: var(--mm-muted); font-family: var(--mm-font); font-weight: 600; font-size: .85rem; cursor: pointer; }
        .mm-skel { height: 46px; border-radius: 14px; margin: 8px 0; background: linear-gradient(90deg, #f1f2f4 25%, #e8eaed 37%, #f1f2f4 63%); background-size: 400% 100%; animation: mmShine 1.2s ease infinite; }
        @keyframes mmShine { 0% { background-position: 100% 50%; } 100% { background-position: 0 50%; } }
        .mm-sh-foot { flex: none; display: flex; align-items: center; gap: 12px; padding: 12px 16px calc(12px + env(safe-area-inset-bottom)); border-top: 1px solid var(--mm-line); background: #fff; }
        .mm-qty { flex: none; display: flex; align-items: center; background: var(--mm-soft); border-radius: 16px; }
        .mm-qty button { width: 42px; height: 50px; border: 0; background: none; font-size: 1.05rem; color: var(--mm-text); cursor: pointer; display: flex; align-items: center; justify-content: center; }
        .mm-qty button:disabled { opacity: .3; cursor: default; }
        .mm-qty span { min-width: 26px; text-align: center; font-weight: 800; }
        .mm-confirm { flex: 1; height: 50px; border: 0; border-radius: 16px; background: linear-gradient(135deg, var(--primary-color), color-mix(in srgb, var(--primary-color) 68%, #000)); color: var(--on-primary); font-family: var(--mm-font); font-weight: 800; font-size: 1rem; display: flex; align-items: center; justify-content: space-between; padding: 0 18px; cursor: pointer; box-shadow: 0 10px 22px color-mix(in srgb, var(--primary-color) 38%, transparent); }
        @media (min-width: 768px) {
            .mm-ov { align-items: center; }
            .mm-sheet { border-radius: 28px; max-height: 88vh; transform: scale(.96); }
            .mm-ov.open .mm-sheet { transform: none; }
        }

        /* Barra do pedido */
        .mm-cartbar { position: fixed; left: 50%; bottom: calc(14px + env(safe-area-inset-bottom)); transform: translate(-50%, 150%); z-index: 900; width: calc(100% - 28px); max-width: 560px; height: 60px; border: 0; border-radius: 20px; background: linear-gradient(135deg, #0f1115, #1b1f2a); color: #fff; display: flex; align-items: center; justify-content: space-between; padding: 0 18px 0 12px; font-family: var(--mm-font); font-weight: 800; cursor: pointer; box-shadow: 0 16px 36px rgba(0,0,0,.35), 0 0 0 1px rgba(255,255,255,.08), 0 0 30px color-mix(in srgb, var(--primary-color) 30%, transparent); transition: transform .3s cubic-bezier(.2,.8,.2,1); }
        .mm-cartbar.show { transform: translate(-50%, 0); }
        .mm-cartbar.pop { animation: mmPop .35s ease; }
        @keyframes mmPop { 0% { transform: translate(-50%, 0) scale(1); } 40% { transform: translate(-50%, -4px) scale(1.03); } 100% { transform: translate(-50%, 0) scale(1); } }
        .mm-cartbar .mm-cb-n { min-width: 34px; height: 34px; padding: 0 9px; border-radius: 12px; background: var(--primary-color); color: var(--on-primary); display: inline-flex; align-items: center; justify-content: center; font-size: .9rem; }
        .mm-cartbar .mm-cb-l { flex: 1; display: flex; align-items: center; gap: 8px; text-align: left; margin-left: 12px; }
        .mm-cartbar .mm-cb-l i { font-size: 1.25rem; color: color-mix(in srgb, var(--primary-color) 60%, #fff); }
        body.mm-has-cart .cart-button { display: none !important; }
        body.mm-has-cart { padding-bottom: 90px; }
        body.mm-lock { overflow: hidden; }
    </style>
</head>
<body>
    <!-- Cabeçalho -->
    <header class="hero">
        <div class="hero-orb hero-orb-a"></div>
        <div class="hero-orb hero-orb-b"></div>
        <div class="hero-inner">
            <div class="hero-logo">
                <?php if ($logoUrl): ?>
                    <img src="<?php echo htmlspecialchars($logoUrl); ?>" alt="Logo" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                    <span class="hero-initials" style="display: none;"><?php echo strtoupper(substr($filial['nome'], 0, 2)); ?></span>
                <?php else: ?>
                    <span class="hero-initials"><?php echo strtoupper(substr($filial['nome'], 0, 2)); ?></span>
                <?php endif; ?>
            </div>
            <h1 class="hero-name"><?php echo htmlspecialchars($filial['nome']); ?></h1>
            <p class="hero-tag">Os Melhores Lanches da Cidade, Feitos com Amor e Ingredientes Frescos.</p>
            <div class="hero-chips">
                <span class="hero-chip hero-status <?php echo $isOpen ? 'aberto' : 'fechado'; ?>"><span class="dot"></span><?php echo $isOpen ? 'Aberto agora' : 'Fechado'; ?></span>
                <span class="hero-chip"><i class="ph-duotone ph-clock"></i><?php echo htmlspecialchars($heroHorario); ?></span>
                <span class="hero-chip"><i class="ph-duotone ph-moped"></i>Entrega ~<?php echo $heroEntregaMin; ?> min</span>
                <?php if ($heroEndereco): ?>
                    <span class="hero-chip hero-chip-addr"><i class="ph-duotone ph-map-pin"></i><span><?php echo htmlspecialchars($heroEndereco); ?></span></span>
                <?php endif; ?>
                <?php if (strlen($heroFone) >= 12): ?>
                    <a class="hero-chip hero-cta" href="https://wa.me/<?php echo $heroFone; ?>" target="_blank" rel="noopener"><i class="ph-fill ph-whatsapp-logo"></i>WhatsApp</a>
                <?php endif; ?>
            </div>
        </div>
    </header>
    
    <!-- Navigation Tabs -->
    <div class="nav-tabs-container">
        <ul class="nav-tabs-custom">
            <li class="nav-item">
                <a class="nav-link active" data-tab="itens">Itens</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-tab="horarios">Horários</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-tab="reservas">Reservas</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" data-tab="informacoes">Informações</a>
            </li>
        </ul>
    </div>
    
    <!-- Main Content -->
    <div class="main-content-wrapper">
        <!-- Tab: Itens -->
        <div id="tab-itens" class="tab-content active">
            <?php if (empty($produtosPorCategoria)): ?>
                <p class="text-center text-muted mt-4">Nenhum produto disponível no momento.</p>
            <?php else: ?>
                <div id="menuModern" class="mm">
                    <div class="mm-search">
                        <i class="ph-bold ph-magnifying-glass"></i>
                        <input type="search" id="mmSearch" placeholder="O que você quer comer hoje?" autocomplete="off">
                    </div>
                    <div class="mm-layout">
                        <nav class="mm-nav mm-drag" id="mmNav" aria-label="Categorias"></nav>
                        <section id="mmContent"></section>
                    </div>
                </div>

                <!-- Search Box (legado, oculto) -->
                <div class="search-container">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="searchInput" class="search-box" placeholder="Buscar produtos..." autocomplete="off">
                </div>
                
                <!-- Most Sold Products - Grid Simples -->
                <div class="carousel-section">
                    <h3 class="carousel-title">
                        <i class="fas fa-fire"></i> Mais Vendidos 
                        <span style="font-size: 0.8em; color: #666;">(<?php echo count($produtosMaisVendidos); ?> produtos)</span>
                    </h3>
                    <?php if (!empty($produtosMaisVendidos)): ?>
                    <div class="carousel-wrapper-simple" id="wrapperMaisVendidos">
                        <div class="carousel-slider" id="sliderMaisVendidos">
                            <?php 
                            // Dividir em grupos de 2 para mobile (JavaScript vai combinar para desktop)
                            $produtosChunks = array_chunk($produtosMaisVendidos, 2);
                            foreach ($produtosChunks as $index => $chunk): 
                            ?>
                                <div class="carousel-slide <?php echo $index === 0 ? 'active' : ''; ?>" data-slide="<?php echo $index; ?>">
                                    <?php foreach ($chunk as $produto): ?>
                                        <div class="carousel-item-simple">
                                            <div class="product-card-carousel" 
                                                 data-product-id="<?php echo $produto['id']; ?>"
                                                 data-product-data="<?php echo htmlspecialchars(json_encode($produto)); ?>"
                                                 data-has-description="<?php echo !empty($produto['descricao']) ? 'true' : 'false'; ?>"
                                                 style="cursor: pointer;">
                                                <?php if (!empty($produto['descricao'])): ?>
                                                    <div class="product-info-icon" onclick="event.stopPropagation(); toggleProductTooltip(this);">
                                                        <i class="fas fa-info"></i>
                                                    </div>
                                                    <div class="product-tooltip"><?php echo htmlspecialchars($produto['descricao']); ?></div>
                                                <?php endif; ?>
                                                <?php if ($produto['imagem']): ?>
                                                    <img src="<?php echo htmlspecialchars($produto['imagem']); ?>" alt="<?php echo htmlspecialchars($produto['nome']); ?>" class="product-image" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                                    <div class="product-image" style="display: none; align-items: center; justify-content: center; background: #f5f5f5;">
                                                        <i class="fas fa-image" style="font-size: 2rem; color: #ccc;"></i>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="product-image" style="display: flex; align-items: center; justify-content: center; background: #f5f5f5;">
                                                        <i class="fas fa-image" style="font-size: 2rem; color: #ccc;"></i>
                                                    </div>
                                                <?php endif; ?>
                                                <div class="product-info">
                                                    <div class="product-name"><?php echo htmlspecialchars($produto['nome']); ?></div>
                                                    <?php 
                                                    $emPromocao = !empty($produto['em_promocao']) && !empty($produto['preco_promocional']) && $produto['preco_promocional'] > 0;
                                                    ?>
                                                    <?php if ($emPromocao): ?>
                                                        <div class="product-price-promo">
                                                            <span class="price-old">R$ <?php echo number_format($produto['preco_normal'], 2, ',', '.'); ?></span>
                                                            <span class="price-new">R$ <?php echo number_format($produto['preco_promocional'], 2, ',', '.'); ?></span>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="product-price">R$ <?php echo number_format($produto['preco_normal'], 2, ',', '.'); ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if (count($produtosChunks) > 1): ?>
                        <div style="display: flex; justify-content: center; gap: 1rem; margin-top: 1.5rem;">
                            <button class="carousel-btn carousel-btn-prev" onclick="changeSlide('maisVendidos', -1)">
                                <i class="fas fa-chevron-left"></i>
                            </button>
                            <span style="line-height: 40px; color: #666;">
                                <span id="currentMaisVendidos">1</span> / <?php echo count($produtosChunks); ?>
                            </span>
                            <button class="carousel-btn carousel-btn-next" onclick="changeSlide('maisVendidos', 1)">
                                <i class="fas fa-chevron-right"></i>
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php else: ?>
                    <div class="carousel-empty">
                        <p class="text-muted text-center py-4">Nenhum produto encontrado no momento.</p>
                    </div>
                    <?php endif; ?>
                </div>
                
                <!-- Promotional Products - Grid Simples -->
                <?php if (!empty($produtosPromocao)): ?>
                <div class="carousel-section">
                    <h3 class="carousel-title">
                        <i class="fas fa-tag"></i> Promoções do Dia
                        <span style="font-size: 0.8em; color: #666;">(<?php echo count($produtosPromocao); ?> produtos)</span>
                    </h3>
                    <div class="carousel-wrapper-simple" id="wrapperPromocoes">
                        <div class="carousel-slider" id="sliderPromocoes">
                            <?php 
                            // Dividir em grupos de 2 para mobile (JavaScript vai combinar para desktop)
                            $promocoesChunks = array_chunk($produtosPromocao, 2);
                            foreach ($promocoesChunks as $index => $chunk): 
                            ?>
                                <div class="carousel-slide <?php echo $index === 0 ? 'active' : ''; ?>" data-slide="<?php echo $index; ?>">
                                    <?php foreach ($chunk as $produto): ?>
                                        <div class="carousel-item-simple">
                                            <div class="product-card-carousel" 
                                                 data-product-id="<?php echo $produto['id']; ?>"
                                                 data-product-data="<?php echo htmlspecialchars(json_encode($produto)); ?>"
                                                 data-has-description="<?php echo !empty($produto['descricao']) ? 'true' : 'false'; ?>"
                                                 style="cursor: pointer;">
                                                <?php if (!empty($produto['descricao'])): ?>
                                                    <div class="product-info-icon" onclick="event.stopPropagation(); toggleProductTooltip(this);">
                                                        <i class="fas fa-info"></i>
                                                    </div>
                                                    <div class="product-tooltip"><?php echo htmlspecialchars($produto['descricao']); ?></div>
                                                <?php endif; ?>
                                                <?php if ($produto['imagem']): ?>
                                                    <img src="<?php echo htmlspecialchars($produto['imagem']); ?>" alt="<?php echo htmlspecialchars($produto['nome']); ?>" class="product-image" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                                    <div class="product-image" style="display: none; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--primary-color), #ffd700);">
                                                        <i class="fas fa-image" style="font-size: 2rem; color: white;"></i>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="product-image" style="display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--primary-color), #ffd700);">
                                                        <i class="fas fa-image" style="font-size: 2rem; color: white;"></i>
                                                    </div>
                                                <?php endif; ?>
                                                <div class="product-info">
                                                    <div class="product-name"><?php echo htmlspecialchars($produto['nome']); ?></div>
                                                    <?php if (isset($produto['preco_promocional']) && $produto['preco_promocional'] > 0 && $produto['preco_promocional'] < $produto['preco_normal']): ?>
                                                        <div class="product-price-promo">
                                                            <span class="price-old">R$ <?php echo number_format($produto['preco_normal'], 2, ',', '.'); ?></span>
                                                            <span class="price-new">R$ <?php echo number_format($produto['preco_promocional'], 2, ',', '.'); ?></span>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="product-price">R$ <?php echo number_format($produto['preco_normal'], 2, ',', '.'); ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if (count($promocoesChunks) > 1): ?>
                        <div style="display: flex; justify-content: center; gap: 1rem; margin-top: 1.5rem;">
                            <button class="carousel-btn carousel-btn-prev" onclick="changeSlide('promocoes', -1)">
                                <i class="fas fa-chevron-left"></i>
                            </button>
                            <span style="line-height: 40px; color: #666;">
                                <span id="currentPromocoes">1</span> / <?php echo count($promocoesChunks); ?>
                            </span>
                            <button class="carousel-btn carousel-btn-next" onclick="changeSlide('promocoes', 1)">
                                <i class="fas fa-chevron-right"></i>
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                
                <!-- Categories Grid -->
                <div class="categories-section">
                    <h3 class="section-title">Categorias</h3>
                    <div class="categories-grid" id="categoriesGrid">
                        <?php foreach ($categoriasInfo as $categoriaNome => $categoriaInfo): 
                            $primeiroProduto = $produtosPorCategoria[$categoriaNome][0] ?? null;
                            $categoriaImagem = $primeiroProduto['imagem'] ?? null;
                        ?>
                            <div class="category-card" 
                                 data-category="<?php echo htmlspecialchars(strtolower($categoriaNome)); ?>"
                                 data-category-name="<?php echo htmlspecialchars($categoriaNome, ENT_QUOTES, 'UTF-8'); ?>"
                                 onclick="openCategory(this.getAttribute('data-category-name'))">
                                <?php if ($categoriaImagem): ?>
                                    <img src="<?php echo htmlspecialchars($categoriaImagem); ?>" alt="<?php echo htmlspecialchars($categoriaNome); ?>" class="category-image" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                    <div class="category-image" style="display: none; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--primary-color), #ffd700);">
                                        <i class="fas fa-utensils" style="font-size: 3rem; color: white;"></i>
                                    </div>
                                <?php else: ?>
                                    <div class="category-image" style="display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, var(--primary-color), #ffd700);">
                                        <i class="fas fa-utensils" style="font-size: 3rem; color: white;"></i>
                                    </div>
                                <?php endif; ?>
                                <div class="category-info">
                                    <div class="category-name"><?php echo htmlspecialchars($categoriaNome); ?></div>
                                    <div class="category-count"><?php echo count($produtosPorCategoria[$categoriaNome]); ?> itens</div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                
                <!-- Products by Category (Hidden by default, shown when category is clicked) -->
                <div id="categoryProductsSection" style="display: none;">
                    <div class="category-header">
                        <button class="btn-back-category" onclick="closeCategory()">
                            <i class="fas fa-arrow-left"></i> Voltar
                        </button>
                        <h3 id="categoryProductsTitle" class="category-products-title"></h3>
                    </div>
                    <div id="categoryProductsContainer" class="products-grid">
                        <!-- Products will be loaded here via JavaScript -->
                    </div>
                </div>
                
                <!-- Products by Category (Original - Hidden) -->
                <div id="productsContainer" style="display: none;">
                    <?php foreach ($produtosPorCategoria as $categoria => $produtosCategoria): ?>
                        <div class="category-section" data-category="<?php echo htmlspecialchars(strtolower($categoria)); ?>">
                            <h3 class="mt-4 mb-3"><?php echo htmlspecialchars($categoria); ?></h3>
                            <div class="products-grid">
                                <?php foreach ($produtosCategoria as $produto): ?>
                                    <div class="product-card" 
                                         data-product-name="<?php echo htmlspecialchars(strtolower($produto['nome'])); ?>" 
                                         data-category="<?php echo htmlspecialchars(strtolower($categoria)); ?>"
                                         data-product-id="<?php echo $produto['id']; ?>"
                                         data-product-data="<?php echo htmlspecialchars(json_encode($produto)); ?>"
                                         data-has-description="<?php echo !empty($produto['descricao']) ? 'true' : 'false'; ?>"
                                         style="cursor: pointer;">
                                        <?php if (!empty($produto['descricao'])): ?>
                                            <div class="product-info-icon" onclick="event.stopPropagation(); toggleProductTooltip(this);">
                                                <i class="fas fa-info"></i>
                                            </div>
                                            <div class="product-tooltip"><?php echo htmlspecialchars($produto['descricao']); ?></div>
                                        <?php endif; ?>
                                        <?php if ($produto['imagem']): ?>
                                            <img src="<?php echo htmlspecialchars($produto['imagem']); ?>" alt="<?php echo htmlspecialchars($produto['nome']); ?>" class="product-image" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                            <div class="product-image" style="display: none; align-items: center; justify-content: center; background: #f5f5f5;">
                                                <i class="fas fa-image" style="font-size: 3rem; color: #ccc;"></i>
                                            </div>
                                        <?php else: ?>
                                            <div class="product-image" style="display: flex; align-items: center; justify-content: center; background: #f5f5f5;">
                                                <i class="fas fa-image" style="font-size: 3rem; color: #ccc;"></i>
                                            </div>
                                        <?php endif; ?>
                                        <div class="product-info">
                                            <div class="product-name"><?php echo htmlspecialchars($produto['nome']); ?></div>
                                            <?php 
                                            $emPromocao = !empty($produto['em_promocao']) && !empty($produto['preco_promocional']) && $produto['preco_promocional'] > 0;
                                            ?>
                                            <?php if ($emPromocao): ?>
                                                <div class="product-price-promo">
                                                    <span class="price-old">R$ <?php echo number_format($produto['preco_normal'], 2, ',', '.'); ?></span>
                                                    <span class="price-new">R$ <?php echo number_format($produto['preco_promocional'], 2, ',', '.'); ?></span>
                                                </div>
                                            <?php else: ?>
                                                <div class="product-price">R$ <?php echo number_format($produto['preco_normal'], 2, ',', '.'); ?></div>
                                            <?php endif; ?>
                                            <button class="btn btn-primary btn-sm w-100 mt-2" onclick="event.stopPropagation(); personalizarProduto(<?php echo $produto['id']; ?>, <?php echo htmlspecialchars(json_encode($produto)); ?>)">
                                                <i class="fas fa-edit"></i> Editar
                                            </button>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <!-- No Results Message -->
                <div id="noResults" class="no-results" style="display: none;">
                    <i class="fas fa-search"></i>
                    <h4>Nenhum produto encontrado</h4>
                    <p>Tente buscar com outros termos</p>
                </div>
            <?php endif; ?>
            </div>
            
        <!-- Tab: Horários -->
        <div id="tab-horarios" class="tab-content">
            <h3 class="mb-4">Horário de funcionamento</h3>
            <ul class="hours-list">
                    <?php foreach ($diasSemana as $diaKey => $diaNome): 
                        $horario = $horarios[$diaKey] ?? ['aberto' => false, 'periodos' => []];
                        $periodos = $horario['periodos'] ?? [];
                    ?>
                    <li>
                        <span><strong><?php echo $diaNome; ?></strong></span>
                        <span>
                            <?php if ($horario['aberto'] && !empty($periodos)): ?>
                                <?php 
                                $periodosStr = [];
                                foreach ($periodos as $periodo) {
                                    $periodosStr[] = $periodo['inicio'] . ' - ' . $periodo['fim'];
                                }
                                echo implode(' / ', $periodosStr);
                                ?>
                            <?php else: ?>
                                <span class="text-muted">Fechado</span>
                            <?php endif; ?>
                        </span>
                    </li>
                    <?php endforeach; ?>
            </ul>
        </div>
        
        <!-- Tab: Reservas -->
        <div id="tab-reservas" class="tab-content">
            <h3 class="mb-4">Informações para reservar uma mesa</h3>
            <form class="reservation-form" id="reservationForm">
                <h5 class="mb-3">Informações de contato</h5>
                <div class="form-group">
                    <label for="celularReserva">Celular</label>
                    <input type="tel" id="celularReserva" name="celular" placeholder="(54) 99999-9999" required autocomplete="tel">
                    <small class="form-text text-muted" id="clienteBuscaStatus" style="display: none;"></small>
                </div>
                <div class="form-group">
                    <label for="nomeReserva">Nome</label>
                    <input type="text" id="nomeReserva" name="nome" required autocomplete="name">
                </div>
                <div class="form-group">
                    <label for="emailReserva">E-mail</label>
                    <input type="email" id="emailReserva" name="email" autocomplete="email">
                </div>
                
                <h5 class="mt-4 mb-3">Detalhes da reserva</h5>
                <div class="form-group">
                    <label for="numConvidados">Número de convidados</label>
                    <input type="number" id="numConvidados" name="num_convidados" min="1" required>
                </div>
                <div class="form-group">
                    <label for="dataReserva">Data da Reserva</label>
                    <input type="date" id="dataReserva" name="data_reserva" required>
                </div>
                <div class="form-group">
                    <label for="horaReserva">Hora</label>
                    <input type="time" id="horaReserva" name="hora_reserva" required>
                </div>
                <div class="form-group">
                    <label for="instrucoesReserva">Suas Instruções</label>
                    <textarea id="instrucoesReserva" name="instrucoes" placeholder="Observações especiais..."></textarea>
                </div>
                <button type="submit" class="btn-reserve">Reservar Mesa</button>
            </form>
    </div>
    
        <!-- Tab: Informações -->
        <div id="tab-informacoes" class="tab-content">
            <div class="info-section">
                <h5><i class="fas fa-map-marker-alt"></i> Endereço</h5>
                <div class="info-item">
                    <i class="fas fa-map-marker-alt"></i>
                    <div>
                        <div><?php echo htmlspecialchars($enderecoRua); ?></div>
                        <?php if ($enderecoBairro): ?>
                            <div>Bairro: <?php echo htmlspecialchars($enderecoBairro); ?></div>
                        <?php endif; ?>
                        <?php if ($enderecoCidade): ?>
                            <div><?php echo htmlspecialchars($enderecoCidade); ?></div>
                        <?php endif; ?>
        </div>
        </div>
    </div>
    
            <div class="info-section">
                <h5><i class="fas fa-clock"></i> Tempo de Preparo</h5>
                <div class="info-item">
                    <i class="fas fa-clock"></i>
                    <div>
                        <div>Estimativa de retirada: <?php echo $filial['tempo_medio_preparo'] ?? 20; ?> minutos</div>
                        <div>Estimativa de entrega: <?php echo ($filial['tempo_medio_preparo'] ?? 20) + 10; ?> minutos</div>
                </div>
            </div>
            </div>
            
            <div class="info-section">
                <h5>FORMAS DE PAGAMENTO:</h5>
                <div class="payment-methods">
                    <?php foreach ($formasPagamento as $forma): ?>
                        <div class="payment-method">
                            <i class="fas fa-<?php echo $forma['icone']; ?>"></i>
                            <div>
                                <div><strong><?php echo $forma['nome']; ?></strong></div>
                                <?php if (isset($forma['chave'])): ?>
                                    <small class="text-muted"><?php echo $forma['chave']; ?></small>
                                <?php endif; ?>
                </div>
                </div>
                    <?php endforeach; ?>
            </div>
                </div>
                </div>
            </div>
            
    <!-- Cart Button -->
    <div class="cart-button" onclick="toggleSidebar()">
        <i class="fas fa-shopping-cart"></i>
        <span class="cart-badge" id="cartBadge" style="display: none;">0</span>
    </div>
    
    <!-- Sidebar Overlay -->
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>
    
    <!-- Sidebar Right -->
    <div class="sidebar-right" id="sidebarRight">
        <div class="sidebar-header">
            <h3>Seu pedido</h3>
            <button class="close-sidebar" onclick="toggleSidebar()">
                <i class="fas fa-times"></i>
            </button>
        </div>
        
        <div class="sidebar-section">
            <div class="cart-items" id="cartItems">
                <p class="text-muted">Nenhum item adicionado ainda</p>
            </div>
        </div>
    </div>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        const mesaId = <?php echo $mesaId ? "'".htmlspecialchars($mesaId)."'" : "null"; ?>;
        const modoOperacaoLocal = <?php echo $modoOperacaoLocal ? "'".htmlspecialchars($modoOperacaoLocal)."'" : "null"; ?>;
        
        // ============================================
        // CONFIGURAÇÃO DO TOAST (Notificações Modernas)
        // ============================================
        const Toast = Swal.mixin({
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000,
            timerProgressBar: true,
            didOpen: (toast) => {
                toast.addEventListener('mouseenter', Swal.stopTimer)
                toast.addEventListener('mouseleave', Swal.resumeTimer)
            }
        });
        
        function showToast(title, icon = 'info') {
            Toast.fire({
                icon: icon,
                title: title
            });
        }

        // ============================================
        // Detecta automaticamente o tipo de pixel e dispara eventos de conversão
        function trackPixelEvent(eventName, eventData = {}) {
            try {
                // Facebook Pixel (fbq)
                if (typeof fbq !== 'undefined' && typeof fbq === 'function') {
                    if (eventName === 'ViewContent') {
                        fbq('track', 'ViewContent', {
                            content_name: eventData.content_name || '',
                            content_category: eventData.content_category || '',
                            content_ids: eventData.content_ids || [],
                            value: eventData.value || 0,
                            currency: 'BRL'
                        });
                    } else if (eventName === 'AddToCart') {
                        fbq('track', 'AddToCart', {
                            content_name: eventData.content_name || '',
                            content_category: eventData.content_category || '',
                            content_ids: eventData.content_ids || [],
                            value: eventData.value || 0,
                            currency: 'BRL',
                            num_items: eventData.num_items || 1
                        });
                    } else if (eventName === 'InitiateCheckout') {
                        fbq('track', 'InitiateCheckout', {
                            value: eventData.value || 0,
                            currency: 'BRL',
                            num_items: eventData.num_items || 0
                        });
                    } else if (eventName === 'Purchase') {
                        fbq('track', 'Purchase', {
                            value: eventData.value || 0,
                            currency: 'BRL',
                            contents: eventData.contents || [],
                            num_items: eventData.num_items || 0
                        });
                    } else if (eventName === 'CheckoutProgress') {
                        // Evento customizado para progresso do checkout
                        fbq('trackCustom', 'CheckoutProgress', {
                            checkout_step: eventData.checkout_step || '',
                            step_name: eventData.step_name || '',
                            step_number: eventData.step_number || 0,
                            value: eventData.value || 0,
                            currency: 'BRL'
                        });
                    } else if (eventName === 'CheckoutAbandoned') {
                        // Evento customizado para checkout abandonado
                        fbq('trackCustom', 'CheckoutAbandoned', {
                            abandoned_step: eventData.abandoned_step || '',
                            step_name: eventData.step_name || '',
                            step_number: eventData.step_number || 0,
                            value: eventData.value || 0,
                            currency: 'BRL',
                            num_items: eventData.num_items || 0
                        });
                    }
                }
                
                // Google Analytics 4 (gtag)
                if (typeof gtag !== 'undefined' && typeof gtag === 'function') {
                    if (eventName === 'ViewContent') {
                        gtag('event', 'view_item', {
                            currency: 'BRL',
                            value: eventData.value || 0,
                            items: [{
                                item_id: eventData.content_ids?.[0] || '',
                                item_name: eventData.content_name || '',
                                item_category: eventData.content_category || '',
                                price: eventData.value || 0,
                                quantity: 1
                            }]
                        });
                    } else if (eventName === 'AddToCart') {
                        gtag('event', 'add_to_cart', {
                            currency: 'BRL',
                            value: eventData.value || 0,
                            items: [{
                                item_id: eventData.content_ids?.[0] || '',
                                item_name: eventData.content_name || '',
                                item_category: eventData.content_category || '',
                                price: eventData.value || 0,
                                quantity: eventData.num_items || 1
                            }]
                        });
                    } else if (eventName === 'InitiateCheckout') {
                        gtag('event', 'begin_checkout', {
                            currency: 'BRL',
                            value: eventData.value || 0,
                            items: eventData.items || []
                        });
                    } else if (eventName === 'Purchase') {
                        // Converter contents para formato GA4 se necessário
                        const ga4Items = (eventData.contents || []).map(item => ({
                            item_id: item.item_id || item.id || '',
                            item_name: item.item_name || item.nome || '',
                            item_category: item.item_category || '',
                            price: item.price || item.preco || 0,
                            quantity: item.quantity || 1
                        }));
                        
                        gtag('event', 'purchase', {
                            transaction_id: eventData.transaction_id || '',
                            value: eventData.value || 0,
                            currency: 'BRL',
                            items: ga4Items
                        });
                    } else if (eventName === 'CheckoutProgress') {
                        // Evento customizado para progresso do checkout
                        gtag('event', 'checkout_progress', {
                            checkout_step: eventData.checkout_step || '',
                            step_name: eventData.step_name || '',
                            step_number: eventData.step_number || 0,
                            value: eventData.value || 0,
                            currency: 'BRL'
                        });
                    } else if (eventName === 'CheckoutAbandoned') {
                        // Evento customizado para checkout abandonado
                        gtag('event', 'checkout_abandoned', {
                            abandoned_step: eventData.abandoned_step || '',
                            step_name: eventData.step_name || '',
                            step_number: eventData.step_number || 0,
                            value: eventData.value || 0,
                            currency: 'BRL',
                            items: eventData.items || []
                        });
                    }
                }
                
                // Google Tag Manager (dataLayer)
                if (typeof dataLayer !== 'undefined' && Array.isArray(dataLayer)) {
                    if (eventName === 'ViewContent') {
                        dataLayer.push({
                            event: 'view_item',
                            ecommerce: {
                                currency: 'BRL',
                                value: eventData.value || 0,
                                items: [{
                                    item_id: eventData.content_ids?.[0] || '',
                                    item_name: eventData.content_name || '',
                                    item_category: eventData.content_category || '',
                                    price: eventData.value || 0,
                                    quantity: 1
                                }]
                            }
                        });
                    } else if (eventName === 'AddToCart') {
                        dataLayer.push({
                            event: 'add_to_cart',
                            ecommerce: {
                                currency: 'BRL',
                                value: eventData.value || 0,
                                items: [{
                                    item_id: eventData.content_ids?.[0] || '',
                                    item_name: eventData.content_name || '',
                                    item_category: eventData.content_category || '',
                                    price: eventData.value || 0,
                                    quantity: eventData.num_items || 1
                                }]
                            }
                        });
                    } else if (eventName === 'InitiateCheckout') {
                        dataLayer.push({
                            event: 'begin_checkout',
                            ecommerce: {
                                currency: 'BRL',
                                value: eventData.value || 0,
                                items: eventData.items || []
                            }
                        });
                    } else if (eventName === 'Purchase') {
                        // Converter contents para formato GTM se necessário
                        const gtmItems = (eventData.contents || []).map(item => ({
                            item_id: item.item_id || item.id || '',
                            item_name: item.item_name || item.nome || '',
                            item_category: item.item_category || '',
                            price: item.price || item.preco || 0,
                            quantity: item.quantity || 1
                        }));
                        
                        dataLayer.push({
                            event: 'purchase',
                            ecommerce: {
                                transaction_id: eventData.transaction_id || '',
                                value: eventData.value || 0,
                                currency: 'BRL',
                                items: gtmItems
                            }
                        });
                    } else if (eventName === 'CheckoutProgress') {
                        // Evento customizado para progresso do checkout
                        dataLayer.push({
                            event: 'checkout_progress',
                            checkout_step: eventData.checkout_step || '',
                            step_name: eventData.step_name || '',
                            step_number: eventData.step_number || 0,
                            value: eventData.value || 0,
                            currency: 'BRL'
                        });
                    } else if (eventName === 'CheckoutAbandoned') {
                        // Evento customizado para checkout abandonado
                        dataLayer.push({
                            event: 'checkout_abandoned',
                            abandoned_step: eventData.abandoned_step || '',
                            step_name: eventData.step_name || '',
                            step_number: eventData.step_number || 0,
                            value: eventData.value || 0,
                            currency: 'BRL',
                            items: eventData.items || []
                        });
                    }
                }
            } catch (error) {
                console.warn('Erro ao disparar evento de pixel:', error);
            }
        }
        
        // Tab switching
        document.querySelectorAll('.nav-link').forEach(link => {
            link.addEventListener('click', function(e) {
                e.preventDefault();
                const tabName = this.getAttribute('data-tab');
                
                // Update active tab
                document.querySelectorAll('.nav-link').forEach(l => l.classList.remove('active'));
                this.classList.add('active');
                
                // Show/hide content
                document.querySelectorAll('.tab-content').forEach(content => {
                    content.classList.remove('active');
                });
                document.getElementById('tab-' + tabName).classList.add('active');
            });
        });
        
        // Real-time search functionality
        const searchInput = document.getElementById('searchInput');
        const productsContainer = document.getElementById('productsContainer');
        const noResults = document.getElementById('noResults');
        
        if (searchInput) {
            searchInput.addEventListener('input', function() {
                const searchTerm = this.value.toLowerCase().trim();
                filterProducts(searchTerm);
            });
        }
        
        function filterProducts(searchTerm) {
            if (!productsContainer) return;
            
            const productCards = productsContainer.querySelectorAll('.product-card');
            const categorySections = productsContainer.querySelectorAll('.category-section');
            let hasVisibleProducts = false;
            
            if (searchTerm === '') {
                // Show all products and categories
                categorySections.forEach(section => {
                    section.classList.remove('hidden');
                    const products = section.querySelectorAll('.product-card');
                    products.forEach(product => {
                        product.style.display = '';
                    });
                });
                if (noResults) noResults.style.display = 'none';
                return;
            }
            
            // Filter products
            categorySections.forEach(section => {
                const products = section.querySelectorAll('.product-card');
                let hasVisibleInCategory = false;
                
                products.forEach(product => {
                    const productName = product.getAttribute('data-product-name') || '';
                    const category = product.getAttribute('data-category') || '';
                    
                    if (productName.includes(searchTerm) || category.includes(searchTerm)) {
                        product.style.display = '';
                        hasVisibleInCategory = true;
                        hasVisibleProducts = true;
                    } else {
                        product.style.display = 'none';
                    }
                });
                
                // Show/hide category section based on visible products
                if (hasVisibleInCategory) {
                    section.classList.remove('hidden');
                } else {
                    section.classList.add('hidden');
                }
            });
            
            // Show/hide no results message
            if (noResults) {
                if (hasVisibleProducts) {
                    noResults.style.display = 'none';
                } else {
                    noResults.style.display = 'block';
                }
            }
        }
        
        // Cart management
        // Load more promotional items to ensure we have backups when some are filtered out
        const upsellProducts = <?php echo json_encode(!empty($produtosPromocao) ? array_slice($produtosPromocao, 0, 10) : []); ?>;
        let cart = JSON.parse(localStorage.getItem('cart_<?php echo $filialId; ?>')) || [];
        
        function updateCart() {
            localStorage.setItem('cart_<?php echo $filialId; ?>', JSON.stringify(cart));
            updateCartUI();
        }
        
        function updateCartUI() {
            const cartItems = document.getElementById('cartItems');
            const cartBadge = document.getElementById('cartBadge');
            const totalItems = cart.reduce((sum, item) => sum + (item.quantity || 1), 0);
            
            // Update badge
            if (totalItems > 0) {
                cartBadge.textContent = totalItems;
                cartBadge.style.display = 'flex';
            } else {
                cartBadge.style.display = 'none';
            }
            
            if (cart.length === 0) {
                cartItems.innerHTML = '<p class="text-muted">Nenhum item adicionado ainda</p>';
                return;
            }
            
            let html = '';
            let total = 0;
            
            cart.forEach((item, index) => {
                // O preco_normal já contém o preço promocional se aplicável (definido em addToCart)
                const itemPreco = parseFloat(item.preco_normal || 0);
                const itemTotal = itemPreco * (item.quantity || 1);
                total += itemTotal;
                
                // Mostrar ingredientes personalizados se houver
                let ingredientesInfo = '';
                if (item.ingredientes_adicionados && item.ingredientes_adicionados.length > 0) {
                    const nomesAdicionados = item.ingredientes_adicionados.map(ing => ing.nome || ing).join(', ');
                    ingredientesInfo += `<small class="text-success d-block">+ ${nomesAdicionados}</small>`;
                }
                if (item.ingredientes_removidos && item.ingredientes_removidos.length > 0) {
                    const nomesRemovidos = item.ingredientes_removidos.map(ing => ing.nome || ing).join(', ');
                    ingredientesInfo += `<small class="text-danger d-block">- ${nomesRemovidos}</small>`;
                }
                
                html += `
                    <div class="cart-item" style="border-bottom: 1px solid #e0e0e0; padding-bottom: 1rem; margin-bottom: 1rem;">
                        <div style="flex: 1; width: 100%;">
                            <div style="display: flex; justify-content: space-between; align-items: start; margin-bottom: 0.5rem;">
                                <div style="flex: 1;">
                                    <div><strong>${item.nome}</strong></div>
                                    ${ingredientesInfo}
                                    <small>R$ ${itemPreco.toFixed(2).replace('.', ',')} unidade</small>
                                </div>
                                <div style="margin-left: 0.5rem;">
                                    <button onclick="removeFromCart(${index})" style="background: none; border: none; color: #dc3545; cursor: pointer; padding: 0.25rem;">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </div>
                            <div style="display: flex; align-items: center; gap: 0.5rem; margin-top: 0.5rem; margin-bottom: 0.5rem;">
                                <label style="font-size: 0.9rem; margin: 0;">Quantidade:</label>
                                <div style="display: flex; align-items: center; gap: 0.5rem; border: 1px solid #ddd; border-radius: 5px; padding: 0.25rem;">
                                    <button onclick="updateItemQuantity(${index}, ${(item.quantity || 1) - 1})" 
                                            style="background: var(--primary-color); border: none; color: #000; width: 30px; height: 30px; border-radius: 5px; cursor: ${(item.quantity || 1) <= 1 ? 'not-allowed' : 'pointer'}; font-weight: bold; display: flex; align-items: center; justify-content: center; opacity: ${(item.quantity || 1) <= 1 ? '0.5' : '1'};"
                                            ${(item.quantity || 1) <= 1 ? 'disabled' : ''}>
                                        <i class="fas fa-minus" style="font-size: 0.8rem;"></i>
                                    </button>
                                    <span style="min-width: 30px; text-align: center; font-weight: bold;">${item.quantity || 1}</span>
                                    <button onclick="updateItemQuantity(${index}, ${(item.quantity || 1) + 1})" 
                                            style="background: var(--primary-color); border: none; color: #000; width: 30px; height: 30px; border-radius: 5px; cursor: pointer; font-weight: bold; display: flex; align-items: center; justify-content: center;">
                                        <i class="fas fa-plus" style="font-size: 0.8rem;"></i>
                                    </button>
                                </div>
                                <div style="margin-left: auto; font-weight: bold;">
                                    R$ ${itemTotal.toFixed(2).replace('.', ',')}
                                </div>
                            </div>
                            <div style="margin-top: 0.5rem;">
                                <textarea 
                                    class="form-control" 
                                    id="observacao_${index}" 
                                    placeholder="Observação (opcional)" 
                                    rows="2" 
                                    style="font-size: 0.85rem; padding: 0.5rem; width: 100%; border: 1px solid #ddd; border-radius: 5px; resize: vertical;"
                                    onchange="updateItemObservacao(${index}, this.value)"
                                    onblur="updateItemObservacao(${index}, this.value)">${item.observacao || ''}</textarea>
                            </div>
                        </div>
                    </div>
                `;
            });
            
            // Sugestões: inteligentes quando o cardápio moderno está ativo; senão, só promoções fora do carrinho
            const availableUpsells = window.mmSugestoes
                ? window.mmSugestoes(3)
                : (upsellProducts ? upsellProducts.filter(prod => !cart.some(item => parseInt(item.id) === parseInt(prod.id))).slice(0, 3) : []);
            
            html += montarUpsellHtml(availableUpsells);

            // Add delivery options section before total
            if (mesaId) {
                html += `
                    <div style="margin-top: 1rem; padding-top: 1rem; border-top: 2px solid #e0e0e0; display: none;">
                        <select class="form-control" id="deliveryTypeSelect">
                            <option value="local" selected>Local</option>
                        </select>
                    </div>
                `;
            } else {
                html += `
                    <div style="margin-top: 1rem; padding-top: 1rem; border-top: 2px solid #e0e0e0;">
                        <h4 style="font-size: 1rem; margin-bottom: 0.5rem;">
                            <span class="icon" style="width: 30px; height: 30px; background: var(--primary-color); border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; color: #000; margin-right: 0.5rem;">
                                <i class="fas fa-user"></i>
                            </span>
                            Opções de entrega
                        </h4>
                        <select class="form-control" id="deliveryTypeSelect" style="width: 100%; padding: 0.5rem; border: 1px solid #ddd; border-radius: 5px; margin-bottom: 1rem;">
                            <option value="">(Selecione aqui)</option>
                            <option value="pickup">Retirar no Balcão</option>
                            <option value="delivery">Delivery</option>
                        </select>
                    </div>
                `;
            }
            
            html += `
                <div style="margin-top: 1rem; padding-top: 1rem; border-top: 2px solid #e0e0e0;">
                    <div style="display: flex; justify-content: space-between; font-weight: bold; font-size: 1.2rem;">
                        <span>Total:</span>
                        <span>R$ ${total.toFixed(2).replace('.', ',')}</span>
                    </div>
                    <button class="btn-reserve" style="margin-top: 1rem;" onclick="finalizarPedido()">Finalizar Pedido</button>
                </div>
            `;
            
            cartItems.innerHTML = html;
        }
        
        function montarUpsellHtml(lista) {
            if (!lista || lista.length === 0) return '';
            let h = `
                <div style="margin-top: 1rem; padding-top: 1rem; border-top: 2px solid #e0e0e0;">
                    <h4 style="font-size: 0.95rem; font-weight: 800; margin-bottom: 0.5rem; display: flex; align-items: center; justify-content: space-between; gap: 8px; white-space: nowrap;">
                        <span style="display: flex; align-items: center; gap: 7px;"><i class="ph-fill ph-sparkle" style="color: var(--primary-color); font-size: 1.15rem;"></i> Combina com seu pedido</span>
                        ${lista.length > 2 ? '<i class="ph-bold ph-arrows-horizontal" style="color: #9aa2af; font-size: 1.1rem;" title="Arraste para ver mais"></i>' : ''}
                    </h4>
                    <div class="mm-hscroll mm-drag" style="margin-bottom: 0; -webkit-mask-image: linear-gradient(to right, #000 calc(100% - 22px), transparent); mask-image: linear-gradient(to right, #000 calc(100% - 22px), transparent);">
            `;
            lista.forEach(prod => {
                const emPromo = prod.em_promocao && parseFloat(prod.preco_promocional) > 0;
                const preco = parseFloat(emPromo ? prod.preco_promocional : prod.preco_normal || 0).toFixed(2).replace('.', ',');
                const icone = '<div style="height: 84px; border-radius: 12px; background: #f1f2f6; display: flex; align-items: center; justify-content: center; color: #c3c8d1; font-size: 1.6rem;"><i class="ph-duotone ph-fork-knife"></i></div>';
                const foto = prod.imagem
                    ? `<img src="${prod.imagem}" alt="" draggable="false" style="width: 100%; height: 84px; object-fit: cover; border-radius: 12px; display: block;" onerror="this.outerHTML='<div style=&quot;height:84px;border-radius:12px;background:#f1f2f6;display:flex;align-items:center;justify-content:center;color:#c3c8d1;font-size:1.6rem&quot;><i class=&quot;ph-duotone ph-fork-knife&quot;></i></div>'">`
                    : icone;
                h += `
                    <div style="width: 124px; flex: 0 0 auto; background: #fff; border-radius: 16px; padding: 8px 8px 10px; box-shadow: 0 1px 2px rgba(15,17,21,.05), 0 8px 22px rgba(15,17,21,.09);">
                        ${foto}
                        <div style="font-size: 0.8rem; font-weight: 700; margin: 8px 2px 2px; line-height: 1.2; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; min-height: 2.4em;" title="${prod.nome}">${prod.nome}</div>
                        <div style="display: flex; align-items: center; justify-content: space-between; margin: 6px 2px 0;">
                            <span style="font-weight: 800; font-size: 0.88rem; ${emPromo ? 'color: #e11d74;' : ''}">R$ ${preco}</span>
                            <button type="button" aria-label="Adicionar ${prod.nome}" onclick='adicionarProdutoUpsell(${JSON.stringify(prod).replace(/'/g, "&#39;")})' style="width: 34px; height: 34px; border: 0; border-radius: 11px; background: linear-gradient(135deg, var(--primary-color), color-mix(in srgb, var(--primary-color) 68%, #000)); color: var(--on-primary); display: flex; align-items: center; justify-content: center; font-size: 1rem; cursor: pointer;"><i class="ph-bold ph-plus"></i></button>
                        </div>
                    </div>
                `;
            });
            return h + `
                    </div>
                </div>
            `;
        }

        /* Arrastar com o mouse para rolar listas horizontais (.mm-drag); no toque o navegador já faz isso. */
        (function () {
            let alvo = null, x0 = 0, s0 = 0, moveu = false;
            document.addEventListener('pointerdown', (e) => {
                if (e.pointerType !== 'mouse' || e.button !== 0) return;
                const el = e.target.closest('.mm-drag');
                if (!el || el.scrollWidth <= el.clientWidth) return;
                alvo = el; x0 = e.clientX; s0 = el.scrollLeft; moveu = false;
            });
            document.addEventListener('pointermove', (e) => {
                if (!alvo) return;
                const dx = e.clientX - x0;
                if (!moveu && Math.abs(dx) > 5) { moveu = true; alvo.classList.add('arrastando'); }
                if (moveu) { alvo.scrollLeft = s0 - dx; e.preventDefault(); }
            });
            const fim = () => { if (alvo) alvo.classList.remove('arrastando'); alvo = null; };
            document.addEventListener('pointerup', fim);
            document.addEventListener('pointercancel', fim);
            document.addEventListener('click', (e) => {
                if (moveu) { e.stopPropagation(); e.preventDefault(); moveu = false; }
            }, true);
        })();

        function adicionarProdutoUpsell(produto) {
            let cartItem = {
                id: produto.id,
                nome: produto.nome,
                preco_normal: produto.preco_promocional && parseFloat(produto.preco_promocional) > 0 ? parseFloat(produto.preco_promocional) : parseFloat(produto.preco_normal),
                quantity: 1,
                observacao: '',
                ingredientes_adicionados: [],
                ingredientes_removidos: [],
                ingredientes_obrigatorios: []
            };
            
            const existingItemIndex = cart.findIndex(item => 
                item.id === cartItem.id && 
                JSON.stringify(item.ingredientes_adicionados) === JSON.stringify(cartItem.ingredientes_adicionados) &&
                JSON.stringify(item.ingredientes_removidos) === JSON.stringify(cartItem.ingredientes_removidos) &&
                JSON.stringify(item.ingredientes_obrigatorios) === JSON.stringify(cartItem.ingredientes_obrigatorios)
            );
            
            if (existingItemIndex > -1) {
                cart[existingItemIndex].quantity += 1;
            } else {
                cart.push(cartItem);
            }
            
            updateCart();
            
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: 'Adicionado ao carrinho!',
                    showConfirmButton: false,
                    timer: 2000
                });
            } else {
                showToast('Adicionado ao carrinho!', 'info');
            }
        }
        
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebarRight');
            const overlay = document.getElementById('sidebarOverlay');
            
            sidebar.classList.toggle('open');
            overlay.classList.toggle('show');
        }
        
        async function personalizarProduto(produtoId, produto) {
            try {
                // Buscar ingredientes do produto
                const response = await fetch(`mvc/ajax/produtos_cardapio_online.php?action=buscar_produto&produto_id=${produtoId}&tenant_id=<?php echo $tenantId; ?>&filial_id=<?php echo $filialId; ?>`);
                const data = await response.json();
                
                if (!data.success) {
                    throw new Error(data.message || 'Erro ao buscar produto');
                }
                
                const ingredientesProduto = data.ingredientes || [];
                const todosIngredientes = data.todos_ingredientes || [];
                
                // Mostrar modal de personalização
                mostrarModalPersonalizacao(produto, ingredientesProduto, todosIngredientes);
            } catch (error) {
                console.error('Erro ao buscar produto:', error);
                showToast('Erro ao carregar produto. Adicionando sem personalização.', 'info');
                addToCart(produto);
            }
        }
        
        function mostrarModalPersonalizacao(produto, ingredientesProduto, todosIngredientes) {
            // Criar modal HTML
            const modalHtml = `
                <div class="checkout-modal" id="personalizacaoModal" style="z-index: 3000;">
                    <div class="checkout-content" style="max-width: 600px;">
                        <button class="close-checkout" onclick="fecharModalPersonalizacao()">
                            <i class="fas fa-times"></i>
                        </button>
                        <h3 class="mb-3">Editar ${produto.nome}</h3>
                        <div class="mb-3">
                            ${(() => {
                                const emPromocao = produto.em_promocao && produto.preco_promocional && parseFloat(produto.preco_promocional) > 0;
                                const precoBase = emPromocao ? parseFloat(produto.preco_promocional) : parseFloat(produto.preco_normal || 0);
                                if (emPromocao) {
                                    return `<strong>Preço base: <span style="text-decoration: line-through; color: #999;">R$ ${parseFloat(produto.preco_normal || 0).toFixed(2).replace('.', ',')}</span> <span style="color: #dc3545;">R$ ${precoBase.toFixed(2).replace('.', ',')}</span></strong>`;
                                } else {
                                    return `<strong>Preço base: R$ ${precoBase.toFixed(2).replace('.', ',')}</strong>`;
                                }
                            })()}
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><strong>Ingredientes do Produto (clique para remover):</strong></label>
                            <div id="ingredientesProduto" class="ingredientes-list" style="max-height: 200px; overflow-y: auto; border: 1px solid #ddd; padding: 10px; border-radius: 5px;">
                                ${ingredientesProduto.map(ing => `
                                    <div class="ingrediente-item" data-ingrediente-id="${ing.id}" data-ingrediente-nome="${ing.nome}" data-preco="${ing.preco_adicional || 0}" data-ja-estava="true" style="display: flex; justify-content: space-between; align-items: center; padding: 8px; margin-bottom: 5px; background: #d4edda; border-radius: 5px; cursor: pointer;" onclick="toggleIngrediente(this)">
                                        <span>${ing.nome}${ing.preco_adicional > 0 ? ` (+R$ ${parseFloat(ing.preco_adicional).toFixed(2).replace('.', ',')})` : ''}</span>
                                        <span class="badge bg-success">COM</span>
                                    </div>
                                `).join('')}
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label"><strong>Adicionar Ingredientes (clique para adicionar):</strong></label>
                            <div id="ingredientesDisponiveis" class="ingredientes-list" style="max-height: 200px; overflow-y: auto; border: 1px solid #ddd; padding: 10px; border-radius: 5px;">
                                ${todosIngredientes.filter(ing => !ingredientesProduto.some(ip => ip.id === ing.id)).map(ing => `
                                    <div class="ingrediente-item" data-ingrediente-id="${ing.id}" data-ingrediente-nome="${ing.nome}" data-preco="${ing.preco_adicional || 0}" data-ja-estava="false" style="display: flex; justify-content: space-between; align-items: center; padding: 8px; margin-bottom: 5px; background: #f8d7da; border-radius: 5px; cursor: pointer;" onclick="toggleIngrediente(this)">
                                        <span>${ing.nome}${ing.preco_adicional > 0 ? ` (+R$ ${parseFloat(ing.preco_adicional).toFixed(2).replace('.', ',')})` : ''}</span>
                                        <span class="badge bg-danger">SEM</span>
                                    </div>
                                `).join('')}
                            </div>
                        </div>
                        <div class="mb-3">
                            <strong>Preço Total: R$ <span id="precoTotalPersonalizado">${parseFloat(produto.preco_normal || 0).toFixed(2).replace('.', ',')}</span></strong>
                        </div>
                        <button class="btn btn-primary w-100" onclick="adicionarProdutoPersonalizado()">
                            <i class="fas fa-cart-plus"></i> Adicionar ao Carrinho
                        </button>
                    </div>
                </div>
            `;
            
            document.body.insertAdjacentHTML('beforeend', modalHtml);
            
            // Armazenar dados do produto para uso posterior
            window.produtoPersonalizacao = produto;
            window.ingredientesOriginais = ingredientesProduto.map(ing => ing.id);
            window.ingredientesOriginaisData = ingredientesProduto.map(ing => ({
                id: ing.id,
                nome: ing.nome,
                preco_adicional: parseFloat(ing.preco_adicional || 0)
            }));
            window.ingredientesSelecionados = ingredientesProduto.map(ing => ({
                id: ing.id,
                nome: ing.nome,
                preco_adicional: parseFloat(ing.preco_adicional || 0),
                ja_estava: true
            }));
        }
        
        // Função para controlar tooltip do produto no mobile
        function toggleProductTooltip(iconElement) {
            const productCard = iconElement.closest('.product-card, .product-card-carousel');
            if (!productCard) return;
            
            const tooltip = productCard.querySelector('.product-tooltip');
            if (!tooltip) return;
            
            // Fechar outros tooltips abertos
            document.querySelectorAll('.product-tooltip.active').forEach(activeTooltip => {
                if (activeTooltip !== tooltip) {
                    activeTooltip.classList.remove('active');
                    const activeCard = activeTooltip.closest('.product-card, .product-card-carousel');
                    if (activeCard) {
                        activeCard.classList.remove('tooltip-active');
                        const activeIcon = activeCard.querySelector('.product-info-icon');
                        if (activeIcon) {
                            activeIcon.classList.remove('active');
                        }
                    }
                }
            });
            
            // Toggle do tooltip atual
            const isActive = tooltip.classList.contains('active');
            if (isActive) {
                tooltip.classList.remove('active');
                productCard.classList.remove('tooltip-active');
                iconElement.classList.remove('active');
            } else {
                tooltip.classList.add('active');
                productCard.classList.add('tooltip-active');
                iconElement.classList.add('active');
            }
        }
        
        // Fechar tooltips ao clicar fora
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.product-card') && !e.target.closest('.product-card-carousel') && !e.target.closest('.product-info-icon')) {
                document.querySelectorAll('.product-tooltip.active').forEach(tooltip => {
                    tooltip.classList.remove('active');
                    const card = tooltip.closest('.product-card, .product-card-carousel');
                    if (card) {
                        card.classList.remove('tooltip-active');
                        const icon = card.querySelector('.product-info-icon');
                        if (icon) {
                            icon.classList.remove('active');
                        }
                    }
                });
            }
        });
        
        function toggleIngrediente(element) {
            const ingredienteId = parseInt(element.dataset.ingredienteId);
            const ingredienteNome = element.dataset.ingredienteNome || element.querySelector('span').textContent.split(' (+')[0];
            const jaEstava = element.dataset.jaEstava === 'true';
            const precoAdicional = parseFloat(element.dataset.preco || 0);
            const eraOriginal = window.ingredientesOriginais.includes(ingredienteId);
            
            if (jaEstava) {
                // Remover ingrediente (estava selecionado, agora vai remover)
                window.ingredientesSelecionados = window.ingredientesSelecionados.filter(ing => ing.id !== ingredienteId);
                element.style.background = '#f8d7da';
                element.querySelector('.badge').className = 'badge bg-danger';
                element.querySelector('.badge').textContent = 'SEM';
                element.dataset.jaEstava = 'false';
            } else {
                // Adicionar ingrediente
                window.ingredientesSelecionados.push({
                    id: ingredienteId,
                    nome: ingredienteNome,
                    preco_adicional: precoAdicional,
                    ja_estava: eraOriginal
                });
                element.style.background = '#d4edda';
                element.querySelector('.badge').className = 'badge bg-success';
                element.querySelector('.badge').textContent = 'COM';
                element.dataset.jaEstava = 'true';
            }
            
            atualizarPrecoPersonalizado();
        }
        
        function atualizarPrecoPersonalizado() {
            if (!window.produtoPersonalizacao) return;
            
            // Usar preço promocional se estiver em promoção, senão usar preço normal
            const emPromocao = window.produtoPersonalizacao.em_promocao && window.produtoPersonalizacao.preco_promocional && parseFloat(window.produtoPersonalizacao.preco_promocional) > 0;
            let precoTotal = emPromocao ? parseFloat(window.produtoPersonalizacao.preco_promocional) : parseFloat(window.produtoPersonalizacao.preco_normal || 0);
            
            // Adicionar preços dos ingredientes adicionados (que não estavam originalmente)
            window.ingredientesSelecionados.forEach(ing => {
                if (!ing.ja_estava) {
                    precoTotal += ing.preco_adicional;
                }
            });
            
            document.getElementById('precoTotalPersonalizado').textContent = precoTotal.toFixed(2).replace('.', ',');
        }
        
        function adicionarProdutoPersonalizado() {
            if (!window.produtoPersonalizacao) return;
            
            // Ingredientes adicionados são os que estão selecionados mas não eram originais
            const ingredientesAdicionados = window.ingredientesSelecionados
                .filter(ing => !ing.ja_estava)
                .map(ing => ({
                    id: ing.id,
                    nome: ing.nome,
                    preco_adicional: ing.preco_adicional
                }));
            
            // Ingredientes removidos são os que eram originais mas não estão mais selecionados
            const ingredientesRemovidos = window.ingredientesOriginaisData
                .filter(ingOriginal => !window.ingredientesSelecionados.some(ing => ing.id === ingOriginal.id))
                .map(ingOriginal => ({
                    id: ingOriginal.id,
                    nome: ingOriginal.nome,
                    preco_adicional: ingOriginal.preco_adicional
                }));
            
            // Calcular preço final - usar preço promocional se estiver em promoção
            const emPromocao = window.produtoPersonalizacao.em_promocao && window.produtoPersonalizacao.preco_promocional && parseFloat(window.produtoPersonalizacao.preco_promocional) > 0;
            let precoFinal = emPromocao ? parseFloat(window.produtoPersonalizacao.preco_promocional) : parseFloat(window.produtoPersonalizacao.preco_normal || 0);
            ingredientesAdicionados.forEach(ing => {
                precoFinal += ing.preco_adicional;
            });
            
            // Adicionar ao carrinho
            const existingItem = cart.find(item => 
                item.id === window.produtoPersonalizacao.id && 
                JSON.stringify(item.ingredientes_adicionados || []) === JSON.stringify(ingredientesAdicionados) &&
                JSON.stringify(item.ingredientes_removidos || []) === JSON.stringify(ingredientesRemovidos)
            );
            
            if (existingItem) {
                existingItem.quantity++;
            } else {
                cart.push({
                    id: window.produtoPersonalizacao.id,
                    nome: window.produtoPersonalizacao.nome,
                    preco_normal: precoFinal,
                    quantity: 1,
                    ingredientes_adicionados: ingredientesAdicionados,
                    ingredientes_removidos: ingredientesRemovidos,
                    observacao: ''
                });
            }
            
            updateCart();
            fecharModalPersonalizacao();
        }
        
        function fecharModalPersonalizacao() {
            const modal = document.getElementById('personalizacaoModal');
            if (modal) modal.remove();
            window.produtoPersonalizacao = null;
            window.ingredientesSelecionados = [];
            window.ingredientesOriginais = [];
            window.ingredientesOriginaisData = [];
        }
        
        function addToCart(product) {
            if (!product || !product.id) {
                showToast('Erro: Produto inválido', 'info');
                return;
            }
            
            // Verificar se é produto sem personalização (sem ingredientes_adicionados/removidos)
            const existingItem = cart.find(item => 
                item.id === product.id && 
                (!item.ingredientes_adicionados || item.ingredientes_adicionados.length === 0) &&
                (!item.ingredientes_removidos || item.ingredientes_removidos.length === 0) &&
                (!item.observacao || item.observacao.trim() === '')
            );
            
            // Usar preço promocional se estiver em promoção, senão usar preço normal
            const emPromocao = product.em_promocao && product.preco_promocional && parseFloat(product.preco_promocional) > 0;
            const productPrice = emPromocao ? parseFloat(product.preco_promocional) : (parseFloat(product.preco_normal) || 0);
            const productCategory = product.categoria_nome || 'Geral';
            
            if (existingItem) {
                existingItem.quantity++;
            } else {
                cart.push({
                    id: product.id,
                    nome: product.nome,
                    preco_normal: productPrice,
                    quantity: 1,
                    ingredientes_adicionados: product.ingredientes_adicionados || [],
                    ingredientes_removidos: product.ingredientes_removidos || [],
                    observacao: product.observacao || ''
                });
            }
            
            // Disparar evento AddToCart do pixel
            trackPixelEvent('AddToCart', {
                content_name: product.nome,
                content_category: productCategory,
                content_ids: [product.id.toString()],
                value: productPrice,
                num_items: existingItem ? existingItem.quantity : 1
            });
            
            updateCart();
        }
        
        function updateItemObservacao(index, observacao) {
            if (cart[index]) {
                cart[index].observacao = observacao;
                updateCart();
            }
        }
        
        function updateItemQuantity(index, newQuantity) {
            if (cart[index] && newQuantity > 0) {
                cart[index].quantity = newQuantity;
                updateCart();
            } else if (cart[index] && newQuantity <= 0) {
                // Remove item if quantity is 0 or less
                removeFromCart(index);
            }
        }
        
        function removeFromCart(index) {
            cart.splice(index, 1);
                    updateCart();
        }
        
        function finalizarPedido() {
            if (cart.length === 0) {
                showToast('Seu carrinho está vazio!', 'info');
                return;
            }
            
            const deliveryType = document.getElementById('deliveryTypeSelect').value;
            if (!deliveryType) {
                showToast('Por favor, selecione uma opção de entrega', 'info');
                return;
            }
            
            if (!<?php echo $isOpen ? 'true' : 'false'; ?>) {
                showToast('O estabelecimento está fechado no momento. Verifique o horário de funcionamento.', 'info');
                return;
            }
            
            // Show checkout modal
            showCheckoutModal();
        }
        
        function showCheckoutModal() {
            // Resetar flag de checkout completado quando inicia novo checkout
            checkoutCompleted = false;
            
            // Calcular valor total do carrinho para o evento de conversão
            const totalValue = cart.reduce((sum, item) => {
                return sum + (parseFloat(item.preco_normal || 0) * (item.quantity || 1));
            }, 0);
            
            const totalItems = cart.reduce((sum, item) => sum + (item.quantity || 1), 0);
            
            // Preparar itens para Google Analytics/GTM
            const items = cart.map(item => ({
                item_id: item.id.toString(),
                item_name: item.nome,
                price: parseFloat(item.preco_normal || 0),
                quantity: item.quantity || 1
            }));
            
            // Disparar evento InitiateCheckout do pixel
            trackPixelEvent('InitiateCheckout', {
                value: totalValue,
                num_items: totalItems,
                items: items
            });
            
            // Create modal HTML
            const modalHtml = `
                <div class="checkout-modal" id="checkoutModal">
                    <div class="checkout-content">
                        <button class="close-checkout" onclick="closeCheckoutModal()">
                            <i class="fas fa-times"></i>
                        </button>
                        <h2 class="mb-4">Finalizar Pedido</h2>
                        
                        <div id="checkoutStep1" class="checkout-step">
                            <h5 class="mb-3">Seus Dados</h5>
                            <p class="text-muted small mb-3">Preencha seus dados para podermos preparar e entregar seu pedido perfeitamente. Se você já tem cadastro, busque pelo WhatsApp.</p>
                            <label class="form-label">WhatsApp com DDD</label>
                            <div class="input-group mb-3">
                                <input type="tel" class="form-control" id="customerPhone" placeholder="(11) 99999-9999" required oninput="mascaraTelefone(this)" onblur="if(this.value.length >= 14) buscarClienteSilencioso()">
                                <button class="btn btn-outline-primary" onclick="buscarCliente()" id="btnBuscarCliente" type="button">
                                    <i class="fas fa-search"></i> Buscar
                                </button>
                            </div>
                            <div id="clienteSearchResult" class="alert" style="display: none;"></div>
                            
                            <div id="customerDataFields" style="margin-top: 15px;">
                                <div id="checkoutError" class="alert alert-danger" style="display: none; margin-bottom: 15px;"></div>
                                <input type="text" class="form-control mb-2" id="customerName" placeholder="Seu Nome completo" required>
                                <button class="btn btn-primary w-100 py-2" style="font-weight: bold; font-size: 1.1rem; border-radius: 8px;" onclick="proximoPasso(1)">Continuar para Entrega</button>
                            </div>
                        </div>
                        
                        <div id="checkoutStep2" class="checkout-step" style="display: none;">
                            <!-- Este passo não é mais usado, mantido para compatibilidade -->
                        </div>
                        
                        <div id="checkoutStep3" class="checkout-step" style="display: none;">
                            <h5 class="mb-3">Endereço de Entrega</h5>
                            <div id="enderecosExistentes" style="display: none;">
                                <label class="form-label">Selecione um endereço salvo:</label>
                                <select class="form-select mb-3" id="enderecoSelecionado" onchange="preencherEnderecoSelecionado()">
                                    <option value="">-- Selecione um endereço --</option>
                                </select>
                                <div id="taxaEntregaInfoSelect" class="alert alert-info mt-2 mb-3" style="display: none;">
                                    <small><i class="fas fa-info-circle"></i> <span id="taxaEntregaTextoSelect">Calculando taxa de entrega...</span></small>
                                </div>
                                <div class="text-center mb-3">
                                    <span class="text-muted">ou</span>
                                </div>
                                <button class="btn btn-outline-secondary w-100 mb-3" onclick="mostrarNovoEndereco()">
                                    <i class="fas fa-plus"></i> Adicionar Novo Endereço
                                </button>
                            </div>
                            <div id="enderecoSection" style="display: block;">
                                <input type="text" class="form-control mb-2" id="deliveryAddress" placeholder="Rua, número, complemento">
                                <?php if (!empty($bairrosEntrega)): ?>
                                    <style>
                                        #bairroPicker { margin-bottom: 8px; }
                                        #bairroPicker .bp-field { position: relative; }
                                        #bairroPicker .bp-field > i.bp-ico { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #888; pointer-events: none; }
                                        #bairroPicker .bp-field > i.bp-caret { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); color: #888; pointer-events: none; transition: transform .15s; }
                                        #bairroPicker.aberto .bp-caret { transform: translateY(-50%) rotate(180deg); }
                                        #bairroBusca { padding-left: 36px; padding-right: 34px; }
                                        #bairroLista { display: none; margin-top: 6px; max-height: 210px; overflow-y: auto; -webkit-overflow-scrolling: touch; overscroll-behavior: contain; border: 1px solid #dee2e6; border-radius: 10px; background: #fff; }
                                        #bairroPicker.aberto #bairroLista { display: block; }
                                        #bairroLista .bp-item { display: flex; align-items: center; justify-content: space-between; gap: 10px; width: 100%; padding: 11px 14px; border: 0; border-bottom: 1px solid #f0f0f0; background: #fff; text-align: left; font-size: 0.95rem; color: #222; cursor: pointer; }
                                        #bairroLista .bp-item:last-child { border-bottom: 0; }
                                        #bairroLista .bp-item:active, #bairroLista .bp-item:hover { background: #f6f7f9; }
                                        #bairroLista .bp-item.sel { background: color-mix(in srgb, var(--primary-color) 10%, #fff); box-shadow: inset 3px 0 0 var(--primary-color); font-weight: 600; }
                                        #bairroLista .bp-taxa { flex: none; font-size: 0.8rem; font-weight: 600; color: #444; background: #eef0f3; border-radius: 20px; padding: 3px 10px; }
                                        #bairroLista .bp-fora { color: #8a5a00; background: #fff8e6; font-weight: 600; }
                                        #bairroLista .bp-vazio { padding: 12px 14px; color: #777; font-size: 0.9rem; }
                                    </style>
                                    <div id="bairroPicker">
                                        <div class="bp-field">
                                            <i class="fas fa-search bp-ico"></i>
                                            <input type="text" class="form-control" id="bairroBusca" placeholder="Toque para escolher seu bairro" autocomplete="off" inputmode="search" onfocus="abrirBairroLista()" oninput="filtrarBairros(this.value)">
                                            <i class="fas fa-chevron-down bp-caret"></i>
                                        </div>
                                        <div id="bairroLista" role="listbox"></div>
                                    </div>
                                    <select class="form-select mb-2" id="deliveryNeighborhood" style="display: none;" onchange="onBairroChange()">
                                        <option value="">Selecione seu Bairro</option>
                                        <?php foreach($bairrosEntrega as $b): ?>
                                            <option value="<?php echo htmlspecialchars($b['bairro']); ?>" data-taxa="<?php echo $b['taxa']; ?>"><?php echo htmlspecialchars($b['bairro']); ?> - R$ <?php echo number_format($b['taxa'], 2, ',', '.'); ?></option>
                                        <?php endforeach; ?>
                                        <option value="__fora__">Meu bairro não está na lista</option>
                                    </select>
                                    <div id="bairroForaBox" class="alert alert-warning mb-2" style="display: none;">
                                        <div class="mb-2"><i class="fas fa-exclamation-triangle"></i> <strong id="bairroForaTitulo">Não encontramos seu bairro na lista.</strong></div>
                                        <small class="d-block mb-2">Pode ser que ainda não entreguemos aí, ou que a taxa precise ser combinada. Fale com <?php echo htmlspecialchars($filial['nome'] ?? 'o estabelecimento'); ?> para verificar.</small>
                                        <a id="bairroForaWhats" href="#" target="_blank" rel="noopener" onclick="montarLinkBairroWhats()" class="btn btn-success w-100" style="display: none;">
                                            <i class="fab fa-whatsapp"></i> Falar com o estabelecimento
                                        </a>
                                        <small id="bairroForaSemTel" class="d-block text-muted" style="display: none;">Contato não cadastrado. Retire no balcão ou ligue para o estabelecimento.</small>
                                    </div>
                                <?php else: ?>
                                    <input type="text" class="form-control mb-2" id="deliveryNeighborhood" placeholder="Bairro">
                                <?php endif; ?>
                                <input type="text" class="form-control mb-2" id="deliveryCity" placeholder="Cidade">
                                <input type="text" class="form-control mb-2" id="deliveryCEP" placeholder="CEP">
                                <input type="text" class="form-control mb-2" id="deliveryEstado" placeholder="Estado (UF)">
                                <button class="btn btn-primary w-100 mt-2 mb-2" id="btnAdicionarEndereco" onclick="adicionarEndereco()">
                                    <i class="fas fa-save"></i> Adicionar Endereço
                                </button>
                                <div id="taxaEntregaInfo" class="alert alert-info mt-2" style="display: none;">
                                    <small><i class="fas fa-info-circle"></i> <span id="taxaEntregaTexto">Calculando taxa de entrega...</span></small>
                                </div>
                            </div>
                            <button class="btn btn-primary w-100 mt-2" onclick="proximoPasso(3)">Continuar</button>
                        </div>
                        
                        <div id="checkoutStep4" class="checkout-step" style="display: none;">
                            <h5 class="mb-3">Forma de Pagamento</h5>
                            <?php if ($filial['aceita_pagamento_online']): ?>
                                <div class="payment-option" onclick="selectPayment('online')">
                                    <input type="radio" name="paymentMethod" value="online" id="paymentOnline">
                                    <label for="paymentOnline">
                                        <strong>Pagar Online</strong>
                                        <br><small class="text-muted">PIX ou Cartão via Asaas</small>
                                    </label>
                                </div>
                                
                                <!-- Botões de PIX e Cartão - aparecem quando Pagar Online é selecionado -->
                                <div id="onlinePaymentButtons" style="display: none; margin-top: 15px; padding: 15px; background: #f8f9fa; border-radius: 8px;">
                                    
                                    <div id="onlinePaymentData" style="display: none; margin-bottom: 15px;">
                                        <div class="alert alert-warning mb-2" style="font-size: 0.9rem; padding: 10px;">
                                            <i class="fas fa-exclamation-triangle"></i> Para pagamento online, precisamos destes dados:
                                        </div>
                                        <input type="email" class="form-control mb-2" id="customerEmail" placeholder="Seu E-mail" oninput="checkOnlinePaymentFields()">
                                        <input type="text" class="form-control mb-2" id="customerCpf" placeholder="Seu CPF ou CNPJ" oninput="checkOnlinePaymentFields()">
                                    </div>

                                    <h6 class="mb-3" id="onlinePaymentTitle">Escolha o método de pagamento:</h6>
                                    <div class="d-grid gap-2">
                                        <button id="btnPix" class="btn btn-success btn-lg" onclick="finalizarPedidoOnline('PIX')" style="margin-bottom: 10px;">
                                            <i class="fas fa-qrcode"></i> <span class="btn-text">Pagar com PIX</span>
                                        </button>
                                        <button id="btnCartao" class="btn btn-primary btn-lg" onclick="finalizarPedidoOnline('CREDIT_CARD')">
                                            <i class="fas fa-credit-card"></i> <span class="btn-text">Pagar com Cartão</span>
                                        </button>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <?php if ($golpayAtivo): ?>
                                <div class="payment-option" onclick="selectPayment('golpay')">
                                    <input type="radio" name="paymentMethod" value="golpay" id="paymentGolPay">
                                    <label for="paymentGolPay">
                                        <strong>Pagar com GolPay</strong> <span class="badge bg-success ms-1">cashback</span>
                                        <br><small class="text-muted">PIX ou FGOL — você ganha cashback no GolPay</small>
                                    </label>
                                </div>
                                <div id="golpayPaymentButtons" style="display: none; margin-top: 12px; padding: 15px; background: #f8f9fa; border-radius: 8px;">
                                    <p class="small text-muted mb-2">Você será levado ao GolPay para confirmar o pagamento. É preciso ter (ou criar) uma conta GolPay. Seu pedido só é preparado depois do pagamento.</p>
                                    <button type="button" id="btnGolPay" class="btn btn-success btn-lg w-100" onclick="finalizarPedidoGolPay()">
                                        <i class="fas fa-bolt"></i> <span class="btn-text">Pagar com GolPay</span>
                                    </button>
                                </div>
                            <?php endif; ?>
                            <?php if ($filial['aceita_pagamento_na_hora']): ?>
                                <div class="payment-option" onclick="selectPayment('on_delivery')">
                                    <input type="radio" name="paymentMethod" value="on_delivery" id="paymentOnDelivery" checked>
                                    <label for="paymentOnDelivery">
                                        <strong>Pagar na Hora</strong>
                                        <br><small class="text-muted">Na retirada ou entrega</small>
                                    </label>
                                </div>
                            <?php endif; ?>
                            <button class="btn btn-primary w-100 mt-3" id="btnContinuarStep4" onclick="proximoPasso(4)">Continuar</button>
                        </div>
                        
                        <div id="checkoutStep4b" class="checkout-step" style="display: none;">
                            <!-- Este passo não é mais usado, mantido para compatibilidade -->
                        </div>
                        
                        <div id="checkoutStep5" class="checkout-step" style="display: none;">
                            <h5 class="mb-3">Forma de Pagamento na Entrega</h5>
                            <div class="mb-3">
                                <label class="form-label">Selecione a forma de pagamento:</label>
                                <select class="form-select" id="formaPagamentoDetalhada" required onchange="toggleTrocoField()">
                                    <option value="">-- Selecione --</option>
                                    <option value="Dinheiro">Dinheiro</option>
                                    <option value="Cartão de Débito">Cartão de Débito</option>
                                    <option value="Cartão de Crédito">Cartão de Crédito</option>
                                    <option value="PIX">PIX</option>
                                    <option value="Vale Refeição">Vale Refeição</option>
                                </select>
                            </div>
                            <div class="mb-3" id="trocoField" style="display: none;">
                                <label class="form-label fw-semibold">Precisa de troco?</label>
                                <div class="d-flex gap-2 mb-2">
                                    <button type="button" class="btn btn-outline-secondary flex-fill" id="trocoNao" onclick="escolherTroco(false)">Não preciso</button>
                                    <button type="button" class="btn btn-outline-secondary flex-fill" id="trocoSim" onclick="escolherTroco(true)">Sim, preciso</button>
                                </div>
                                <div id="trocoValorBox" style="display: none;">
                                    <label class="form-label">Troco para quanto?</label>
                                    <div class="input-group">
                                        <span class="input-group-text">R$</span>
                                        <input type="number" inputmode="decimal" class="form-control" id="trocoPara" step="0.01" min="0" placeholder="0,00">
                                    </div>
                                    <div id="trocoSugestoes" class="d-flex flex-wrap gap-2 mt-2"></div>
                                    <small class="text-muted d-block mt-2" id="trocoDica"></small>
                                </div>
                            </div>
                            <div class="d-flex gap-2 mt-3">
                                <button class="btn btn-secondary flex-fill" onclick="voltarPasso()">Voltar</button>
                                <button class="btn btn-primary flex-fill" onclick="proximoPasso(5)">Continuar</button>
                            </div>
                        </div>
                        
                        <div id="checkoutStep6" class="checkout-step" style="display: none;">
                            <h5 class="mb-3">Resumo do Pedido</h5>
                            <div id="orderSummary"></div>
                            <div class="d-flex justify-content-between mt-3 pt-3 border-top">
                                <strong>Total:</strong>
                                <strong id="orderTotal">R$ 0,00</strong>
                            </div>
                            <div class="d-flex gap-2 mt-3">
                                <button class="btn btn-secondary flex-fill" onclick="voltarPasso()">Voltar</button>
                                <button class="btn btn-primary flex-fill" onclick="submitOrder()">Confirmar Pedido</button>
                            </div>
                        </div>
                        
                        <div id="checkoutStep7" class="checkout-step" style="display: none;">
                            <!-- PIX Payment -->
                            <div id="pixPaymentContainer" style="display: none;">
                                <h5 class="mb-3">Pagamento via PIX</h5>
                                <div class="text-center mb-3">
                                    <p class="mb-2">Escaneie o QR Code ou copie o código PIX</p>
                                    <div id="pixQrCodeContainer" class="mb-3">
                                        <img id="pixQrCodeImage" src="" alt="QR Code PIX" style="max-width: 300px; border: 1px solid #ddd; border-radius: 8px; padding: 10px; background: white;">
                                    </div>
                                    <div class="input-group mb-3">
                                        <input type="text" class="form-control" id="pixCopyPaste" readonly>
                                        <button class="btn btn-primary" onclick="copiarPix()">
                                            <i class="fas fa-copy"></i> Copiar
                                        </button>
                                    </div>
                                    <div class="alert alert-info">
                                        <i class="fas fa-info-circle"></i> Aguardando confirmação do pagamento...
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Credit Card Payment -->
                            <div id="creditCardPaymentContainer" style="display: none;">
                                <h5 class="mb-3">Pagamento via Cartão de Crédito</h5>
                                <div class="alert alert-info mb-4">
                                    <i class="fas fa-info-circle"></i> Você será redirecionado para a página segura do Asaas para finalizar o pagamento com cartão de crédito.
                                </div>
                                <div class="text-center mt-4 mb-3">
                                    <button id="btnIrParaPagamento" class="btn btn-primary btn-lg" onclick="abrirPagamentoCartao()" style="min-width: 280px; padding: 15px 30px; font-size: 1.1rem;">
                                        <i class="fas fa-credit-card"></i> Ir para Pagamento
                                    </button>
                                </div>
                                <div class="text-center">
                                    <small class="text-muted d-block mb-2">
                                        <i class="fas fa-shield-alt"></i> Página segura do Asaas
                                    </small>
                                    <small class="text-muted">
                                        Após o pagamento, seu pedido será confirmado automaticamente
                                    </small>
                                </div>
                            </div>
                            
                            <div class="text-center mt-3">
                                <button class="btn btn-secondary" onclick="voltarParaResumo()">Voltar</button>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            
            // Remove existing modal
            const existingModal = document.getElementById('checkoutModal');
            if (existingModal) existingModal.remove();
            
            // Add modal to body
            document.body.insertAdjacentHTML('beforeend', modalHtml);
            
            // Setup CPF listener when modal is created
            setTimeout(() => {
                setupCpfFieldListener();
                // Verificar imediatamente se CPF já está preenchido
                verificarEesconderMensagemCpf();
                // Verificar novamente após um pequeno delay para garantir
                setTimeout(() => {
                    verificarEesconderMensagemCpf();
                }, 200);
            }, 100);
            
            // Show first step
            currentCheckoutStep = 1;
            mostrarPasso(1);
        }
        
        let currentCheckoutStep = 1;
        let clienteData = null;
        let clienteEnderecos = [];
        let deliveryFee = 0;
        let paymentMethod = 'on_delivery';
        let onlinePaymentMethod = 'PIX'; // PIX or CREDIT_CARD
        let formaPagamentoDetalhada = '';
        let trocoPara = null;
        let checkoutCompleted = false; // Flag para indicar se o checkout foi completado
        
        function mostrarPasso(step) {
            // Hide all steps
            for (let i = 1; i <= 7; i++) {
                const stepEl = document.getElementById('checkoutStep' + i);
                if (stepEl) stepEl.style.display = 'none';
            }
            // Also hide step 4b
            const step4b = document.getElementById('checkoutStep4b');
            if (step4b) {
                step4b.style.display = 'none';
            }
            
            // Show current step
            const currentStepEl = document.getElementById('checkoutStep' + step);
            if (currentStepEl) {
                currentStepEl.style.display = 'block';
                currentCheckoutStep = step;
                
                // Mapear nomes das etapas
                const stepNames = {
                    1: 'Telefone',
                    2: 'Dados do Cliente',
                    3: 'Endereço de Entrega',
                    4: 'Forma de Pagamento',
                    '4b': 'Método de Pagamento Online',
                    5: 'Forma de Pagamento na Entrega',
                    6: 'Resumo do Pedido',
                    7: 'Finalizar Pagamento'
                };
                
                const stepName = stepNames[step] || `Etapa ${step}`;
                const stepNumber = (step === '4b') ? 4.5 : parseFloat(step);
                
                // Calcular valor total do carrinho
                const totalValue = cart.reduce((sum, item) => {
                    return sum + (parseFloat(item.preco_normal || 0) * (item.quantity || 1));
                }, 0);
                
                // Disparar evento de progresso do checkout
                trackPixelEvent('CheckoutProgress', {
                    checkout_step: step.toString(),
                    step_name: stepName,
                    step_number: stepNumber,
                    value: totalValue
                });
                
                // Verificar CPF quando os campos de dados do cliente são exibidos (no step 1)
                if (step === 1) {
                    // Setup CPF listener quando os campos aparecem
                    const customerDataFields = document.getElementById('customerDataFields');
                    if (customerDataFields && customerDataFields.style.display !== 'none') {
                        setupCpfFieldListener();
                        
                        // Verificar se CPF já está preenchido e esconder mensagem
                        setTimeout(() => {
                            verificarEesconderMensagemCpf();
                        }, 50);
                        setTimeout(() => {
                            verificarEesconderMensagemCpf();
                        }, 200);
                        setTimeout(() => {
                            verificarEesconderMensagemCpf();
                        }, 500);
                    }
                }
                
                // Show address section if step 3 and delivery type
                if (step === 3) {
                    // Get delivery type from cart items section (inside cartItems)
                    const deliveryTypeSelect = document.getElementById('deliveryTypeSelect');
                    const deliveryType = deliveryTypeSelect ? deliveryTypeSelect.value : 'delivery'; // Default to delivery if not found
                    
                    console.log('Step 3 - Delivery type:', deliveryType, 'Endereços:', clienteEnderecos?.length || 0);
                    
                    // If pickup, skip this step and go to payment
                    if (deliveryType === 'pickup') {
                        console.log('Pickup selecionado, pulando passo 3');
                        mostrarPasso(4);
                        return;
                    }
                    
                    if (deliveryType === 'delivery') {
                        // Always show address selection/entry for delivery
                        // Show saved addresses if available
                        if (clienteEnderecos && clienteEnderecos.length > 0) {
                            console.log('Mostrando endereços existentes');
                            const enderecosExistentesEl = document.getElementById('enderecosExistentes');
                            const enderecoSectionEl = document.getElementById('enderecoSection');
                            if (enderecosExistentesEl) enderecosExistentesEl.style.display = 'block';
                            if (enderecoSectionEl) enderecoSectionEl.style.display = 'none';
                            carregarEnderecosExistentes();
                        } else {
                            // No saved addresses - show form to add new one
                            console.log('Mostrando formulário de novo endereço');
                            const enderecosExistentesEl = document.getElementById('enderecosExistentes');
                            const enderecoSectionEl = document.getElementById('enderecoSection');
                            if (enderecosExistentesEl) enderecosExistentesEl.style.display = 'none';
                            if (enderecoSectionEl) enderecoSectionEl.style.display = 'block';
                        }
                    } else {
                        // Not delivery - hide address sections
                        console.log('Não é delivery, escondendo seções de endereço');
                        const enderecosExistentesEl = document.getElementById('enderecosExistentes');
                        const enderecoSectionEl = document.getElementById('enderecoSection');
                        if (enderecosExistentesEl) enderecosExistentesEl.style.display = 'none';
                        if (enderecoSectionEl) enderecoSectionEl.style.display = 'none';
                    }
                }
            } else if (step === '4b') {
                // Show step 4b (online payment method selection)
                if (step4b) {
                    step4b.style.display = 'block';
                    currentCheckoutStep = '4b';
                }
            }
        }
        
        async function proximoPasso(fromStep) {
            if (fromStep === 1) {
                // Validar se telefone foi buscado
                const customerDataFields = document.getElementById('customerDataFields');
                if (!customerDataFields || customerDataFields.style.display === 'none') {
                    showToast('Por favor, busque o cliente pelo telefone primeiro', 'info');
                    return;
                }
                
                // Validar dados do cliente
                const name = document.getElementById('customerName').value.trim();
                const cpf = (document.getElementById('customerCpf')?.value || '').trim();
                const errorDiv = document.getElementById('checkoutError');
                const cpfRequiredMsg = document.getElementById('cpfRequiredMsg');
                
                if (errorDiv) errorDiv.style.display = 'none';
                if (cpfRequiredMsg) cpfRequiredMsg.style.display = 'none';
                
                if (!name) {
                    if (errorDiv) {
                        errorDiv.textContent = 'Por favor, informe o nome';
                        errorDiv.style.display = 'block';
                    }
                    return;
                }
                
                // CPF is now optional - remove validation requirement
                // Just hide/show message based on field state
                if (cpf && cpf.trim()) {
                    if (cpfRequiredMsg) cpfRequiredMsg.style.display = 'none';
                    document.getElementById('customerCpf')?.classList.remove('is-invalid');
                } else {
                    document.getElementById('customerCpf')?.classList.remove('is-invalid');
                }
                
                // Check delivery type - if pickup, skip step 3 (address) and go to step 4 (payment)
                const deliveryType = document.getElementById('deliveryTypeSelect').value;
                if (deliveryType === 'pickup') {
                    mostrarPasso(4);
                    return;
                } else {
                    // Go to address step
                    mostrarPasso(3);
                    return;
                }
            } else if (fromStep === 2) {
                // Este passo não é mais usado, mas mantido para compatibilidade
                const deliveryType = document.getElementById('deliveryTypeSelect').value;
                if (deliveryType === 'pickup') {
                    mostrarPasso(4);
                    return;
                } else {
                    mostrarPasso(3);
                    return;
                }
            } else if (fromStep === 3) {
                const deliveryType = document.getElementById('deliveryTypeSelect').value;
                if (deliveryType === 'delivery') {
                    // Check if address was selected from saved addresses
                    const enderecoSelecionado = document.getElementById('enderecoSelecionado').value;
                    const enderecoSectionVisible = document.getElementById('enderecoSection').style.display === 'block';
                    
                    if (enderecoSelecionado === '' && enderecoSectionVisible) {
                        // New address form is visible - user must click "Adicionar Endereço" first
                        showToast('Por favor, clique em "Adicionar Endereço" para salvar o endereço antes de continuar.', 'info');
                        return;
                    } else if (enderecoSelecionado === '' && !enderecoSectionVisible) {
                        // No address selected and form not visible (shouldn't happen, but check anyway)
                        showToast('Por favor, selecione ou cadastre um endereço de entrega', 'info');
                        return;
                    }
                }
            }
            
            if (fromStep === 4) {
                // Check delivery type and payment method
                const deliveryType = document.getElementById('deliveryTypeSelect').value;
                const selectedPayment = document.querySelector('input[name="paymentMethod"]:checked');
                
                // If online payment selected, show step 4b to choose PIX or Card
                if (selectedPayment && selectedPayment.value === 'online') {
                    mostrarPasso('4b');
                    return;
                }
                
                // Only show step 5 (payment details) if payment is on_delivery AND delivery type is delivery (not pickup)
                if (selectedPayment && selectedPayment.value === 'on_delivery' && deliveryType === 'delivery') {
                    mostrarPasso(5);
                } else {
                    // For pickup, go directly to summary
                    mostrarPasso(6);
                    updateOrderSummary();
                }
                return;
            }
            
            if (fromStep === '4b') {
                // After choosing online payment method (PIX or Card), generate invoice directly
                // Skip summary step and go directly to submit order
                // CPF is now optional - will try to create payment without it
                await submitOrder();
                return;
            }
            
            if (fromStep === 5) {
                // Validate payment details before proceeding
                const formaPagamento = document.getElementById('formaPagamentoDetalhada').value;
                if (!formaPagamento) {
                    showToast('Por favor, selecione a forma de pagamento', 'info');
                    return;
                }
                
                if (formaPagamento === 'Dinheiro') {
                    if (precisaTroco === null) {
                        showToast('Por favor, informe se você precisa de troco', 'info');
                        return;
                    }
                    if (precisaTroco) {
                        const troco = parseFloat(document.getElementById('trocoPara').value);
                        const totalAtual = totalPedidoAtual();
                        if (!troco || troco <= 0) {
                            showToast('Por favor, informe para quanto você precisa de troco', 'info');
                            return;
                        }
                        if (troco <= totalAtual) {
                            showToast('O valor precisa ser maior que o total do pedido (R$ ' + totalAtual.toFixed(2).replace('.', ',') + ')', 'info');
                            return;
                        }
                        trocoPara = troco;
                    } else {
                        trocoPara = null;
                    }
                } else {
                    trocoPara = null;
                }
                
                formaPagamentoDetalhada = formaPagamento;
                mostrarPasso(6);
                updateOrderSummary();
                return;
            }
            
            mostrarPasso(fromStep + 1);
        }
        
        let precisaTroco = null;

        function totalPedidoAtual() {
            const subtotal = cart.reduce((sum, item) => sum + (parseFloat(item.preco_normal || 0) * item.quantity), 0);
            const deliveryType = document.getElementById('deliveryTypeSelect').value;
            return subtotal + (deliveryType === 'delivery' ? deliveryFee : 0);
        }

        function resetTrocoUI() {
            precisaTroco = null;
            const input = document.getElementById('trocoPara');
            if (input) input.value = '';
            const box = document.getElementById('trocoValorBox');
            if (box) box.style.display = 'none';
            ['trocoNao', 'trocoSim'].forEach(id => {
                const b = document.getElementById(id);
                if (b) b.className = 'btn btn-outline-secondary flex-fill';
            });
        }

        function escolherTroco(sim) {
            precisaTroco = sim;
            document.getElementById('trocoNao').className = 'btn flex-fill ' + (sim ? 'btn-outline-secondary' : 'btn-primary');
            document.getElementById('trocoSim').className = 'btn flex-fill ' + (sim ? 'btn-primary' : 'btn-outline-secondary');
            const box = document.getElementById('trocoValorBox');
            const input = document.getElementById('trocoPara');
            if (!sim) {
                box.style.display = 'none';
                input.value = '';
                return;
            }
            box.style.display = 'block';
            const total = totalPedidoAtual();
            document.getElementById('trocoDica').textContent = 'Total do pedido: R$ ' + total.toFixed(2).replace('.', ',') + '. Informe a nota com a qual você vai pagar.';
            const sug = document.getElementById('trocoSugestoes');
            sug.innerHTML = '';
            [10, 20, 50, 100, 200].filter(n => n > total).slice(0, 3).forEach(n => {
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'btn btn-sm btn-outline-secondary rounded-pill';
                chip.textContent = 'R$ ' + n;
                chip.addEventListener('click', () => { input.value = n; });
                sug.appendChild(chip);
            });
            if (!input.value) input.focus();
        }

        function toggleTrocoField() {
            const formaPagamento = document.getElementById('formaPagamentoDetalhada').value;
            const trocoField = document.getElementById('trocoField');
            if (formaPagamento === 'Dinheiro') {
                trocoField.style.display = 'block';
            } else {
                trocoField.style.display = 'none';
                resetTrocoUI();
            }
        }
        
        function voltarPasso() {
            if (currentCheckoutStep > 1) {
                // If going back from step 7 (payment), go to step 6 (summary)
                if (currentCheckoutStep === 7) {
                    mostrarPasso(6);
                    updateOrderSummary();
                    return;
                }
                
                // If going back from step 6 to step 5, or from step 5 to step 4, handle navigation
                if (currentCheckoutStep === 6) {
                    // Going back from summary - determine which step to go to
                    const deliveryType = document.getElementById('deliveryTypeSelect').value;
                    const selectedPayment = document.querySelector('input[name="paymentMethod"]:checked');
                    if (selectedPayment && selectedPayment.value === 'on_delivery' && deliveryType === 'delivery') {
                        // Go back to step 5 (payment details) - preserve values
                        mostrarPasso(5);
                        // Restore values if they exist
                        if (formaPagamentoDetalhada) {
                            const formaPagamentoSelect = document.getElementById('formaPagamentoDetalhada');
                            if (formaPagamentoSelect) formaPagamentoSelect.value = formaPagamentoDetalhada;
                            toggleTrocoField();
                            if (formaPagamentoDetalhada === 'Dinheiro' && precisaTroco !== null) {
                                escolherTroco(precisaTroco);
                                const trocoInput = document.getElementById('trocoPara');
                                if (precisaTroco && trocoPara && trocoInput) trocoInput.value = trocoPara;
                            }
                        }
                    } else {
                        // Go back to step 4 (payment method selection)
                        mostrarPasso(4);
                    }
                } else if (currentCheckoutStep === 5) {
                    // Going back from payment details - clear values and go to step 4
                    formaPagamentoDetalhada = '';
                    trocoPara = null;
                    const formaPagamentoSelect = document.getElementById('formaPagamentoDetalhada');
                    if (formaPagamentoSelect) formaPagamentoSelect.value = '';
                    resetTrocoUI();
                    const trocoField = document.getElementById('trocoField');
                    if (trocoField) trocoField.style.display = 'none';
                    mostrarPasso(4);
                } else if (currentCheckoutStep === 4) {
                    // Going back from step 4 - check if should go to step 3 (address) or step 1 (customer data)
                    const deliveryType = document.getElementById('deliveryTypeSelect').value;
                    if (deliveryType === 'delivery') {
                        // Go back to step 3 (address)
                        mostrarPasso(3);
                    } else {
                        // Go back to step 1 (customer data) since pickup skips address
                        mostrarPasso(1);
                    }
                } else if (currentCheckoutStep === 3) {
                    // Going back from step 3 (address) - go to step 1 (customer data)
                    mostrarPasso(1);
                } else {
                    // Normal back navigation
                    mostrarPasso(currentCheckoutStep - 1);
                }
            }
        }
        
        function closeCheckoutModal() {
            // Verificar se o checkout foi realmente abandonado (não foi completado)
            // Se chegou até aqui sem completar, é um abandono
            if (!checkoutCompleted && currentCheckoutStep > 0 && currentCheckoutStep < 7) {
                // Mapear nomes das etapas
                const stepNames = {
                    1: 'Telefone',
                    2: 'Dados do Cliente',
                    3: 'Endereço de Entrega',
                    4: 'Forma de Pagamento',
                    '4b': 'Método de Pagamento Online',
                    5: 'Forma de Pagamento na Entrega',
                    6: 'Resumo do Pedido',
                    7: 'Finalizar Pagamento'
                };
                
                const stepName = stepNames[currentCheckoutStep] || `Etapa ${currentCheckoutStep}`;
                const stepNumber = (currentCheckoutStep === '4b') ? 4.5 : parseFloat(currentCheckoutStep);
                
                // Calcular valor total do carrinho
                const totalValue = cart.reduce((sum, item) => {
                    return sum + (parseFloat(item.preco_normal || 0) * (item.quantity || 1));
                }, 0);
                
                const totalItems = cart.reduce((sum, item) => sum + (item.quantity || 1), 0);
                
                // Preparar itens para o evento
                const items = cart.map(item => ({
                    item_id: item.id.toString(),
                    item_name: item.nome,
                    price: parseFloat(item.preco_normal || 0),
                    quantity: item.quantity || 1
                }));
                
                // Disparar evento de checkout abandonado
                trackPixelEvent('CheckoutAbandoned', {
                    abandoned_step: currentCheckoutStep.toString(),
                    step_name: stepName,
                    step_number: stepNumber,
                    value: totalValue,
                    num_items: totalItems,
                    items: items
                });
            }
            
            const modal = document.getElementById('checkoutModal');
            if (modal) modal.remove();
            currentCheckoutStep = 1;
            clienteData = null;
            checkoutCompleted = false; // Resetar flag para próximo checkout
            
            // Reset customer data fields visibility for next checkout
            const customerDataFields = document.getElementById('customerDataFields');
            if (customerDataFields) {
                customerDataFields.style.display = 'none';
            }
        }
        
        async function buscarClienteSilencioso() {
            const telefone = document.getElementById('customerPhone').value.trim();
            if (telefone.length < 14) return;
            
            try {
                const url = new URL('mvc/ajax/clientes_cardapio_online.php', window.location.origin);
                url.searchParams.set('action', 'buscar_cliente_cardapio');
                url.searchParams.set('tenant_id', <?php echo $tenantId; ?>);
                url.searchParams.set('telefone', telefone);
                
                const response = await fetch(url.toString());
                const data = await response.json();
                
                if (data.success && data.cliente) {
                    clienteData = data.cliente;
                    clienteEnderecos = data.enderecos || [];
                    
                    const foiCriadoAgora = data.cliente.nome === 'Cliente' || data.cliente.nome === null || !data.cliente.nome || data.message === 'Cliente criado automaticamente. Preencha seus dados abaixo.';
                    
                    if (!foiCriadoAgora) {
                        document.getElementById('customerName').value = data.cliente.nome || '';
                        { const _em = document.getElementById('customerEmail'); if (_em) _em.value = data.cliente.email || ''; }
                        if (document.getElementById('customerCpf')) document.getElementById('customerCpf').value = data.cliente.cpf || '';
                        
                        const resultDiv = document.getElementById('clienteSearchResult');
                        resultDiv.style.display = 'block';
                        resultDiv.className = 'alert alert-success';
                        resultDiv.innerHTML = '✅ Bem-vindo de volta: ' + (data.cliente.nome || '');
                        
                        setTimeout(() => verificarEesconderMensagemCpf(), 100);
                    }
                }
            } catch (e) {
                console.error('Busca silenciosa falhou', e);
            }
        }

        function mascaraTelefone(input) {
            let valor = input.value.replace(/\D/g, '');
            if (valor.length > 11) valor = valor.slice(0, 11);
            if (valor.length > 2) valor = `(${valor.substring(0, 2)}) ${valor.substring(2)}`;
            if (valor.length > 10) valor = `${valor.substring(0, 10)}-${valor.substring(10)}`;
            input.value = valor;
        }

        const BAIRROS_ENTREGA = <?php echo json_encode(array_map(function($b) { return ['bairro' => $b['bairro'], 'taxa' => (float)$b['taxa']]; }, $bairrosEntrega), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const FILIAL_WHATS = <?php echo json_encode(preg_replace('/\D/', '', $filial['telefone'] ?? '')); ?>;

        function normalizarTexto(s) {
            return (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
        }

        function montarLinkBairroWhats() {
            const link = document.getElementById('bairroForaWhats');
            const semTel = document.getElementById('bairroForaSemTel');
            if (!link || !semTel) return;
            const bairro = (document.getElementById('bairroBusca')?.value || '').trim();
            const endereco = (document.getElementById('deliveryAddress')?.value || '').trim();
            let msg = 'Olá! Gostaria de fazer um pedido para entrega, mas meu bairro não está na lista de entregas.';
            if (bairro) msg += '\nBairro: ' + bairro;
            if (endereco) msg += '\nEndereço: ' + endereco;
            let fone = FILIAL_WHATS || '';
            if (fone.length >= 10 && fone.length <= 11) fone = '55' + fone;
            if (fone.length >= 12) {
                link.href = 'https://wa.me/' + fone + '?text=' + encodeURIComponent(msg);
                link.style.display = 'block';
                semTel.style.display = 'none';
            } else {
                link.style.display = 'none';
                semTel.style.display = 'block';
            }
        }

        function mostrarBairroFora(texto, nenhumResultado) {
            const box = document.getElementById('bairroForaBox');
            const titulo = document.getElementById('bairroForaTitulo');
            if (!box || !titulo) return;
            titulo.textContent = nenhumResultado && texto
                ? 'Nenhum bairro encontrado para "' + texto + '".'
                : 'Não encontramos seu bairro na lista.';
            box.style.display = 'block';
            montarLinkBairroWhats();
        }

        function bairroEhSelect() {
            const sel = document.getElementById('deliveryNeighborhood');
            return !!sel && sel.tagName === 'SELECT';
        }

        function abrirBairroLista() {
            if (!bairroEhSelect()) return;
            const picker = document.getElementById('bairroPicker');
            const busca = document.getElementById('bairroBusca');
            const sel = document.getElementById('deliveryNeighborhood');
            picker.classList.add('aberto');
            // com um bairro já escolhido, mostra a lista completa e deixa o texto selecionado para trocar fácil
            const q = (sel.value && sel.value !== '__fora__' && busca.value === sel.value) ? '' : busca.value;
            renderBairroLista(q);
            if (sel.value && busca.value === sel.value) busca.select();
            setTimeout(() => picker.scrollIntoView({ behavior: 'smooth', block: 'nearest' }), 80);
        }

        function fecharBairroLista() {
            document.getElementById('bairroPicker')?.classList.remove('aberto');
        }

        function renderBairroLista(q) {
            const lista = document.getElementById('bairroLista');
            const sel = document.getElementById('deliveryNeighborhood');
            if (!lista || !sel) return;
            const termo = normalizarTexto((q || '').trim());
            const itens = termo ? BAIRROS_ENTREGA.filter(b => normalizarTexto(b.bairro).includes(termo)) : BAIRROS_ENTREGA;

            lista.innerHTML = '';
            itens.forEach(b => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'bp-item' + (sel.value === b.bairro ? ' sel' : '');
                btn.setAttribute('role', 'option');
                const nome = document.createElement('span');
                nome.textContent = b.bairro;
                const taxa = document.createElement('span');
                taxa.className = 'bp-taxa';
                taxa.textContent = 'R$ ' + b.taxa.toFixed(2).replace('.', ',');
                btn.appendChild(nome);
                btn.appendChild(taxa);
                btn.addEventListener('click', () => selecionarBairro(b.bairro));
                lista.appendChild(btn);
            });
            if (termo && itens.length === 0) {
                const vazio = document.createElement('div');
                vazio.className = 'bp-vazio';
                vazio.textContent = 'Nenhum bairro encontrado para "' + (q || '').trim() + '".';
                lista.appendChild(vazio);
            }
            const fora = document.createElement('button');
            fora.type = 'button';
            fora.className = 'bp-item bp-fora';
            fora.setAttribute('role', 'option');
            fora.innerHTML = '<span><i class="fas fa-map-marker-alt"></i> Meu bairro não está na lista</span>';
            fora.addEventListener('click', selecionarBairroFora);
            lista.appendChild(fora);
        }

        function filtrarBairros(q) {
            if (!bairroEhSelect()) return;
            const sel = document.getElementById('deliveryNeighborhood');
            // editar o texto desfaz a escolha anterior (e zera a taxa)
            if (sel.value && sel.value !== q) {
                sel.value = '';
                onBairroChange();
            }
            document.getElementById('bairroPicker').classList.add('aberto');
            renderBairroLista(q);
        }

        function selecionarBairro(nome) {
            const sel = document.getElementById('deliveryNeighborhood');
            sel.value = nome;
            document.getElementById('bairroBusca').value = nome;
            fecharBairroLista();
            document.getElementById('bairroBusca').blur();
            onBairroChange();
        }

        function selecionarBairroFora() {
            const sel = document.getElementById('deliveryNeighborhood');
            sel.value = '__fora__';
            fecharBairroLista();
            document.getElementById('bairroBusca').blur();
            onBairroChange();
        }

        function onBairroChange() {
            const select = document.getElementById('deliveryNeighborhood');
            if (!select) return;
            if (select.value === '__fora__') {
                deliveryFee = 0;
                atualizarTaxaEntregaInfo();
                mostrarBairroFora((document.getElementById('bairroBusca')?.value || '').trim(), false);
                return;
            }
            const box = document.getElementById('bairroForaBox');
            if (box) box.style.display = 'none';
            if (select.value) {
                atualizarTaxaEntregaSelectLocal();
            } else {
                deliveryFee = 0;
                atualizarTaxaEntregaInfo();
            }
        }

        function resetBairroUI() {
            const busca = document.getElementById('bairroBusca');
            const sel = document.getElementById('deliveryNeighborhood');
            if (busca) busca.value = '';
            if (sel && sel.tagName === 'SELECT') sel.value = '';
            fecharBairroLista();
            const box = document.getElementById('bairroForaBox');
            if (box) box.style.display = 'none';
        }

        document.addEventListener('click', function (e) {
            const picker = document.getElementById('bairroPicker');
            if (picker && !picker.contains(e.target)) fecharBairroLista();
        });

        function atualizarTaxaEntregaSelectLocal() {
            const select = document.getElementById('deliveryNeighborhood');
            if (select && select.value) {
                const taxaStr = select.options[select.selectedIndex].getAttribute('data-taxa');
                if (taxaStr) {
                    deliveryFee = parseFloat(taxaStr);
                    atualizarTaxaEntregaInfo();
                    if (currentCheckoutStep === 5) updateOrderSummary();
                    
                    const textoDiv = document.getElementById('taxaEntregaTexto');
                    const infoDiv = document.getElementById('taxaEntregaInfo');
                    if (textoDiv && infoDiv) {
                        textoDiv.innerHTML = `<i class="fas fa-check-circle"></i> Taxa de entrega para ${select.value}: R$ ${deliveryFee.toFixed(2).replace('.', ',')}`;
                        infoDiv.style.display = 'block';
                        infoDiv.className = 'alert alert-success mt-2 mb-3';
                    }
                }
            }
        }

        async function buscarCliente() {
            const telefone = document.getElementById('customerPhone').value.trim();
            if (!telefone) {
                showToast('Por favor, informe o telefone', 'info');
                return;
            }
            
            const resultDiv = document.getElementById('clienteSearchResult');
            resultDiv.style.display = 'block';
            resultDiv.className = 'alert alert-info';
            resultDiv.textContent = 'Buscando cliente...';
            
            try {
                const url = new URL('mvc/ajax/clientes_cardapio_online.php', window.location.origin);
                url.searchParams.set('action', 'buscar_cliente_cardapio');
                url.searchParams.set('tenant_id', <?php echo $tenantId; ?>);
                url.searchParams.set('telefone', telefone);
                
                const response = await fetch(url.toString());
                const data = await response.json();
                
                if (data.success && data.cliente) {
                    // Cliente encontrado ou criado automaticamente
                    clienteData = data.cliente;
                    clienteEnderecos = data.enderecos || [];
                    
                    // Mostrar campos de dados do cliente
                    const customerDataFields = document.getElementById('customerDataFields');
                    if (customerDataFields) {
                        customerDataFields.style.display = 'block';
                    }
                    
                    // Verificar se cliente foi criado automaticamente (nome = 'Cliente') ou já existia
                    const foiCriadoAgora = data.cliente.nome === 'Cliente' || data.cliente.nome === null || !data.cliente.nome || data.message === 'Cliente criado automaticamente. Preencha seus dados abaixo.';
                    
                    // Preencher campos com dados do cliente (se existirem e não forem temporários)
                    if (foiCriadoAgora) {
                        // Cliente foi criado automaticamente - deixar campos vazios para o usuário preencher
                        document.getElementById('customerName').value = '';
                        { const _em = document.getElementById('customerEmail'); if (_em) _em.value = ''; }
                        const cpfField = document.getElementById('customerCpf');
                        if (cpfField) {
                            cpfField.value = '';
                        }
                        
                        resultDiv.className = 'alert alert-info';
                        resultDiv.innerHTML = 'ℹ️ Cliente criado automaticamente. Preencha seus dados abaixo para continuar com o pedido.';
                    } else {
                        // Cliente já existia - preencher campos com dados existentes
                        document.getElementById('customerName').value = data.cliente.nome || '';
                        { const _em = document.getElementById('customerEmail'); if (_em) _em.value = data.cliente.email || ''; }
                        const cpfField = document.getElementById('customerCpf');
                        if (cpfField) {
                            cpfField.value = data.cliente.cpf || '';
                        }
                        
                        resultDiv.className = 'alert alert-success';
                        resultDiv.innerHTML = '✅ Cliente encontrado: ' + (data.cliente.nome || 'Cliente cadastrado');
                    }
                    
                    // Esconder mensagem de CPF obrigatório se o CPF estiver preenchido
                    // Usar setTimeout para garantir que o valor foi definido antes de verificar
                    setTimeout(() => {
                        verificarEesconderMensagemCpf();
                    }, 100);
                    
                    // Configurar atualização automática quando nome/email/cpf forem preenchidos
                    setupCustomerDataUpdate();
                } else {
                    // Erro ao processar (não deveria acontecer agora, mas mantido como fallback)
                    clienteData = null;
                    clienteEnderecos = [];
                    resultDiv.className = 'alert alert-danger';
                    resultDiv.innerHTML = '❌ Erro ao processar cliente. Tente novamente.';
                    console.error('Erro ao buscar/criar cliente:', data);
                }
            } catch (error) {
                console.error('Erro ao buscar cliente:', error);
                resultDiv.className = 'alert alert-danger';
                resultDiv.textContent = 'Erro ao buscar cliente. Tente novamente.';
            }
        }
        
        // Função auxiliar para verificar e esconder mensagem de CPF se estiver preenchido
        function verificarEesconderMensagemCpf() {
            const cpfField = document.getElementById('customerCpf');
            const cpfRequiredMsg = document.getElementById('cpfRequiredMsg');
            if (cpfField && cpfRequiredMsg) {
                const cpfValue = cpfField.value.trim();
                if (cpfValue) {
                    cpfRequiredMsg.style.display = 'none';
                    cpfField.classList.remove('is-invalid');
                    return true; // CPF está preenchido
                }
            }
            return false; // CPF não está preenchido
        }
        
        // Setup CPF field listener to hide message when CPF is filled
        function setupCpfFieldListener() {
            const cpfField = document.getElementById('customerCpf');
            if (cpfField) {
                // Remove existing listener if any
                const existingHandler = cpfField._cpfHandler;
                if (existingHandler) {
                    cpfField.removeEventListener('input', existingHandler);
                }
                
                // Create new handler
                const cpfHandler = function() {
                    verificarEesconderMensagemCpf();
                };
                
                // Store handler reference and add listener
                cpfField._cpfHandler = cpfHandler;
                cpfField.addEventListener('input', cpfHandler);
                
                // Verificar imediatamente se já está preenchido
                verificarEesconderMensagemCpf();
            }
        }
        
        // Setup automatic customer data update when fields change
        function setupCustomerDataUpdate() {
            // Remove existing listeners
            const nameField = document.getElementById('customerName');
            const emailField = document.getElementById('customerEmail');
            const cpfField = document.getElementById('customerCpf');
            
            // Debounce function
            let updateTimeout;
            const debouncedUpdate = () => {
                clearTimeout(updateTimeout);
                updateTimeout = setTimeout(() => {
                    atualizarDadosCliente();
                }, 1000); // Wait 1 second after user stops typing
            };
            
            // Add event listeners
            if (nameField) {
                nameField.removeEventListener('input', debouncedUpdate);
                nameField.addEventListener('input', debouncedUpdate);
            }
            if (emailField) {
                emailField.removeEventListener('input', debouncedUpdate);
                emailField.addEventListener('input', debouncedUpdate);
            }
            if (cpfField) {
                cpfField.removeEventListener('input', debouncedUpdate);
                cpfField.addEventListener('input', debouncedUpdate);
            }
            
            // Setup CPF listener separately
            setupCpfFieldListener();
        }
        
        // Update customer data automatically
        async function atualizarDadosCliente() {
            if (!clienteData || !clienteData.id) {
                console.log('atualizarDadosCliente: Cliente não encontrado');
                return; // No customer to update
            }
            
            const nome = document.getElementById('customerName').value.trim();
            const email = (document.getElementById('customerEmail')?.value || '').trim();
            const cpf = (document.getElementById('customerCpf')?.value || '').trim();
            
            // Don't update if name is empty (exceto se o nome inicial for 'Cliente')
            const nomeAtual = clienteData.nome || '';
            const nomeAtualNormalizado = nomeAtual.trim();
            
            if (!nome && nomeAtualNormalizado !== 'Cliente' && nomeAtualNormalizado !== '') {
                console.log('atualizarDadosCliente: Nome vazio, não atualizando');
                return;
            }
            
            // Verificar se houve mudanças
            // Considerar mudança se o nome atual é 'Cliente' e o novo nome não está vazio
            const nomeMudou = (nomeAtualNormalizado === 'Cliente' && nome && nome !== 'Cliente') ||
                             (nomeAtualNormalizado !== 'Cliente' && nome !== nomeAtualNormalizado && nome !== '');
            
            const emailMudou = email !== (clienteData.email || '');
            const cpfMudou = cpf !== (clienteData.cpf || '');
            
            const hasChanges = nomeMudou || emailMudou || cpfMudou;
            
            if (!hasChanges) {
                console.log('atualizarDadosCliente: Nenhuma mudança detectada', {
                    nome: nome,
                    nomeAtual: nomeAtualNormalizado,
                    nomeMudou: nomeMudou,
                    emailMudou: emailMudou,
                    cpfMudou: cpfMudou
                });
                return;
            }
            
            console.log('atualizarDadosCliente: Atualizando dados do cliente', { nome, email, cpf });
            
            try {
                const formData = new FormData();
                formData.append('action', 'atualizar_dados');
                formData.append('cliente_id', clienteData.id);
                formData.append('tenant_id', <?php echo $tenantId; ?>);
                formData.append('nome', nome);
                formData.append('email', email); // Can be empty
                formData.append('cpf', cpf);
                
                const response = await fetch('mvc/ajax/clientes_cardapio_online.php', {
                    method: 'POST',
                    body: formData
                });
                
                if (response.ok) {
                    const data = await response.json();
                    if (data.success && data.cliente) {
                        clienteData = data.cliente;
                        console.log('Dados do cliente atualizados:', clienteData);
                    } else {
                        console.error('Erro ao atualizar dados:', data.message);
                    }
                } else {
                    const errorText = await response.text();
                    console.error('Erro HTTP ao atualizar dados:', response.status, errorText);
                }
            } catch (error) {
                console.error('Erro ao atualizar dados do cliente:', error);
                // Don't show error to user, just log it
            }
        }
        
        function selectPayment(method) {
            paymentMethod = method;
            document.getElementById('payment' + (method === 'online' ? 'Online' : method === 'golpay' ? 'GolPay' : 'OnDelivery')).checked = true;
            const golpayButtons = document.getElementById('golpayPaymentButtons');
            if (golpayButtons) golpayButtons.style.display = (method === 'golpay') ? 'block' : 'none';
            
            // Mostrar/esconder botões de pagamento online
            const onlineButtons = document.getElementById('onlinePaymentButtons');
            if (onlineButtons) {
                onlineButtons.style.display = (method === 'online') ? 'block' : 'none';
                if (method === 'online') {
                    if (typeof checkOnlinePaymentFields === 'function') {
                        checkOnlinePaymentFields();
                    }
                }
            }
            
            // Esconder/mostrar botão Continuar
            const btnContinuar = document.getElementById('btnContinuarStep4');
            if (btnContinuar) {
                btnContinuar.style.display = (method === 'online' || method === 'golpay') ? 'none' : 'block';
            }
            
            // Sempre verificar e esconder mensagem se CPF estiver preenchido
            verificarEesconderMensagemCpf();
        }
        
        // Pagamento pelo GolPay: cria o pedido + cobrança e mostra o QR/link para o cliente pagar.
        async function finalizarPedidoGolPay() {
            paymentMethod = 'golpay';
            await submitOrder();
        }

        function mostrarPagamentoGolPay(result) {
            const g = result.golpay || {};
            const pct = g.cashback_percent ? Math.round(parseFloat(g.cashback_percent) * 1000) / 10 : null;
            const valor = result.valor_total ? 'R$ ' + Number(result.valor_total).toFixed(2).replace('.', ',') : '';
            if (result.pedido_id) { try { localStorage.setItem('last_order_id', result.pedido_id); } catch (e) {} }
            isSubmittingOrder = false;
            Swal.fire({
                title: 'Pague com o GolPay',
                html: '<p class="mb-2">' + (valor ? 'Total: <strong>' + valor + '</strong>' : '') + (pct ? ' &middot; cashback de ' + pct + '%' : '') + '</p>'
                    + '<a href="' + g.pay_url + '" target="_blank" rel="noopener" class="btn btn-success btn-lg w-100 mb-3"><i class="fas fa-bolt"></i> Abrir o GolPay e pagar</a>'
                    + (g.qr ? '<p class="small text-muted mb-1">Ou escaneie com o app GolPay em outro aparelho:</p><img src="' + g.qr + '" alt="QR Code GolPay" style="width:200px;height:200px">' : '')
                    + '<p class="small text-muted mt-2 mb-0">Esta tela confirma sozinha quando o pagamento cair.</p>',
                showConfirmButton: false,
                showCloseButton: true,
                allowOutsideClick: false
            });
            setupPaymentStatusCheck(result.pedido_id);
        }

        function selectOnlinePaymentMethod(method) {
            onlinePaymentMethod = method;
            document.getElementById('onlinePayment' + (method === 'PIX' ? 'PIX' : 'Card')).checked = true;
        }

        function checkOnlinePaymentFields() {
            const emailInput = document.getElementById('customerEmail');
            const cpfInput = document.getElementById('customerCpf');
            const btnPix = document.getElementById('btnPix');
            const btnCartao = document.getElementById('btnCartao');
            const divDados = document.getElementById('onlinePaymentData');
            const paymentTitle = document.getElementById('onlinePaymentTitle');
            
            if (!emailInput || !cpfInput) return;
            
            const hasEmail = emailInput.value && emailInput.value.trim() !== '';
            const hasCpf = cpfInput.value && cpfInput.value.trim() !== '';
            
            if (hasEmail && hasCpf) {
                // Tem os dados: esconde o form e mostra os botões
                if (divDados) divDados.style.display = 'none';
                if (paymentTitle) paymentTitle.style.display = 'block';
                if (btnPix) { btnPix.disabled = false; btnPix.style.display = 'block'; }
                if (btnCartao) { btnCartao.disabled = false; btnCartao.style.display = 'block'; }
            } else {
                // Faltam dados: mostra o form e esconde os botões
                if (divDados) divDados.style.display = 'block';
                if (paymentTitle) paymentTitle.style.display = 'none';
                if (btnPix) { btnPix.disabled = true; btnPix.style.display = 'none'; }
                if (btnCartao) { btnCartao.disabled = true; btnCartao.style.display = 'none'; }
            }
        }
        
        async function salvarNovoEnderecoCliente(enderecoData) {
            if (!clienteData || !clienteData.id) {
                console.error('Cliente não encontrado. clienteData:', clienteData);
                throw new Error('Cliente não encontrado. Por favor, preencha os dados do cliente primeiro.');
            }
            
            try {
                // Check if address already exists
                const addressExists = clienteEnderecos.some(e => {
                    const existingAddress = `${e.logradouro || ''}, ${e.numero || ''}`.trim();
                    const newAddress = enderecoData.endereco.trim();
                    return existingAddress === newAddress && 
                           (e.cidade || '').trim() === (enderecoData.cidade || '').trim();
                });
                
                if (addressExists) {
                    console.log('Endereço já existe na lista');
                    return true;
                }
                
                const formData = new FormData();
                formData.append('action', 'adicionar_endereco_cardapio');
                formData.append('cliente_id', clienteData.id);
                formData.append('tenant_id', <?php echo $tenantId; ?>);
                
                // Parse address string to extract logradouro and numero
                const addressParts = enderecoData.endereco.split(',');
                const logradouro = addressParts[0]?.trim() || enderecoData.endereco;
                const numero = addressParts[1]?.trim() || '';
                
                // Send as nested array for PHP to parse correctly
                formData.append('endereco[logradouro]', logradouro);
                formData.append('endereco[numero]', numero);
                formData.append('endereco[bairro]', enderecoData.bairro || '');
                formData.append('endereco[cidade]', enderecoData.cidade || '');
                formData.append('endereco[estado]', enderecoData.estado || '');
                formData.append('endereco[cep]', enderecoData.cep || '');
                
                console.log('Enviando endereço:', {
                    cliente_id: clienteData.id,
                    logradouro,
                    numero,
                    bairro: enderecoData.bairro,
                    cidade: enderecoData.cidade,
                    estado: enderecoData.estado,
                    cep: enderecoData.cep
                });
                
                const response = await fetch('mvc/ajax/clientes_cardapio_online.php', {
                    method: 'POST',
                    body: formData
                });
                
                if (!response.ok) {
                    const errorText = await response.text();
                    console.error('Erro HTTP ao salvar endereço:', response.status, errorText);
                    let errorMsg = `Erro HTTP: ${response.status} ${response.statusText}`;
                    try {
                        const errorData = JSON.parse(errorText);
                        errorMsg = errorData.message || errorMsg;
                    } catch (e) {
                        // Not JSON, use text as is
                    }
                    throw new Error(errorMsg);
                }
                
                const data = await response.json();
                console.log('Resposta do servidor ao salvar endereço:', data);
                
                if (data.success && data.enderecos) {
                    // Update local addresses list
                    clienteEnderecos = data.enderecos || [];
                    console.log('Endereço salvo com sucesso. Total de endereços:', clienteEnderecos.length);
                    return true;
                } else {
                    const errorMsg = data.message || 'Erro desconhecido ao salvar endereço';
                    console.error('Erro ao salvar endereço:', errorMsg, data);
                    throw new Error(errorMsg);
                }
            } catch (error) {
                console.error('Erro ao salvar endereço do cliente:', error);
                throw error; // Re-throw to be caught by caller
            }
        }
        
        async function carregarEnderecosExistentes() {
            const select = document.getElementById('enderecoSelecionado');
            select.innerHTML = '<option value="">-- Selecione um endereço --</option>';
            
            clienteEnderecos.forEach((endereco, index) => {
                const option = document.createElement('option');
                option.value = index;
                const logradouro = endereco.logradouro || '';
                const numero = endereco.numero || '';
                const bairro = endereco.bairro || '';
                const cidade = endereco.cidade || '';
                const estado = endereco.estado || '';
                const enderecoTexto = `${logradouro}${numero ? ', ' + numero : ''}${bairro ? ' - ' + bairro : ''}${cidade ? ', ' + cidade : ''}${estado ? '/' + estado : ''}`;
                option.textContent = enderecoTexto.trim() || 'Endereço sem descrição';
                select.appendChild(option);
            });
        }
        
        function preencherEnderecoSelecionado() {
            const select = document.getElementById('enderecoSelecionado');
            const index = select.value;
            
            if (index === '' || !clienteEnderecos[index]) {
                // Clear fields if no address selected
                document.getElementById('deliveryAddress').value = '';
                document.getElementById('deliveryNeighborhood').value = '';
                document.getElementById('deliveryCity').value = '';
                document.getElementById('deliveryCEP').value = '';
                document.getElementById('deliveryEstado').value = '';
                deliveryFee = 0;
                atualizarTaxaEntregaInfo();
                return;
            }
            
            // Hide address form (user selected from saved addresses)
            document.getElementById('enderecoSection').style.display = 'none';
            resetBairroUI();
            
            // Fill hidden fields with selected address data
            const endereco = clienteEnderecos[index];
            const logradouro = endereco.logradouro || '';
            const numero = endereco.numero || '';
            document.getElementById('deliveryAddress').value = `${logradouro}${numero ? ', ' + numero : ''}`.trim();
            document.getElementById('deliveryNeighborhood').value = endereco.bairro || '';
            document.getElementById('deliveryCity').value = endereco.cidade || '';
            document.getElementById('deliveryCEP').value = endereco.cep || '';
            document.getElementById('deliveryEstado').value = endereco.estado || '';
            
            // Calculate delivery fee automatically
            calcularTaxaEntregaAutomatico();
        }
        
        function atualizarTaxaEntregaInfo() {
            const infoDiv = document.getElementById('taxaEntregaInfo');
            const textoDiv = document.getElementById('taxaEntregaTexto');
            const infoDivSelect = document.getElementById('taxaEntregaInfoSelect');
            const textoDivSelect = document.getElementById('taxaEntregaTextoSelect');
            
            // Update both info divs (one in address form, one in select section)
            if (deliveryFee > 0) {
                if (infoDiv && textoDiv) {
                    infoDiv.style.display = 'block';
                    infoDiv.className = 'alert alert-success mt-2';
                    textoDiv.innerHTML = `<i class="fas fa-check-circle"></i> Taxa de entrega: R$ ${deliveryFee.toFixed(2).replace('.', ',')}`;
                }
                if (infoDivSelect && textoDivSelect) {
                    infoDivSelect.style.display = 'block';
                    infoDivSelect.className = 'alert alert-success mt-2 mb-3';
                    textoDivSelect.innerHTML = `<i class="fas fa-check-circle"></i> Taxa de entrega: R$ ${deliveryFee.toFixed(2).replace('.', ',')}`;
                }
            } else {
                if (infoDiv) infoDiv.style.display = 'none';
                if (infoDivSelect) infoDivSelect.style.display = 'none';
            }
            
            // Update order summary if visible
            if (currentCheckoutStep === 5) {
                updateOrderSummary();
            }
        }
        
        function mostrarNovoEndereco() {
            document.getElementById('enderecosExistentes').style.display = 'none';
            document.getElementById('enderecoSection').style.display = 'block';
            // Clear fields
            document.getElementById('deliveryAddress').value = '';
            document.getElementById('deliveryNeighborhood').value = '';
            document.getElementById('deliveryCity').value = '';
            document.getElementById('deliveryCEP').value = '';
            document.getElementById('deliveryEstado').value = '';
            document.getElementById('enderecoSelecionado').value = '';
            resetBairroUI();
            deliveryFee = 0;
            atualizarTaxaEntregaInfo();
        }

        async function adicionarEndereco() {
            const address = document.getElementById('deliveryAddress').value.trim();
            const city = document.getElementById('deliveryCity').value.trim();
            
            if (!address || !city) {
                showToast('Por favor, preencha pelo menos o endereço e a cidade.', 'info');
                return;
            }

            const bairroEl = document.getElementById('deliveryNeighborhood');
            if (bairroEl && bairroEl.tagName === 'SELECT') {
                if (bairroEl.value === '__fora__') {
                    showToast('Seu bairro não está na lista. Fale com o estabelecimento pelo botão de WhatsApp.', 'info');
                    document.getElementById('bairroForaBox')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return;
                }
                if (!bairroEl.value) {
                    showToast('Por favor, selecione seu bairro.', 'info');
                    return;
                }
            }

            // Cliente já foi criado quando inseriu o telefone, não precisa validar novamente
            
            const btn = document.getElementById('btnAdicionarEndereco');
            const originalText = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Salvando...';
            
            try {
                // Cliente já deve existir (criado quando inseriu o telefone)
                if (!clienteData || !clienteData.id) {
                    throw new Error('Cliente não encontrado. Por favor, volte ao passo anterior e insira o telefone.');
                }
                
                // Atualizar dados do cliente se necessário
                await atualizarDadosCliente();
                
                console.log('Cliente pronto para adicionar endereço. ID:', clienteData.id);
                
                // Now save the address
                const enderecoData = {
                    endereco: address,
                    bairro: document.getElementById('deliveryNeighborhood').value.trim(),
                    cidade: city,
                    cep: document.getElementById('deliveryCEP').value.trim(),
                    estado: document.getElementById('deliveryEstado').value.trim()
                };
                
                const saved = await salvarNovoEnderecoCliente(enderecoData);
                
                // Show success message
                const infoDiv = document.getElementById('taxaEntregaInfo');
                const textoDiv = document.getElementById('taxaEntregaTexto');
                infoDiv.style.display = 'block';
                infoDiv.className = 'alert alert-success mt-2';
                textoDiv.innerHTML = '<i class="fas fa-check-circle"></i> Endereço adicionado com sucesso!';
                
                // Hide address form and show address selection
                document.getElementById('enderecoSection').style.display = 'none';
                document.getElementById('enderecosExistentes').style.display = 'block';
                
                // Reload addresses in select
                carregarEnderecosExistentes();
                
                // Find and select the newly added address
                setTimeout(() => {
                    const select = document.getElementById('enderecoSelecionado');
                    if (clienteEnderecos.length > 0) {
                        // Select the last address (most recently added)
                        const lastIndex = clienteEnderecos.length - 1;
                        select.value = lastIndex;
                        preencherEnderecoSelecionado();
                    }
                }, 500);
            } catch (error) {
                console.error('Erro ao adicionar endereço:', error);
                showToast('Erro ao adicionar endereço: ' + error.message, 'info');
            } finally {
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
        }
        
        
        async function calcularTaxaEntregaAutomatico() {
            const address = document.getElementById('deliveryAddress').value.trim();
            const city = document.getElementById('deliveryCity').value.trim();
            
            if (!address || !city) {
                deliveryFee = 0;
                atualizarTaxaEntregaInfo();
                return;
            }
            
            await calcularTaxaEntrega(true);
        }
        
        async function calcularTaxaEntrega(silent = false) {
            const address = document.getElementById('deliveryAddress').value.trim();
            const city = document.getElementById('deliveryCity').value.trim();
            
            if (!address || !city) {
                if (!silent) {
                    showToast('Por favor, preencha pelo menos o endereço e a cidade.', 'info');
                }
                return;
            }
            
            const filialData = {
                id: <?php echo $filialId; ?>,
                tenantId: <?php echo $tenantId; ?>,
                endereco: <?php echo json_encode($filial['endereco']); ?>,
                usar_calculo_distancia: <?php echo $filial['usar_calculo_distancia'] ? 'true' : 'false'; ?>,
                taxa_delivery_fixa: <?php echo $filial['taxa_delivery_fixa'] ?? 0; ?>
            };
            
            if (filialData.usar_calculo_distancia) {
                const deliveryMapsWebhookUrl = <?php echo json_encode($deliveryMapsWebhookUrl); ?>;
                if (deliveryMapsWebhookUrl) {
                    // Show loading state in info divs
                    const infoDiv = document.getElementById('taxaEntregaInfo');
                    const textoDiv = document.getElementById('taxaEntregaTexto');
                    const infoDivSelect = document.getElementById('taxaEntregaInfoSelect');
                    const textoDivSelect = document.getElementById('taxaEntregaTextoSelect');
                    
                    if (infoDiv && textoDiv) {
                        infoDiv.style.display = 'block';
                        infoDiv.className = 'alert alert-info mt-2';
                        textoDiv.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Calculando taxa de entrega...';
                    }
                    if (infoDivSelect && textoDivSelect) {
                        infoDivSelect.style.display = 'block';
                        infoDivSelect.className = 'alert alert-info mt-2 mb-3';
                        textoDivSelect.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Calculando taxa de entrega...';
                    }
                    
                    try {
                        const destination = `${address}, ${city}`;
                        console.log('Enviando requisição para calcular taxa:', {
                            origin: filialData.endereco,
                            destination: destination,
                            webhookUrl: deliveryMapsWebhookUrl
                        });
                        
                        // Create AbortController for timeout
                        const controller = new AbortController();
                        const timeoutId = setTimeout(() => controller.abort(), 30000); // 30 seconds timeout
                        
                        // Build URL with query parameters for GET request
                        const url = new URL(deliveryMapsWebhookUrl);
                        url.searchParams.append('origin', filialData.endereco);
                        url.searchParams.append('destination', destination);
                        
                        console.log('URL completa:', url.toString());
                        
                        const response = await fetch(url.toString(), {
                            method: 'GET',
                            headers: { 
                                'Accept': 'application/json'
                            },
                            signal: controller.signal
                        });
                        
                        clearTimeout(timeoutId);
                        
                        if (!response.ok) {
                            const errorText = await response.text();
                            throw new Error(`HTTP error! status: ${response.status}, message: ${errorText}`);
                        }
                        
                        const data = await response.json();
                        console.log('Resposta do webhook:', data);
                        
                        // Try different response formats - n8n returns deliveryFee, distance, deliveryTime
                        let valor = null;
                        let distancia = null;
                        let tempoEntrega = null;
                        
                        // Check if data is an array (n8n might return array)
                        const responseData = Array.isArray(data) && data.length > 0 ? data[0] : data;
                        
                        // Check for deliveryFee (primary field from n8n)
                        if (responseData.deliveryFee !== undefined) {
                            valor = responseData.deliveryFee;
                        } else if (responseData.delivery_fee !== undefined) {
                            valor = responseData.delivery_fee;
                        } else if (responseData.valor !== undefined) {
                            valor = responseData.valor;
                        } else if (responseData.value !== undefined) {
                            valor = responseData.value;
                        } else if (responseData.taxa !== undefined) {
                            valor = responseData.taxa;
                        }
                        
                        // Extract distance and delivery time if available
                        if (responseData.distance !== undefined) {
                            distancia = responseData.distance;
                        }
                        if (responseData.deliveryTime !== undefined) {
                            tempoEntrega = responseData.deliveryTime;
                        }
                        
                        if (valor !== null && valor !== undefined) {
                            deliveryFee = parseFloat(valor);
                            if (isNaN(deliveryFee)) {
                                throw new Error('Valor retornado não é um número válido');
                            }
                            
                            // Update UI with delivery fee info
                            atualizarTaxaEntregaInfo();
                            
                            // Update order summary if visible
                            if (currentCheckoutStep === 5) {
                                updateOrderSummary();
                            }
                        } else {
                            // Try to parse from status string if it's a formatted message
                            const statusText = responseData.status || '';
                            const taxaMatch = statusText.match(/Taxa de entrega[:\s]*R\$\s*([\d,]+\.?\d*)/i);
                            if (taxaMatch) {
                                deliveryFee = parseFloat(taxaMatch[1].replace(',', '.'));
                                if (!isNaN(deliveryFee)) {
                                    atualizarTaxaEntregaInfo();
                                    if (currentCheckoutStep === 5) {
                                        updateOrderSummary();
                                    }
                                } else {
                                    throw new Error('Resposta do webhook não contém valor válido. Estrutura recebida: ' + JSON.stringify(data));
                                }
                            } else {
                                throw new Error('Resposta do webhook não contém valor válido. Estrutura recebida: ' + JSON.stringify(data));
                            }
                        }
                    } catch (error) {
                        console.error('Erro ao calcular distância:', error);
                        console.error('Detalhes do erro:', {
                            message: error.message,
                            name: error.name,
                            stack: error.stack
                        });
                        
                        let errorMessage = 'Erro ao calcular taxa de entrega';
                        if (error.name === 'AbortError') {
                            errorMessage = 'Timeout ao calcular taxa de entrega. O servidor demorou muito para responder.';
                        } else if (error.message.includes('Failed to fetch')) {
                            errorMessage = 'Não foi possível conectar ao servidor de cálculo de distância. Verifique sua conexão ou a configuração do webhook.';
                        } else {
                            errorMessage = 'Erro ao calcular taxa de entrega: ' + error.message;
                        }
                        
                        if (!silent) {
                            Swal.fire('Aviso', errorMessage + ' Usando taxa fixa de R$ ' + filialData.taxa_delivery_fixa.toFixed(2).replace('.', ','), 'info');
                        }
                        deliveryFee = filialData.taxa_delivery_fixa;
                        atualizarTaxaEntregaInfo();
                        if (currentCheckoutStep === 5) {
                            updateOrderSummary();
                        }
                    } finally {
                        // Info div is already updated in atualizarTaxaEntregaInfo or error handler
                    }
                } else {
                    if (!silent) {
                        Swal.fire('Aviso', 'Webhook de cálculo de distância não configurado. Usando taxa fixa de R$ ' + filialData.taxa_delivery_fixa.toFixed(2).replace('.', ','), 'info');
                    }
                    deliveryFee = filialData.taxa_delivery_fixa;
                    atualizarTaxaEntregaInfo();
                }
            } else {
                deliveryFee = filialData.taxa_delivery_fixa;
                atualizarTaxaEntregaInfo();
            }
            
            if (currentCheckoutStep === 5) {
                updateOrderSummary();
            }
        }
        
        function updateOrderSummary() {
            const summary = document.getElementById('orderSummary');
            const total = document.getElementById('orderTotal');
            
            let subtotal = cart.reduce((sum, item) => sum + (parseFloat(item.preco_normal || 0) * item.quantity), 0);
            const deliveryType = document.getElementById('deliveryTypeSelect').value;
            let totalValue = subtotal + (deliveryType === 'delivery' ? deliveryFee : 0);
            
            let paymentInfo = '';
            if (paymentMethod === 'on_delivery' && formaPagamentoDetalhada) {
                paymentInfo = `
                    <div class="mt-3 pt-3 border-top">
                        <div class="d-flex justify-content-between mb-2">
                            <span><strong>Pagamento:</strong></span>
                            <span>${formaPagamentoDetalhada}</span>
                        </div>
                        ${formaPagamentoDetalhada === 'Dinheiro' ? (trocoPara ? `
                            <div class="d-flex justify-content-between mb-2">
                                <span>Troco para:</span>
                                <span>R$ ${trocoPara.toFixed(2).replace('.', ',')}</span>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span>Você recebe de troco:</span>
                                <span>R$ ${Math.max(trocoPara - totalValue, 0).toFixed(2).replace('.', ',')}</span>
                            </div>
                        ` : `
                            <div class="d-flex justify-content-between mb-2">
                                <span>Troco:</span>
                                <span>Não precisa</span>
                            </div>
                        `) : ''}
                    </div>
                `;
            }
            
            summary.innerHTML = `
                <div class="d-flex justify-content-between mb-2">
                    <span>Subtotal:</span>
                    <span>R$ ${subtotal.toFixed(2).replace('.', ',')}</span>
                </div>
                ${deliveryType === 'delivery' ? `
                    <div class="d-flex justify-content-between mb-2">
                        <span>Taxa de Entrega:</span>
                        <span>R$ ${deliveryFee.toFixed(2).replace('.', ',')}</span>
                    </div>
                ` : ''}
                ${paymentInfo}
            `;
            
            total.textContent = `R$ ${totalValue.toFixed(2).replace('.', ',')}`;
        }
        
        // Prevent double submission
        let isSubmittingOrder = false;
        
        // Função simplificada para finalizar pedido online (PIX ou Cartão)
        async function finalizarPedidoOnline(paymentType) {
            // Prevent double submission
            if (isSubmittingOrder) {
                console.log('Pedido já está sendo processado, aguarde...');
                return;
            }
            
            isSubmittingOrder = true;
            
            // Mostrar indicador de carregamento nos botões
            const btnPix = document.getElementById('btnPix');
            const btnCartao = document.getElementById('btnCartao');
            const loadingText = paymentType === 'PIX' ? 'Processando PIX...' : 'Processando Cartão...';
            
            // Desabilitar botões e mostrar loading
            if (btnPix) {
                btnPix.disabled = true;
                const pixText = btnPix.querySelector('.btn-text');
                if (pixText) {
                    btnPix.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>' + 
                                      (paymentType === 'PIX' ? loadingText : 'Pagar com PIX');
                }
            }
            if (btnCartao) {
                btnCartao.disabled = true;
                const cartaoText = btnCartao.querySelector('.btn-text');
                if (cartaoText) {
                    btnCartao.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>' + 
                                         (paymentType === 'CREDIT_CARD' ? loadingText : 'Pagar com Cartão');
                }
            }
            
            // Obter dados do formulário
            const customerNameValue = document.getElementById('customerName').value.trim();
            const customerPhoneValue = document.getElementById('customerPhone').value.trim();
            const customerEmailValue = (document.getElementById('customerEmail')?.value || '').trim();
            const customerCpfValue = (document.getElementById('customerCpf')?.value || '').trim();
            
            // Validar dados básicos
            if (!customerNameValue || !customerPhoneValue) {
                showToast('Por favor, preencha seus dados primeiro.', 'info');
                restorePaymentButtons();
                isSubmittingOrder = false;
                return;
            }
            
            // Validar CPF e E-mail para pagamento online (exigência do gateway/Asaas)
            if (!customerCpfValue || !customerEmailValue) {
                Swal.fire({
                    title: 'Dados Obrigatórios',
                    text: 'Para pagamentos via PIX ou Cartão, é obrigatório informar o CPF/CNPJ e o E-mail. Por favor, preencha esses dados nos campos acima.',
                    icon: 'warning'
                }).then(() => {
                    if (!customerEmailValue) {
                        document.getElementById('customerEmail')?.focus();
                    } else {
                        document.getElementById('customerCpf')?.focus();
                    }
                });
                restorePaymentButtons();
                isSubmittingOrder = false;
                return;
            }
            
            // Validar endereço se for delivery
            const deliveryType = document.getElementById('deliveryTypeSelect').value;
            let enderecoEntrega = null;
            
            if (deliveryType === 'delivery') {
                const enderecoSelecionado = document.getElementById('enderecoSelecionado').value;
                
                if (enderecoSelecionado !== '' && clienteEnderecos[enderecoSelecionado]) {
                    const endereco = clienteEnderecos[enderecoSelecionado];
                    const logradouro = endereco.logradouro || '';
                    const numero = endereco.numero || '';
                    enderecoEntrega = {
                        endereco: `${logradouro}${numero ? ', ' + numero : ''}`.trim(),
                        bairro: endereco.bairro || '',
                        cidade: endereco.cidade || '',
                        cep: endereco.cep || '',
                        estado: endereco.estado || ''
                    };
                } else {
                    const address = document.getElementById('deliveryAddress').value.trim();
                    const city = document.getElementById('deliveryCity').value.trim();
                    if (!address || !city) {
                        showToast('Por favor, preencha o endereço de entrega.', 'info');
                        restorePaymentButtons();
                        isSubmittingOrder = false;
                        return;
                    }
                    
                    enderecoEntrega = {
                        endereco: address,
                        bairro: document.getElementById('deliveryNeighborhood').value.trim(),
                        cidade: city,
                        cep: document.getElementById('deliveryCEP').value.trim(),
                        estado: document.getElementById('deliveryEstado').value.trim()
                    };
                }
            }
            
            const itensDetalhados = cart.map(item => ({
                id: item.id,
                quantity: item.quantity,
                preco: item.preco_normal,
                observacao: item.observacao || '',
                ingredientes_adicionados: item.ingredientes_adicionados || [],
                ingredientes_removidos: item.ingredientes_removidos || []
            }));
            
            const orderData = {
                filial_id: <?php echo $filialId; ?>,
                tenant_id: <?php echo $tenantId; ?>,
                itens: itensDetalhados,
                tipo_entrega: deliveryType,
                taxa_entrega: deliveryFee,
                cliente_nome: customerNameValue,
                cliente_telefone: customerPhoneValue,
                cliente_email: customerEmailValue,
                cliente_cpf: customerCpfValue,
                cliente_id: clienteData ? clienteData.id : null,
                endereco_entrega: enderecoEntrega,
                forma_pagamento: 'online',
                online_payment_method: paymentType
            };
            
            try {
                const response = await fetch('mvc/ajax/pedidos_online.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify(orderData)
                });
                
                const result = await response.json();
                
                console.log('Resultado do pedido:', result);
                
                if (result.success) {
                    // Marcar checkout como completado para evitar disparar evento de abandono
                    checkoutCompleted = true;
                    
                    // Save order ID to localStorage
                    if (result.pedido_id) {
                        localStorage.setItem('last_order_id', result.pedido_id);
                    }
                    
                    if (result.payment_id && result.payment_url) {
                        // Payment created successfully - open payment URL in new tab
                        console.log('Payment created:', {
                            payment_id: result.payment_id,
                            payment_url: result.payment_url,
                            billing_type: result.billing_type
                        });
                        
                        // Store payment data with timestamp
                        localStorage.setItem('pending_payment_order_id', result.pedido_id);
                        localStorage.setItem('pending_payment_url', result.payment_url);
                        localStorage.setItem('pending_payment_return_url', window.location.href);
                        localStorage.setItem('pending_payment_timestamp', Date.now().toString());
                        
                        // Restore buttons
                        restorePaymentButtons();
                        
                        // Open payment URL in new tab using a temporary link (avoids popup blocker)
                        console.log('Opening payment URL in new tab:', result.payment_url);
                        
                        // Create temporary link and click it (better compatibility than window.open)
                        const tempLink = document.createElement('a');
                        tempLink.href = result.payment_url;
                        tempLink.target = '_blank';
                        tempLink.rel = 'noopener noreferrer';
                        tempLink.style.display = 'none';
                        document.body.appendChild(tempLink);
                        
                        // Use setTimeout to ensure it's in the same execution context
                        setTimeout(() => {
                            tempLink.click();
                            document.body.removeChild(tempLink);
                        }, 100);
                        
                        // Close modal and clear cart in current tab (return to menu)
                        checkoutCompleted = true;
                        cart = [];
                        updateCart();
                        closeCheckoutModal();
                        
                        // Show success message
                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'success',
                                title: 'Pedido Criado!',
                                text: 'A página de pagamento foi aberta em uma nova aba. Após o pagamento, seu pedido será confirmado automaticamente.',
                                confirmButtonText: 'OK'
                            });
                        } else {
                            showToast('Pedido criado com sucesso! A página de pagamento foi aberta em uma nova aba.', 'info');
                        }
                        
                        // Start polling for payment status (will check when user returns)
                        if (result.pedido_id) {
                            setupPaymentStatusCheck(result.pedido_id);
                        }
                        
                        isSubmittingOrder = false;
                        return; // Stop execution here
                    } else if (result.payment_id && !result.payment_url) {
                        // No payment URL - show error
                        console.error('Payment created but no payment_url returned');
                        showToast('Pedido criado, mas não foi possível obter o link de pagamento. Entre em contato conosco.', 'info');
                        restorePaymentButtons();
                        isSubmittingOrder = false;
                        return;
                    } else {
                        // Pedido criado mas sem payment_id (pode ser que o pagamento foi processado diretamente)
                        checkoutCompleted = true;
                        
                        // Limpar dados pendentes de pagamento
                        localStorage.removeItem('pending_payment_order_id');
                        localStorage.removeItem('pending_payment_url');
                        localStorage.removeItem('pending_payment_return_url');
                        
                        // Limpar carrinho após pedido criado
                        cart = [];
                        updateCart();
                        closeCheckoutModal();
                        
                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'success',
                                title: 'Pedido Criado!',
                                text: 'Seu pedido foi criado com sucesso!',
                                confirmButtonText: 'OK'
                            });
                        } else {
                            showToast('Pedido criado com sucesso!', 'info');
                        }
                    }
                } else {
                    console.error('Erro ao criar pedido:', result);
                    showToast('Erro ao criar pedido: ' + (result.message || 'Erro desconhecido'), 'info');
                    restorePaymentButtons();
                    isSubmittingOrder = false;
                }
            } catch (error) {
                console.error('Erro ao finalizar pedido:', error);
                console.error('Stack trace:', error.stack);
                showToast('Erro ao processar pedido. Por favor, tente novamente.', 'info');
                restorePaymentButtons();
                isSubmittingOrder = false;
            }
        }
        
        // Função para restaurar botões de pagamento ao estado original
        function restorePaymentButtons() {
            const btnPix = document.getElementById('btnPix');
            const btnCartao = document.getElementById('btnCartao');
            
            if (btnPix) {
                btnPix.disabled = false;
                btnPix.innerHTML = '<i class="fas fa-qrcode"></i> <span class="btn-text">Pagar com PIX</span>';
            }
            if (btnCartao) {
                btnCartao.disabled = false;
                btnCartao.innerHTML = '<i class="fas fa-credit-card"></i> <span class="btn-text">Pagar com Cartão</span>';
            }
        }
        
        async function submitOrder() {
            // Prevent double submission
            if (isSubmittingOrder) {
                console.log('Pedido já está sendo processado, aguarde...');
                return;
            }
            
            // Set submitting state
            isSubmittingOrder = true;
            
            // Get submit button and disable it
            const submitButton = document.querySelector('button[onclick="submitOrder()"]');
            const originalButtonText = submitButton ? submitButton.innerHTML : '';
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processando...';
                submitButton.style.opacity = '0.6';
                submitButton.style.cursor = 'not-allowed';
            }
            
            const customerName = document.getElementById('customerName').value.trim();
            const customerPhone = document.getElementById('customerPhone').value.trim();
            const customerEmail = (document.getElementById('customerEmail')?.value || '').trim();
            const customerCpf = (document.getElementById('customerCpf')?.value || '').trim();
            
            // Hide any previous errors
            const errorDiv = document.getElementById('checkoutError');
            const cpfRequiredMsg = document.getElementById('cpfRequiredMsg');
            if (errorDiv) errorDiv.style.display = 'none';
            if (cpfRequiredMsg) cpfRequiredMsg.style.display = 'none';
            
            if (!customerName || !customerPhone) {
                // Re-enable button on validation error
                isSubmittingOrder = false;
                if (submitButton) {
                    submitButton.disabled = false;
                    submitButton.innerHTML = originalButtonText;
                    submitButton.style.opacity = '1';
                    submitButton.style.cursor = 'pointer';
                }
                
                if (errorDiv) {
                    errorDiv.textContent = 'Por favor, preencha nome e telefone.';
                    errorDiv.style.display = 'block';
                }
                // Go back to step 1 if not already there
                const customerDataFields = document.getElementById('customerDataFields');
                if (!customerDataFields || customerDataFields.style.display === 'none') {
                    mostrarPasso(1);
                }
                return;
            }
            
            // CPF is now optional - no validation required
            // Just ensure field is not marked as invalid
            if (customerCpf && customerCpf.trim()) {
                if (cpfRequiredMsg) cpfRequiredMsg.style.display = 'none';
                document.getElementById('customerCpf')?.classList.remove('is-invalid');
            } else {
                document.getElementById('customerCpf')?.classList.remove('is-invalid');
            }
            
            // Get delivery type from cart (inside cartItems) or fallback to sidebar
            const deliveryTypeSelect = document.getElementById('deliveryTypeSelect');
            if (!deliveryTypeSelect) {
                // Re-enable button on validation error
                isSubmittingOrder = false;
                if (submitButton) {
                    submitButton.disabled = false;
                    submitButton.innerHTML = originalButtonText;
                    submitButton.style.opacity = '1';
                    submitButton.style.cursor = 'pointer';
                }
                showToast('Por favor, selecione uma opção de entrega no carrinho.', 'info');
                return;
            }
            const deliveryType = deliveryTypeSelect.value;
            if (!deliveryType) {
                // Re-enable button on validation error
                isSubmittingOrder = false;
                if (submitButton) {
                    submitButton.disabled = false;
                    submitButton.innerHTML = originalButtonText;
                    submitButton.style.opacity = '1';
                    submitButton.style.cursor = 'pointer';
                }
                showToast('Por favor, selecione uma opção de entrega.', 'info');
                return;
            }
            let enderecoEntrega = null;
            
            if (deliveryType === 'delivery') {
                const enderecoSelecionado = document.getElementById('enderecoSelecionado').value;
                
                if (enderecoSelecionado !== '' && clienteEnderecos[enderecoSelecionado]) {
                    // Use selected saved address
                    const endereco = clienteEnderecos[enderecoSelecionado];
                    const logradouro = endereco.logradouro || '';
                    const numero = endereco.numero || '';
                    enderecoEntrega = {
                        endereco: `${logradouro}${numero ? ', ' + numero : ''}`.trim(),
                        bairro: endereco.bairro || '',
                        cidade: endereco.cidade || '',
                        cep: endereco.cep || '',
                        estado: endereco.estado || ''
                    };
                    } else {
                        // Use manually entered address - save it to customer
                        const address = document.getElementById('deliveryAddress').value.trim();
                        const city = document.getElementById('deliveryCity').value.trim();
                        if (!address || !city) {
                            // Re-enable button on validation error
                            isSubmittingOrder = false;
                            if (submitButton) {
                                submitButton.disabled = false;
                                submitButton.innerHTML = originalButtonText;
                                submitButton.style.opacity = '1';
                                submitButton.style.cursor = 'pointer';
                            }
                            showToast('Por favor, preencha o endereço de entrega.', 'info');
                            return;
                        }
                        
                        enderecoEntrega = {
                            endereco: address,
                            bairro: document.getElementById('deliveryNeighborhood').value.trim(),
                            cidade: city,
                            cep: document.getElementById('deliveryCEP').value.trim(),
                            estado: document.getElementById('deliveryEstado').value.trim()
                        };
                        
                        // Address should already be saved by salvarClienteEEnderecoEAutomatico
                        // But ensure it's saved if not already
                        if (clienteData && clienteData.id) {
                            await salvarNovoEnderecoCliente(enderecoEntrega);
                        }
                        
                        // Save new address to customer if customer exists
                        if (clienteData && clienteData.id) {
                            await salvarNovoEnderecoCliente(enderecoEntrega);
                        }
                    }
            }
            
            const itensDetalhados = cart.map(item => ({
                id: item.id,
                quantity: item.quantity,
                preco: item.preco_normal,
                observacao: item.observacao || '',
                ingredientes_adicionados: item.ingredientes_adicionados || [],
                ingredientes_removidos: item.ingredientes_removidos || []
            }));
            
            console.log('Enviando itens com ingredientes:', itensDetalhados);
            
            const orderData = {
                filial_id: <?php echo $filialId; ?>,
                tenant_id: <?php echo $tenantId; ?>,
                itens: itensDetalhados,
                tipo_entrega: deliveryType,
                mesa_id: mesaId,
                modo_operacao: modoOperacaoLocal,
                taxa_entrega: deliveryFee,
                cliente_nome: customerName,
                cliente_telefone: customerPhone,
                cliente_email: customerEmail,
                cliente_cpf: customerCpf,
                cliente_id: clienteData ? clienteData.id : null,
                endereco_entrega: enderecoEntrega,
                forma_pagamento: paymentMethod,
                // Online payment method (PIX or CREDIT_CARD) - only if payment is online
                online_payment_method: (paymentMethod === 'online') ? onlinePaymentMethod : null,
                // Only send detailed payment info if payment is on_delivery AND delivery type is delivery (not pickup)
                forma_pagamento_detalhada: (paymentMethod === 'on_delivery' && deliveryType === 'delivery') ? formaPagamentoDetalhada : null,
                troco_para: (paymentMethod === 'on_delivery' && deliveryType === 'delivery' && formaPagamentoDetalhada === 'Dinheiro') ? trocoPara : null
            };
            
            try {
                const response = await fetch('mvc/ajax/pedidos_online.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify(orderData)
                });
                
                const result = await response.json();
                
                if (result.success) {
                    // Marcar checkout como completado para evitar disparar evento de abandono
                    checkoutCompleted = true;
                    
                    // Calcular valor total do pedido para evento de conversão
                    const totalValue = cart.reduce((sum, item) => {
                        return sum + (parseFloat(item.preco_normal || 0) * (item.quantity || 1));
                    }, 0) + (parseFloat(deliveryFee) || 0);
                    
                    const totalItems = cart.reduce((sum, item) => sum + (item.quantity || 1), 0);
                    
                    // Preparar itens para evento de conversão
                    const purchaseItems = cart.map(item => ({
                        item_id: item.id.toString(),
                        item_name: item.nome,
                        price: parseFloat(item.preco_normal || 0),
                        quantity: item.quantity || 1
                    }));
                    
                    // Disparar evento Purchase do pixel
                    trackPixelEvent('Purchase', {
                        transaction_id: result.pedido_id ? result.pedido_id.toString() : '',
                        value: totalValue,
                        num_items: totalItems,
                        contents: purchaseItems
                    });
                    
                    if (paymentMethod === 'golpay' && result.golpay) {
                        mostrarPagamentoGolPay(result);
                        return;
                    }
                    
                    if (paymentMethod === 'online') {
                        console.log('Payment response:', result);
                        
                        if (result.payment_id) {
                            // Payment created successfully - show transparent checkout
                            // Save order ID to localStorage
                            if (result.pedido_id) {
                                localStorage.setItem('last_order_id', result.pedido_id);
                            }
                            
                            // Show payment step
                            mostrarPasso(7);
                            
                            // Show appropriate payment method
                            if (result.billing_type === 'PIX') {
                                console.log('Processing PIX payment, payment_id:', result.payment_id);
                                
                                // Show PIX payment
                                const pixContainer = document.getElementById('pixPaymentContainer');
                                const cardContainer = document.getElementById('creditCardPaymentContainer');
                                
                                if (pixContainer) pixContainer.style.display = 'block';
                                if (cardContainer) cardContainer.style.display = 'none';
                                
                                // Load PIX QR code from response if available
                                let hasQrCode = false;
                                if (result.pix_qr_code) {
                                    console.log('QR code from response:', result.pix_qr_code.substring(0, 50) + '...');
                                    const qrImg = document.getElementById('pixQrCodeImage');
                                    if (qrImg) {
                                        qrImg.src = result.pix_qr_code;
                                        qrImg.style.display = 'block';
                                        hasQrCode = true;
                                    }
                                }
                                
                                // Set copy-paste code from response if available
                                if (result.pix_copy_paste) {
                                    console.log('PIX copy-paste from response');
                                    const pixInput = document.getElementById('pixCopyPaste');
                                    if (pixInput) {
                                        pixInput.value = result.pix_copy_paste;
                                        hasQrCode = true;
                                    }
                                }
                                
            // Always try to fetch from API (in case it wasn't in response or to get latest)
            if (result.payment_id) {
                console.log('Fetching QR code from API...');
                // Wait longer for Asaas to generate QR code (can take 3-5 seconds)
                setTimeout(() => {
                    carregarQrCodePix(result.payment_id);
                }, 3000); // Increased from 1s to 3s
            }
                                
                                // Start polling for payment status
                                if (result.pedido_id) {
                                    setupPaymentStatusCheck(result.pedido_id);
                                }
                            } else if (result.billing_type === 'CREDIT_CARD') {
                                // Show credit card payment option
                                document.getElementById('pixPaymentContainer').style.display = 'none';
                                document.getElementById('creditCardPaymentContainer').style.display = 'block';
                                
                                // Store payment URL for credit card
                                window.asaasPaymentUrl = result.payment_url;
                            } else if (result.payment_url) {
                                // Fallback: if we have payment_url but no billing_type, show credit card option
                                document.getElementById('pixPaymentContainer').style.display = 'none';
                                document.getElementById('creditCardPaymentContainer').style.display = 'block';
                                window.asaasPaymentUrl = result.payment_url;
                            }
                        } else if (result.payment_error) {
                            // Payment failed but order was created - show error in modal
                            // Note: Button stays disabled because order was created, we're just showing payment error
                            const errorDiv = document.getElementById('checkoutError');
                            if (errorDiv) {
                                errorDiv.innerHTML = '<i class="fas fa-exclamation-triangle"></i> ' + result.payment_error;
                                errorDiv.style.display = 'block';
                                errorDiv.className = 'alert alert-warning';
                            }
                            // Go back to step 2 to show CPF field if needed
                            if (result.payment_error.includes('CPF') || result.payment_error.includes('cpf')) {
                                // Re-enable button to allow retry
                                isSubmittingOrder = false;
                                if (submitButton) {
                                    submitButton.disabled = false;
                                    submitButton.innerHTML = originalButtonText;
                                    submitButton.style.opacity = '1';
                                    submitButton.style.cursor = 'pointer';
                                }
                                proximoPasso(1);
                            }
                        } else {
                            // Payment method is online but no URL and no error
                            const errorDiv = document.getElementById('checkoutError');
                            if (errorDiv) {
                                errorDiv.innerHTML = '<i class="fas fa-exclamation-triangle"></i> Pedido criado, mas não foi possível gerar o link de pagamento. Entre em contato conosco.';
                                errorDiv.style.display = 'block';
                                errorDiv.className = 'alert alert-warning';
                            }
                        }
                    } else {
                        // Payment is not online (on_delivery) - success
                        // O evento Purchase já foi disparado acima antes do if
                        closeCheckoutModal();
                        toggleSidebar();
                        cart = [];
                        updateCart();
                        showToast('Pedido criado com sucesso! Número do pedido: ' + result.pedido_id, 'info');
                        window.location.reload();
                    }
                } else {
                    // Re-enable button on error
                    isSubmittingOrder = false;
                    if (submitButton) {
                        submitButton.disabled = false;
                        submitButton.innerHTML = originalButtonText;
                        submitButton.style.opacity = '1';
                        submitButton.style.cursor = 'pointer';
                    }
                    
                    // Error creating order - show in modal
                    const errorDiv = document.getElementById('checkoutError');
                    if (errorDiv) {
                        let errorMsg = result.message || result.error || 'Erro ao criar pedido. Tente novamente.';
                        if (result.payment_error) {
                            errorMsg = result.payment_error;
                        }
                        errorDiv.innerHTML = '<i class="fas fa-exclamation-circle"></i> ' + errorMsg;
                        errorDiv.style.display = 'block';
                        errorDiv.className = 'alert alert-danger';
                    }
                    
                    // If payment error and can retry, allow customer to go back and choose another method
                    if ((result.payment_error || result.message) && result.can_retry) {
                        // If error mentions minimum value, go back to cart or payment selection
                        if (result.message && (result.message.includes('valor mínimo') || result.message.includes('mínimo'))) {
                            // Go back to payment selection to allow choosing "Pagar na Hora"
                            proximoPasso(3);
                        } else {
                            // Go back to payment selection step
                            if (paymentMethod === 'online') {
                                // Go back to step 4b (online payment method selection) or step 4 (payment type)
                                proximoPasso(3); // Will go to step 4, then 4b if online selected
                            } else {
                                proximoPasso(3);
                            }
                        }
                    }
                    
                    // If CPF error, go back to step 2
                    if (result.message && (result.message.includes('CPF') || result.message.includes('cpf'))) {
                        proximoPasso(1);
                    }
                    
                    // If minimum value error, also allow going back
                    if (result.message && (result.message.includes('valor mínimo') || result.message.includes('mínimo'))) {
                        proximoPasso(3); // Go back to payment selection
                    }
                }
            } catch (error) {
                // Re-enable button on exception
                isSubmittingOrder = false;
                if (submitButton) {
                    submitButton.disabled = false;
                    submitButton.innerHTML = originalButtonText;
                    submitButton.style.opacity = '1';
                    submitButton.style.cursor = 'pointer';
                }
                
                console.error('Erro:', error);
                const errorDiv = document.getElementById('checkoutError');
                if (errorDiv) {
                    errorDiv.innerHTML = '<i class="fas fa-exclamation-circle"></i> Erro ao processar pedido. Tente novamente.';
                    errorDiv.style.display = 'block';
                    errorDiv.className = 'alert alert-danger';
                }
            }
        }
        
        // Setup payment status check for inline checkout
        function setupPaymentStatusCheck(pedidoId) {
            if (!pedidoId) return;
            
            // Poll for payment status every 3 seconds
            const statusInterval = setInterval(async () => {
                try {
                    const response = await fetch(`mvc/ajax/pedidos_online.php?action=check_payment_status&pedido_id=${pedidoId}`);
                    const result = await response.json();
                    
                    if (result.success && result.status === 'paid') {
                        // Payment completed
                        clearInterval(statusInterval);
                        
                        // Clear cart
                        cart = [];
                        updateCart();
                        
                        // Close modal and show success
                        closeCheckoutModal();
                        toggleSidebar();
                        
                        // Show success message
                        Swal.fire({
                            icon: 'success',
                            title: 'Pagamento Confirmado!',
                            text: 'Seu pedido foi confirmado e está sendo preparado.',
                            confirmButtonText: 'OK'
                        });
                    } else if (result.success && result.status === 'cancelled') {
                        // Payment cancelled
                        clearInterval(statusInterval);
                        Swal.fire({
                            icon: 'info',
                            title: 'Pagamento Cancelado',
                            text: 'O pagamento foi cancelado. Você pode tentar novamente.',
                            confirmButtonText: 'OK'
                        });
                    }
                } catch (error) {
                    console.error('Erro ao verificar status do pagamento:', error);
                }
            }, 3000);
            
            // Stop checking after 10 minutes
            setTimeout(() => {
                clearInterval(statusInterval);
            }, 600000);
        }
        
        // Voltar para resumo do pedido
        function voltarParaResumo() {
            mostrarPasso(6);
            updateOrderSummary();
        }
        
        // Carregar QR Code do PIX
        async function carregarQrCodePix(paymentId) {
            if (!paymentId) {
                console.error('Payment ID não fornecido para carregar QR code');
                return;
            }
            
            console.log('Carregando QR code do PIX para payment_id:', paymentId);
            
            const tenantId = <?php echo $tenantId; ?>;
            const filialId = <?php echo $filialId; ?>;
            
            // Try multiple times as Asaas may take a moment to generate QR code
            let attempts = 0;
            const maxAttempts = 5;
            
            const tryLoad = async () => {
                try {
                    const url = `mvc/ajax/pedidos_online.php?action=get_pix_qrcode&payment_id=${paymentId}&tenant_id=${tenantId}&filial_id=${filialId}`;
                    console.log('Fetching QR code from:', url);
                    
                    const response = await fetch(url);
                    const result = await response.json();
                    
                    console.log('QR code response:', result);
                    
                    if (result.success) {
                        // Check if QR code is available
                        if (result.pix_qr_code || result.pix_copy_paste) {
                            if (result.pix_qr_code) {
                                const qrImg = document.getElementById('pixQrCodeImage');
                                if (qrImg) {
                                    qrImg.src = result.pix_qr_code;
                                    qrImg.style.display = 'block';
                                    console.log('QR code image atualizado');
                                }
                            }
                            
                            if (result.pix_copy_paste) {
                                const pixInput = document.getElementById('pixCopyPaste');
                                if (pixInput) {
                                    pixInput.value = result.pix_copy_paste;
                                    console.log('PIX copy-paste atualizado');
                                }
                            }
                            
                            // If we got at least one, we're done
                            if (result.pix_qr_code || result.pix_copy_paste) {
                                console.log('QR code carregado com sucesso!');
                                return true;
                            }
                        } else {
                            // QR code not ready yet
                            if (result.not_ready_yet) {
                                console.log('QR code ainda não disponível no Asaas, tentando novamente...');
                            } else {
                                console.log('QR code parcialmente carregado:', {
                                    has_qr: !!result.pix_qr_code,
                                    has_copy_paste: !!result.pix_copy_paste
                                });
                            }
                        }
                    } else {
                        console.error('Erro ao buscar QR code:', result.message);
                    }
                    
                    // If not successful and we have attempts left, try again
                    if (attempts < maxAttempts) {
                        attempts++;
                        console.log(`Tentativa ${attempts} de ${maxAttempts} - QR code ainda não disponível, tentando novamente em 2 segundos...`);
                        setTimeout(tryLoad, 2000);
                    } else {
                        console.error('Não foi possível carregar QR code após', maxAttempts, 'tentativas');
                        // Show error message
                        const alertDiv = document.querySelector('#pixPaymentContainer .alert-info');
                        if (alertDiv) {
                            alertDiv.className = 'alert alert-warning';
                            alertDiv.innerHTML = '<i class="fas fa-exclamation-triangle"></i> QR Code não disponível. Por favor, entre em contato conosco.';
                        }
                    }
                } catch (error) {
                    console.error('Erro ao carregar QR Code:', error);
                    if (attempts < maxAttempts) {
                        attempts++;
                        setTimeout(tryLoad, 2000);
                    } else {
                        const alertDiv = document.querySelector('#pixPaymentContainer .alert-info');
                        if (alertDiv) {
                            alertDiv.className = 'alert alert-danger';
                            alertDiv.innerHTML = '<i class="fas fa-exclamation-triangle"></i> Erro ao carregar QR Code. Por favor, entre em contato conosco.';
                        }
                    }
                }
            };
            
            // Start trying
            tryLoad();
        }
        
        // Copiar código PIX
        function copiarPix() {
            const pixInput = document.getElementById('pixCopyPaste');
            if (!pixInput || !pixInput.value) {
                Swal.fire({
                    icon: 'error',
                    title: 'Erro',
                    text: 'Código PIX não disponível'
                });
                return;
            }
            
            pixInput.select();
            pixInput.setSelectionRange(0, 99999); // For mobile devices
            
            try {
                document.execCommand('copy');
                Swal.fire({
                    icon: 'success',
                    title: 'Código PIX copiado!',
                    text: 'Cole no aplicativo do seu banco para pagar',
                    timer: 2000,
                    showConfirmButton: false
                });
            } catch (err) {
                // Fallback for modern browsers
                navigator.clipboard.writeText(pixInput.value).then(() => {
                    Swal.fire({
                        icon: 'success',
                        title: 'Código PIX copiado!',
                        text: 'Cole no aplicativo do seu banco para pagar',
                        timer: 2000,
                        showConfirmButton: false
                    });
                }).catch(() => {
                    Swal.fire({
                        icon: 'error',
                        title: 'Erro',
                        text: 'Não foi possível copiar o código PIX'
                    });
                });
            }
        }
        
        // Abrir pagamento de cartão - redireciona na mesma página
        function abrirPagamentoCartao() {
            if (window.asaasPaymentUrl) {
                // Salvar estado do pedido antes de redirecionar
                const lastOrderId = localStorage.getItem('last_order_id');
                if (lastOrderId) {
                    localStorage.setItem('pending_payment_order_id', lastOrderId);
                    localStorage.setItem('pending_payment_url', window.asaasPaymentUrl);
                    localStorage.setItem('pending_payment_return_url', window.location.href);
                }
                
                // Redirecionar para página de pagamento do Asaas
                window.location.href = window.asaasPaymentUrl;
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'Erro',
                    text: 'URL de pagamento não disponível'
                });
            }
        }
        
        // Auto-search client when phone is entered (reservation form)
        let buscaClienteTimeout;
        document.getElementById('celularReserva').addEventListener('input', function() {
            const telefone = this.value.trim();
            const statusDiv = document.getElementById('clienteBuscaStatus');
            
            // Clear previous timeout
            clearTimeout(buscaClienteTimeout);
            
            // Wait for user to finish typing (500ms delay)
            if (telefone.length >= 10) {
                buscaClienteTimeout = setTimeout(() => {
                    buscarClienteReserva(telefone);
                }, 500);
            } else {
                statusDiv.style.display = 'none';
            }
        });
        
        // Function to search client for reservation
        async function buscarClienteReserva(telefone) {
            const statusDiv = document.getElementById('clienteBuscaStatus');
            const nomeField = document.getElementById('nomeReserva');
            const emailField = document.getElementById('emailReserva');
            
            if (!telefone || telefone.length < 10) {
                return;
            }
            
            statusDiv.style.display = 'block';
            statusDiv.className = 'form-text text-muted';
            statusDiv.textContent = 'Buscando cliente...';
            
            try {
                const url = new URL('mvc/ajax/clientes_cardapio_online.php', window.location.origin);
                url.searchParams.set('action', 'buscar_por_telefone');
                url.searchParams.set('tenant_id', <?php echo $tenantId; ?>);
                url.searchParams.set('telefone', telefone);
                
                const response = await fetch(url.toString());
                
                if (!response.ok) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }
                
                const data = await response.json();
                
                if (data.success && data.cliente) {
                    // Fill form fields with client data
                    if (data.cliente.nome && data.cliente.nome !== 'Cliente') {
                        nomeField.value = data.cliente.nome;
                    }
                    if (data.cliente.email) {
                        emailField.value = data.cliente.email;
                    }
                    
                    statusDiv.className = 'form-text text-success';
                    statusDiv.innerHTML = '✅ Cliente encontrado: ' + (data.cliente.nome || 'Cliente cadastrado');
                    
                    // Hide status after 3 seconds
                    setTimeout(() => {
                        statusDiv.style.display = 'none';
                    }, 3000);
                } else {
                    statusDiv.className = 'form-text text-info';
                    statusDiv.textContent = 'ℹ️ Cliente não encontrado. Preencha os dados para cadastrar.';
                    
                    // Hide status after 3 seconds
                    setTimeout(() => {
                        statusDiv.style.display = 'none';
                    }, 3000);
                }
            } catch (error) {
                console.error('Erro ao buscar cliente:', error);
                statusDiv.className = 'form-text text-danger';
                statusDiv.textContent = '❌ Erro ao buscar cliente';
                
                // Hide status after 3 seconds
                setTimeout(() => {
                    statusDiv.style.display = 'none';
                }, 3000);
            }
        }
        
        // Reservation form
        document.getElementById('reservationForm').addEventListener('submit', function(e) {
            e.preventDefault();
            
            // Get form values
            const dataReserva = document.getElementById('dataReserva').value;
            const horaReserva = document.getElementById('horaReserva').value;
            const nome = document.getElementById('nomeReserva').value.trim();
            const celular = document.getElementById('celularReserva').value.trim();
            
            // Validate required fields
            if (!dataReserva) {
                Swal.fire({
                    icon: 'error',
                    title: 'Campo obrigatório',
                    text: 'Por favor, selecione a data da reserva.'
                });
                return;
            }
            
            if (!horaReserva) {
                Swal.fire({
                    icon: 'error',
                    title: 'Campo obrigatório',
                    text: 'Por favor, selecione a hora da reserva.'
                });
                return;
            }
            
            if (!nome) {
                Swal.fire({
                    icon: 'error',
                    title: 'Campo obrigatório',
                    text: 'Por favor, informe seu nome.'
                });
                return;
            }
            
            if (!celular) {
                Swal.fire({
                    icon: 'error',
                    title: 'Campo obrigatório',
                    text: 'Por favor, informe seu número de celular.'
                });
                return;
            }
            
            const formData = {
                tenant_id: <?php echo $tenantId; ?>,
                filial_id: <?php echo $filialId; ?>,
                num_convidados: parseInt(document.getElementById('numConvidados').value) || 1,
                data_reserva: dataReserva,
                hora_reserva: horaReserva,
                nome: nome,
                email: document.getElementById('emailReserva').value.trim(),
                celular: celular,
                instrucoes: document.getElementById('instrucoesReserva').value.trim()
            };
            
            // Validate date is not in the past
            try {
                const reservaDateTime = new Date(formData.data_reserva + 'T' + formData.hora_reserva);
                
                // Check if date is valid
                if (isNaN(reservaDateTime.getTime())) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Data inválida',
                        text: 'Por favor, verifique a data e hora selecionadas.'
                    });
                    return;
                }
                
                const now = new Date();
                // Allow 5 minutes buffer for clock differences
                const buffer = 5 * 60 * 1000; // 5 minutes in milliseconds
                
                if (reservaDateTime.getTime() < (now.getTime() - buffer)) {
                    const dataFormatada = reservaDateTime.toLocaleString('pt-BR');
                    Swal.fire({
                        icon: 'error',
                        title: 'Data inválida',
                        text: 'Não é possível fazer reserva para data/hora no passado. Data selecionada: ' + dataFormatada
                    });
                    return;
                }
            } catch (error) {
                console.error('Erro ao validar data:', error);
                Swal.fire({
                    icon: 'error',
                    title: 'Erro de validação',
                    text: 'Erro ao validar a data da reserva. Por favor, tente novamente.'
                });
                return;
            }
            
            // Show loading
            const submitBtn = this.querySelector('button[type="submit"]');
            const originalText = submitBtn.textContent;
            submitBtn.disabled = true;
            submitBtn.textContent = 'Enviando...';
            
            fetch('mvc/ajax/reservas_online.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(formData)
            })
            .then(async response => {
                const contentType = response.headers.get('content-type');
                if (!contentType || !contentType.includes('application/json')) {
                    const text = await response.text();
                    console.error('Resposta não é JSON:', text);
                    throw new Error('Resposta do servidor não é JSON válido');
                }
                return response.json();
            })
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Reserva enviada!',
                        text: data.message || 'Sua reserva foi enviada com sucesso. Aguarde a confirmação do estabelecimento.',
                        confirmButtonText: 'OK'
                    }).then(() => {
                        // Reset form
                        document.getElementById('reservationForm').reset();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Erro ao enviar reserva',
                        text: data.message || 'Ocorreu um erro ao processar sua reserva. Tente novamente.'
                    });
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire({
                    icon: 'error',
                    title: 'Erro de conexão',
                    text: error.message || 'Não foi possível conectar ao servidor. Verifique sua conexão e tente novamente.'
                });
            })
            .finally(() => {
                submitBtn.disabled = false;
                submitBtn.textContent = originalText;
            });
        });
        
        // Close sidebar when clicking outside
        document.getElementById('sidebarOverlay').addEventListener('click', function() {
            toggleSidebar();
        });
        
        // Initialize cart UI
        updateCartUI();
        
        // Add click event to product cards to add directly to cart
        // Only for cards that don't have their own event listener (original products container)
        document.addEventListener('click', function(e) {
            const productCard = e.target.closest('.product-card');
            // Only trigger if clicking on the card itself, not on buttons or their children
            // Skip if the event was already handled (stopPropagation was called)
            if (productCard && !e.target.closest('button') && !e.defaultPrevented) {
                // Check if this card is in the original products container (not category products)
                const isInCategoryProducts = productCard.closest('#categoryProductsContainer');
                if (isInCategoryProducts) {
                    // Skip - this card has its own listener
                    return;
                }
                
                // Get product data from data attributes
                const productId = productCard.getAttribute('data-product-id');
                const productDataStr = productCard.getAttribute('data-product-data');
                
                if (productId && productDataStr) {
                    try {
                        const produtoData = JSON.parse(productDataStr);
                        
                        // Disparar evento ViewContent do pixel antes de adicionar ao carrinho
                        const productPrice = parseFloat(produtoData.preco_normal) || 0;
                        const productCategory = produtoData.categoria_nome || 'Geral';
                        
                        trackPixelEvent('ViewContent', {
                            content_name: produtoData.nome,
                            content_category: productCategory,
                            content_ids: [produtoData.id.toString()],
                            value: productPrice
                        });
                        
                        // Add directly to cart when clicking on the card
                        addToCart(produtoData);
                    } catch (error) {
                        console.error('Error parsing product data:', error);
                    }
                }
            }
        });
        
        // ============================================
        // CAROUSEL FUNCTIONS - Implementação SIMPLES com slides
        // ============================================
        const slideIndex = {
            maisVendidos: 0,
            promocoes: 0
        };
        
        function changeSlide(carouselId, direction) {
            const sliderId = carouselId === 'maisVendidos' ? 'sliderMaisVendidos' : 'sliderPromocoes';
            const slider = document.getElementById(sliderId);
            if (!slider) return;
            
            const slides = slider.querySelectorAll('.carousel-slide');
            if (slides.length === 0) return;
            
            const currentIndex = slideIndex[carouselId] || 0;
            let newIndex = currentIndex + direction;
            
            if (newIndex < 0) newIndex = slides.length - 1;
            if (newIndex >= slides.length) newIndex = 0;
            
            slides[currentIndex].classList.remove('active');
            slides[newIndex].classList.add('active');
            
            slideIndex[carouselId] = newIndex;
            
            // Atualizar contador
            const counterId = carouselId === 'maisVendidos' ? 'currentMaisVendidos' : 'currentPromocoes';
            const counter = document.getElementById(counterId);
            if (counter) {
                counter.textContent = newIndex + 1;
            }
        }
        
        // ============================================
        // CATEGORY NAVIGATION FUNCTIONS
        // ============================================
        const produtosPorCategoriaData = <?php echo json_encode($produtosPorCategoria, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
        
        function openCategory(categoriaNome) {
            console.log('openCategory called with:', categoriaNome);
            
            // Hide categories grid
            const categoriesGrid = document.getElementById('categoriesGrid');
            const categoryProductsSection = document.getElementById('categoryProductsSection');
            const categoryProductsTitle = document.getElementById('categoryProductsTitle');
            const categoryProductsContainer = document.getElementById('categoryProductsContainer');
            
            if (!categoriesGrid || !categoryProductsSection || !categoryProductsTitle || !categoryProductsContainer) {
                console.error('Required elements not found');
                return;
            }
            
            // Hide carousels and categories
            document.querySelectorAll('.carousel-section').forEach(section => {
                section.style.display = 'none';
            });
            categoriesGrid.style.display = 'none';
            
            // Show category products section
            categoryProductsSection.style.display = 'block';
            categoryProductsTitle.textContent = categoriaNome;
            
            // Clear container
            categoryProductsContainer.innerHTML = '';
            
            // Get products for this category
            console.log('produtosPorCategoriaData:', produtosPorCategoriaData);
            const produtos = produtosPorCategoriaData[categoriaNome] || [];
            console.log('Products for category:', produtos);
            
            // Render products
            if (produtos.length === 0) {
                categoryProductsContainer.innerHTML = '<p class="text-center text-muted mt-4">Nenhum produto encontrado nesta categoria.</p>';
                return;
            }
            
            produtos.forEach(produto => {
                try {
                    const produtoCard = document.createElement('div');
                    produtoCard.className = 'product-card';
                    produtoCard.setAttribute('data-product-id', produto.id);
                    produtoCard.setAttribute('data-product-data', JSON.stringify(produto));
                    produtoCard.style.cursor = 'pointer';
                    
                    const produtoNome = (produto.nome || '').replace(/'/g, "&#39;").replace(/"/g, "&quot;");
                    const produtoImagem = (produto.imagem || '').replace(/'/g, "&#39;").replace(/"/g, "&quot;");
                    const produtoDataEscaped = JSON.stringify(produto).replace(/\\/g, '\\\\').replace(/'/g, "&#39;").replace(/"/g, "&quot;");
                    const produtoDescricao = (produto.descricao || '').replace(/'/g, "&#39;").replace(/"/g, "&quot;");
                    const hasDescricao = produtoDescricao && produtoDescricao.trim().length > 0;
                    
                    if (hasDescricao) {
                        produtoCard.setAttribute('data-has-description', 'true');
                    }
                    
                    // Verificar se está em promoção
                    const emPromocao = produto.em_promocao && produto.preco_promocional && parseFloat(produto.preco_promocional) > 0;
                    const precoExibir = emPromocao ? parseFloat(produto.preco_promocional) : parseFloat(produto.preco_normal || 0);
                    
                    const precoHtml = emPromocao 
                        ? `<div class="product-price-promo">
                             <span class="price-old">R$ ${parseFloat(produto.preco_normal || 0).toFixed(2).replace('.', ',')}</span>
                             <span class="price-new">R$ ${precoExibir.toFixed(2).replace('.', ',')}</span>
                           </div>`
                        : `<div class="product-price">R$ ${precoExibir.toFixed(2).replace('.', ',')}</div>`;
                    
                    const imagemHtml = produtoImagem 
                        ? `<img src="${produtoImagem}" alt="${produtoNome}" class="product-image" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                           <div class="product-image" style="display: none; align-items: center; justify-content: center; background: #f5f5f5;">
                               <i class="fas fa-image" style="font-size: 3rem; color: #ccc;"></i>
                           </div>`
                        : `<div class="product-image" style="display: flex; align-items: center; justify-content: center; background: #f5f5f5;">
                               <i class="fas fa-image" style="font-size: 3rem; color: #ccc;"></i>
                           </div>`;
                    
                    const tooltipHtml = hasDescricao 
                        ? `<div class="product-info-icon" onclick="event.stopPropagation(); toggleProductTooltip(this);">
                               <i class="fas fa-info"></i>
                           </div>
                           <div class="product-tooltip">${produtoDescricao}</div>`
                        : '';
                    
                    produtoCard.innerHTML = `
                        ${tooltipHtml}
                        ${imagemHtml}
                        <div class="product-info">
                            <div class="product-name">${produtoNome}</div>
                            ${precoHtml}
                            <button class="btn btn-primary btn-sm w-100 mt-2" onclick="event.stopPropagation(); personalizarProduto(${produto.id}, ${produtoDataEscaped})">
                                <i class="fas fa-edit"></i> Editar
                            </button>
                        </div>
                    `;
                    
                    // Add click event to add to cart (stopPropagation to prevent duplicate)
                    produtoCard.addEventListener('click', function(e) {
                        e.stopPropagation(); // Prevent the global listener from firing
                        if (!e.target.closest('button')) {
                            addToCart(produto);
                        }
                    });
                    
                    categoryProductsContainer.appendChild(produtoCard);
                } catch (error) {
                    console.error('Error rendering product:', error, produto);
                }
            });
            
            // Scroll to top
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        
        function closeCategory() {
            const categoriesGrid = document.getElementById('categoriesGrid');
            const categoryProductsSection = document.getElementById('categoryProductsSection');
            
            if (!categoriesGrid || !categoryProductsSection) return;
            
            // Show carousels and categories
            document.querySelectorAll('.carousel-section').forEach(section => {
                section.style.display = 'block';
            });
            categoriesGrid.style.display = 'grid';
            
            // Hide category products section
            categoryProductsSection.style.display = 'none';
            
            // Scroll to top
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        
        // Add click events to carousel product cards and category cards
        // Verificar status do pagamento quando usuário retorna do Asaas
        let paymentCheckAttempts = 0;
        const MAX_PAYMENT_CHECK_ATTEMPTS = 3; // Limitar tentativas
        
        async function checkPaymentStatusOnReturn(pedidoId) {
            if (!pedidoId) {
                // Limpar se não houver pedido ID
                localStorage.removeItem('pending_payment_order_id');
                localStorage.removeItem('pending_payment_url');
                localStorage.removeItem('pending_payment_return_url');
                return;
            }
            
            // Limitar tentativas para evitar loops infinitos
            if (paymentCheckAttempts >= MAX_PAYMENT_CHECK_ATTEMPTS) {
                console.log('Limite de tentativas de verificação de pagamento atingido. Limpando dados pendentes.');
                localStorage.removeItem('pending_payment_order_id');
                localStorage.removeItem('pending_payment_url');
                localStorage.removeItem('pending_payment_return_url');
                paymentCheckAttempts = 0;
                return;
            }
            
            try {
                console.log('Verificando status do pagamento para pedido:', pedidoId);
                paymentCheckAttempts++;
                
                const response = await fetch(`mvc/ajax/pedidos_online.php?action=check_payment_status&pedido_id=${pedidoId}`);
                
                // Se a resposta não for OK, limpar e parar
                if (!response.ok) {
                    console.log('Erro ao verificar status do pagamento. Limpando dados pendentes.');
                    localStorage.removeItem('pending_payment_order_id');
                    localStorage.removeItem('pending_payment_url');
                    localStorage.removeItem('pending_payment_return_url');
                    paymentCheckAttempts = 0;
                    return;
                }
                
                const result = await response.json();
                
                if (!result.success) {
                    // Se o pedido não foi encontrado ou houve erro, limpar e parar
                    if (result.message && (result.message.includes('não encontrado') || result.message.includes('não fornecido'))) {
                        console.log('Pedido não encontrado. Limpando dados pendentes.');
                        localStorage.removeItem('pending_payment_order_id');
                        localStorage.removeItem('pending_payment_url');
                        localStorage.removeItem('pending_payment_return_url');
                        paymentCheckAttempts = 0;
                        return;
                    }
                }
                
                if (result.success && result.status === 'paid') {
                    // Pagamento confirmado!
                    localStorage.removeItem('pending_payment_order_id');
                    localStorage.removeItem('pending_payment_url');
                    localStorage.removeItem('pending_payment_return_url');
                    paymentCheckAttempts = 0;
                    
                    // Limpar carrinho após pagamento confirmado
                    cart = [];
                    updateCart();
                    
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Pagamento Confirmado!',
                            text: 'Seu pedido foi confirmado com sucesso!',
                            confirmButtonText: 'OK'
                        });
                    } else {
                        showToast('Pagamento confirmado! Seu pedido foi confirmado com sucesso!', 'info');
                    }
                } else if (result.success && result.status === 'pending') {
                    // Ainda pendente, continuar verificando (mas limitado)
                    console.log('Pagamento ainda pendente, continuando verificação...');
                    setTimeout(() => {
                        checkPaymentStatusOnReturn(pedidoId);
                    }, 5000); // Verificar novamente em 5 segundos
                } else {
                    // Status desconhecido ou erro, limpar após algumas tentativas
                    if (paymentCheckAttempts >= MAX_PAYMENT_CHECK_ATTEMPTS) {
                        localStorage.removeItem('pending_payment_order_id');
                        localStorage.removeItem('pending_payment_url');
                        localStorage.removeItem('pending_payment_return_url');
                        paymentCheckAttempts = 0;
                    }
                }
            } catch (error) {
                console.error('Erro ao verificar status do pagamento:', error);
                // Em caso de erro, limpar após algumas tentativas
                if (paymentCheckAttempts >= MAX_PAYMENT_CHECK_ATTEMPTS) {
                    localStorage.removeItem('pending_payment_order_id');
                    localStorage.removeItem('pending_payment_url');
                    localStorage.removeItem('pending_payment_return_url');
                    paymentCheckAttempts = 0;
                }
            }
        }
        
        // Reorganizar slides do carrossel baseado no tamanho da tela
        function reorganizeCarouselSlides() {
            const isMobile = window.innerWidth < 768;
            const itemsPerSlide = isMobile ? 2 : 5;
            
            // Reorganizar Mais Vendidos
            const sliderMaisVendidos = document.getElementById('sliderMaisVendidos');
            if (sliderMaisVendidos) {
                reorganizeSlider(sliderMaisVendidos, itemsPerSlide, 'maisVendidos');
            }
            
            // Reorganizar Promoções
            const sliderPromocoes = document.getElementById('sliderPromocoes');
            if (sliderPromocoes) {
                reorganizeSlider(sliderPromocoes, itemsPerSlide, 'promocoes');
            }
        }
        
        function reorganizeSlider(slider, itemsPerSlide, carouselId) {
            // Coletar todos os itens de todos os slides existentes
            const existingSlides = slider.querySelectorAll('.carousel-slide');
            const allItems = [];
            
            existingSlides.forEach(slide => {
                const items = slide.querySelectorAll('.carousel-item-simple');
                items.forEach(item => {
                    allItems.push(item.cloneNode(true));
                });
            });
            
            if (allItems.length === 0) return;
            
            // Remover slides existentes
            existingSlides.forEach(slide => slide.remove());
            
            // Criar novos slides com a quantidade correta de itens
            const totalSlides = Math.ceil(allItems.length / itemsPerSlide);
            
            for (let i = 0; i < totalSlides; i++) {
                const slide = document.createElement('div');
                slide.className = 'carousel-slide' + (i === 0 ? ' active' : '');
                slide.setAttribute('data-slide', i);
                
                const startIndex = i * itemsPerSlide;
                const endIndex = Math.min(startIndex + itemsPerSlide, allItems.length);
                
                for (let j = startIndex; j < endIndex; j++) {
                    slide.appendChild(allItems[j]);
                }
                
                slider.appendChild(slide);
            }
            
            // Resetar índice do slide
            slideIndex[carouselId] = 0;
            
            // Atualizar contador
            const counterId = carouselId === 'maisVendidos' ? 'currentMaisVendidos' : 'currentPromocoes';
            const counter = document.getElementById(counterId);
            if (counter) {
                counter.textContent = '1';
            }
            
            // Atualizar total no contador
            const wrapper = slider.closest('.carousel-wrapper-simple');
            if (wrapper && totalSlides > 1) {
                const totalSpan = wrapper.querySelector('span:not([id])');
                if (totalSpan && totalSpan.textContent.includes('/')) {
                    totalSpan.textContent = '/ ' + totalSlides;
                }
            }
        }
        
        // Verificar se usuário retornou do pagamento Asaas
        document.addEventListener('DOMContentLoaded', function() {
            // Vindo da vitrine do GolPay (?produto=ID): abre o produto escolhido, igual a um clique no card.
            try {
                const pid = (new URLSearchParams(window.location.search).get('produto') || '').replace(/\D/g, '');
                if (pid) {
                    setTimeout(function() {
                        const card = document.querySelector('.product-card[data-product-id="' + pid + '"]');
                        if (card) { card.scrollIntoView({ block: 'center' }); card.click(); }
                    }, 600);
                }
            } catch (e) { /* sem deep link */ }
            // Garantir que o botão do carrinho apareça no desktop
            const cartButton = document.querySelector('.cart-button');
            if (cartButton && window.innerWidth >= 769) {
                cartButton.style.display = 'flex';
                cartButton.style.visibility = 'visible';
                cartButton.style.opacity = '1';
            }
            
            // Reorganizar carrosséis baseado no tamanho da tela
            reorganizeCarouselSlides();
            
            // Reorganizar quando a janela for redimensionada
            let resizeTimer;
            window.addEventListener('resize', function() {
                clearTimeout(resizeTimer);
                resizeTimer = setTimeout(reorganizeCarouselSlides, 250);
                
                // Garantir que o carrinho apareça no desktop após redimensionar
                if (cartButton && window.innerWidth >= 769) {
                    cartButton.style.display = 'flex';
                    cartButton.style.visibility = 'visible';
                    cartButton.style.opacity = '1';
                }
            });
            
            // Verificar se há pedido pendente de pagamento
            const pendingOrderId = localStorage.getItem('pending_payment_order_id');
            if (pendingOrderId) {
                // Verificar se o pedido é recente (menos de 1 hora)
                const pendingOrderTimestamp = localStorage.getItem('pending_payment_timestamp');
                const now = Date.now();
                const oneHour = 60 * 60 * 1000; // 1 hora em milissegundos
                
                if (pendingOrderTimestamp && (now - parseInt(pendingOrderTimestamp)) > oneHour) {
                    // Pedido muito antigo, limpar
                    console.log('Pedido pendente muito antigo. Limpando dados.');
                    localStorage.removeItem('pending_payment_order_id');
                    localStorage.removeItem('pending_payment_url');
                    localStorage.removeItem('pending_payment_return_url');
                    localStorage.removeItem('pending_payment_timestamp');
                } else {
                    console.log('Pedido pendente de pagamento detectado:', pendingOrderId);
                    
                    // Verificar status do pagamento apenas uma vez ao carregar
                    setTimeout(() => {
                        checkPaymentStatusOnReturn(pendingOrderId);
                    }, 2000); // Aguardar 2 segundos para garantir que a página carregou
                }
            }
            
            // Mais vendidos carousel
            const maisVendidosCards = document.querySelectorAll('#sliderMaisVendidos .product-card-carousel');
            maisVendidosCards.forEach(card => {
                card.addEventListener('click', function(e) {
                    e.stopPropagation(); // Prevent duplicate events
                    const productDataStr = card.getAttribute('data-product-data');
                    if (productDataStr) {
                        try {
                            const produtoData = JSON.parse(productDataStr);
                            addToCart(produtoData);
                        } catch (error) {
                            console.error('Error parsing product data:', error);
                        }
                    }
                });
            });
            
            // Promoções carousel
            const promocoesCards = document.querySelectorAll('#sliderPromocoes .product-card-carousel');
            promocoesCards.forEach(card => {
                card.addEventListener('click', function(e) {
                    e.stopPropagation(); // Prevent duplicate events
                    const productDataStr = card.getAttribute('data-product-data');
                    if (productDataStr) {
                        try {
                            const produtoData = JSON.parse(productDataStr);
                            addToCart(produtoData);
                        } catch (error) {
                            console.error('Error parsing product data:', error);
                        }
                    }
                });
            });
            
            // Category cards - add event listener as backup
            const categoryCards = document.querySelectorAll('.category-card');
            categoryCards.forEach(card => {
                card.addEventListener('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    const categoriaNome = card.getAttribute('data-category-name');
                    if (categoriaNome) {
                        console.log('Category card clicked:', categoriaNome);
                        openCategory(categoriaNome);
                    }
                });
            });
        });
    </script>

    <!-- Detalhe do produto -->
    <div class="mm-ov" id="mmOv" inert>
        <div class="mm-sheet" role="dialog" aria-modal="true" aria-labelledby="mmShName">
            <button type="button" class="mm-sh-close" id="mmShClose" aria-label="Fechar"><i class="ph-bold ph-x"></i></button>
            <div class="mm-sh-hero" id="mmShHero"></div>
            <div class="mm-sh-body" id="mmShBody"></div>
            <div class="mm-sh-foot">
                <div class="mm-qty">
                    <button type="button" id="mmQtyMinus" aria-label="Diminuir"><i class="ph-bold ph-minus"></i></button>
                    <span id="mmQty">1</span>
                    <button type="button" id="mmQtyPlus" aria-label="Aumentar"><i class="ph-bold ph-plus"></i></button>
                </div>
                <button type="button" class="mm-confirm" id="mmConfirm"><span>Adicionar</span><span id="mmConfirmTotal"></span></button>
            </div>
        </div>
    </div>

    <!-- Barra do pedido -->
    <button type="button" class="mm-cartbar" id="mmCartBar" onclick="toggleSidebar()">
        <span class="mm-cb-n" id="mmCbN">0</span>
        <span class="mm-cb-l"><i class="ph-fill ph-shopping-bag"></i>Ver pedido</span>
        <span id="mmCbTotal">R$ 0,00</span>
    </button>

    <script>
    (function () {
        const MM_CATS = <?php echo json_encode($mmCategorias, $mmJsonFlags); ?>;
        const MM_PROMO = <?php echo json_encode($mmPromocoes, $mmJsonFlags); ?>;
        const MM_TOP = <?php echo json_encode($mmMaisVendidos, $mmJsonFlags); ?>;
        const MM_URL = 'mvc/ajax/produtos_cardapio_online.php?action=buscar_produto&tenant_id=<?php echo (int)$tenantId; ?>&filial_id=<?php echo (int)$filialId; ?>&produto_id=';

        const $ = (id) => document.getElementById(id);
        const money = (v) => 'R$ ' + Number(v || 0).toFixed(2).replace('.', ',');
        const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

        if (!$('menuModern')) return;

        const byId = {};
        MM_CATS.forEach(c => c.produtos.forEach(p => { byId[p.id] = p; }));
        MM_PROMO.concat(MM_TOP).forEach(p => { if (!byId[p.id]) byId[p.id] = p; });

        /* Sugestões do carrinho: promoções, depois o que falta no pedido (bebida, porção, doce), depois os mais vendidos. */
        const GRUPOS_UPSELL = [
            { re: /bebida|refri|suco|cerveja|agua|drink/ },
            { re: /porc|acompanh|batata|entrada/ },
            { re: /doce|sobremesa|sorvete|sundae|pudim/ }
        ];
        window.mmSugestoes = function (limite) {
            const noCarrinho = new Set(cart.map(it => it.id));
            const catsNoCarrinho = cart.map(it => byId[it.id] ? norm(byId[it.id].categoria_nome) : '');
            const out = [];
            const poe = (p) => { if (p && !noCarrinho.has(p.id) && !out.some(o => o.id === p.id)) out.push(p); };
            MM_PROMO.forEach(poe);
            GRUPOS_UPSELL.forEach(g => {
                if (catsNoCarrinho.some(c => g.re.test(c))) return;
                const doTop = MM_TOP.find(p => g.re.test(norm(p.categoria_nome)) && !noCarrinho.has(p.id));
                if (doTop) { poe(doTop); return; }
                const cat = MM_CATS.find(c => g.re.test(norm(c.nome)) && c.produtos.some(p => !noCarrinho.has(p.id)));
                if (cat) poe(cat.produtos.find(p => !noCarrinho.has(p.id)));
            });
            MM_TOP.forEach(poe);
            return out.slice(0, limite || 3);
        };

        function preco(p) {
            const promo = p.em_promocao && p.preco_promocional > 0;
            return { promo, atual: promo ? p.preco_promocional : p.preco_normal, antigo: p.preco_normal };
        }
        function precoHtml(p) {
            const x = preco(p);
            return x.promo
                ? '<s>' + money(x.antigo) + '</s><span class="mm-new">' + money(x.atual) + '</span>'
                : money(x.atual);
        }
        // ilustração para produto sem foto (mesma regra do PHP: nome + categoria)
        function arteDe(p) {
            var t = (' ' + (p.categoria_nome || '') + ' ' + (p.nome || '') + ' ').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
            var regras = [
                ['pizza', ['pizza']],
                ['drink', ['suco', 'refri', 'coca', 'guarana', 'fanta', 'sprite', 'agua', 'cerveja', 'chopp', 'vinho', 'drink', 'bebida', 'limonada', 'energetico', 'cafe', 'shake', 'vitamina', 'long neck', 'lata', 'heineken', 'brahma', 'skol', 'antarctica', 'itaipava', 'pepsi', 'h2o', 'soda', 'caipirinha', 'batida']],
                ['cake', ['sobremesa', 'doce', 'sorvete', 'bolo', 'pudim', 'brownie', 'acai', 'torta', 'chocolate', 'mousse', 'picole', 'alfajor', 'bombom', 'trufa']],
                ['fries', ['batata', 'porcao', 'porcoes', 'frita', 'isca', 'onion', 'pastel', 'coxinha', 'salgado', 'nuggets', 'mandioca', 'polenta', 'adicional', 'acompanhamento']],
                ['burger', ['lanche', 'burger', 'hamburg', 'x-', 'xis', 'hot dog', 'hotdog', 'cachorro', 'sanduiche', 'combo', 'bauru', 'misto', 'pao', 'bacon', 'frango']]
            ];
            for (var i = 0; i < regras.length; i++) {
                for (var j = 0; j < regras[i][1].length; j++) { if (t.indexOf(regras[i][1][j]) !== -1) return 'assets/img/arte/' + regras[i][0] + '.svg'; }
            }
            return 'assets/img/arte/prato.svg';
        }
        function semFoto(p) { return '<div class="mm-noimg"><img class="mm-arte" src="' + arteDe(p) + '" alt="" loading="lazy"></div>'; }
        function imgHtml(p) {
            if (!p.imagem) return semFoto(p);
            window.__mmSemFoto = window.__mmSemFoto || {};
            window.__mmSemFoto[p.id] = semFoto(p);
            return '<img src="' + esc(p.imagem) + '" alt="" loading="lazy" onerror="this.outerHTML=window.__mmSemFoto[' + (+p.id || 0) + ']">';
        }

        /* ---------- lista ---------- */
        function cardHtml(p) {
            const x = preco(p);
            return '<div class="mm-card" data-pid="' + p.id + '">'
                + '<div class="mm-card-txt"><h4>' + esc(p.nome) + '</h4>'
                + (p.descricao ? '<p>' + esc(p.descricao) + '</p>' : '')
                + '<div class="mm-price">' + precoHtml(p) + '</div></div>'
                + '<div class="mm-card-img">' + imgHtml(p) + (x.promo ? '<span class="mm-tag">PROMO</span>' : '')
                + '<span class="mm-add" role="button" aria-label="Adicionar ao pedido"><i class="ph-bold ph-plus"></i></span></div></div>';
        }
        function miniHtml(p) {
            const x = preco(p);
            return '<div class="mm-mini" data-pid="' + p.id + '">'
                + '<div class="mm-card-img">' + imgHtml(p) + (x.promo ? '<span class="mm-tag">PROMO</span>' : '')
                + '<span class="mm-add" role="button" aria-label="Adicionar ao pedido"><i class="ph-bold ph-plus"></i></span></div>'
                + '<h4>' + esc(p.nome) + '</h4><div class="mm-price">' + precoHtml(p) + '</div></div>';
        }

        const nav = $('mmNav'), content = $('mmContent'), search = $('mmSearch');
        let current = null;

        function buildNav() {
            let html = '';
            if (MM_PROMO.length || MM_TOP.length) {
                html += '<button type="button" class="mm-chip fav" data-key="destaques"><span class="mm-chip-img"><i class="ph-fill ph-fire"></i></span><span class="mm-chip-label">Destaques</span></button>';
            }
            MM_CATS.forEach((c, i) => {
                const style = c.imagem ? ' style="background-image:url(\'' + esc(c.imagem).replace(/'/g, '%27') + '\')"' : '';
                html += '<button type="button" class="mm-chip" data-key="' + i + '"><span class="mm-chip-img"' + style + '>' + (c.imagem ? '' : '<i class="ph-duotone ph-fork-knife"></i>') + '</span><span class="mm-chip-label">' + esc(c.nome) + '</span></button>';
            });
            nav.innerHTML = html;
        }

        function carouselHtml(lista) {
            return '<div class="mm-carousel"><button type="button" class="mm-car-btn prev" aria-label="Anterior"><i class="ph-bold ph-caret-left"></i></button>'
                + '<div class="mm-hscroll mm-drag">' + lista.map(miniHtml).join('') + '</div>'
                + '<button type="button" class="mm-car-btn next" aria-label="Próximo"><i class="ph-bold ph-caret-right"></i></button></div>';
        }

        /* Carrossel em loop infinito: duplica a lista antes e depois e gira sozinho (pausa ao encostar/tocar). */
        const carrosseis = [];
        const SEM_ANIMACAO = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        function pararCarrosseis() { carrosseis.splice(0).forEach(fn => fn()); }
        function iniciarCarrossel(wrap) {
            const sc = wrap.querySelector('.mm-hscroll');
            const itens = Array.from(sc.children);
            if (!itens.length) return;
            const gap = parseFloat(getComputedStyle(sc).columnGap) || 12;
            const largura = itens.reduce((w, el) => w + el.offsetWidth + gap, 0);
            if (largura <= sc.clientWidth + 8) { wrap.querySelectorAll('.mm-car-btn').forEach(b => b.remove()); return; }

            const copia = (el) => { const c = el.cloneNode(true); c.setAttribute('aria-hidden', 'true'); return c; };
            const antes = document.createDocumentFragment();
            itens.forEach(el => antes.appendChild(copia(el)));
            const primeiroOriginal = itens[0];
            sc.insertBefore(antes, primeiroOriginal);
            itens.forEach(el => sc.appendChild(copia(el)));
            const volta = () => primeiroOriginal.offsetLeft - sc.firstElementChild.offsetLeft;
            let setW = volta();
            let pos = setW;
            sc.scrollLeft = pos;

            let preso = false, retomaEm = 0, visivel = true, raf = 0, ultimo = performance.now();
            const VELOCIDADE = 38; // px por segundo
            const pausar = (ms) => { retomaEm = performance.now() + ms; };
            const quadro = (agora) => {
                const dt = Math.min(agora - ultimo, 64) / 1000;
                ultimo = agora;
                if (visivel && !SEM_ANIMACAO && !preso && agora >= retomaEm) { pos += VELOCIDADE * dt; sc.scrollLeft = pos; }
                else pos = sc.scrollLeft;
                if (sc.scrollLeft >= setW * 2) { sc.scrollLeft -= setW; pos = sc.scrollLeft; }
                else if (sc.scrollLeft < 1) { sc.scrollLeft += setW; pos = sc.scrollLeft; }
                raf = requestAnimationFrame(quadro);
            };
            raf = requestAnimationFrame(quadro);

            const io = ('IntersectionObserver' in window) ? new IntersectionObserver(es => { visivel = es[0].isIntersecting; }) : null;
            if (io) io.observe(sc);
            sc.addEventListener('mouseenter', () => { preso = true; });
            sc.addEventListener('mouseleave', () => { preso = false; pausar(700); });
            sc.addEventListener('touchstart', () => { preso = true; }, { passive: true });
            const soltou = () => { preso = false; pausar(2500); };
            sc.addEventListener('touchend', soltou, { passive: true });
            sc.addEventListener('touchcancel', soltou, { passive: true });
            wrap._girar = (dir) => {
                const passo = (itens[0].offsetWidth + gap) * 2;
                pausar(3500);
                sc.scrollBy({ left: dir * passo, behavior: 'smooth' });
            };
            carrosseis.push(() => { cancelAnimationFrame(raf); if (io) io.disconnect(); });
        }

        function render(key) {
            pararCarrosseis();
            if (key === 'destaques') {
                let html = '';
                if (MM_PROMO.length) html += '<div class="mm-section"><div class="mm-title"><i class="ph-fill ph-tag" style="color:#e11d74"></i> Promoções do dia</div>' + carouselHtml(MM_PROMO) + '</div>';
                if (MM_TOP.length) html += '<div class="mm-section"><div class="mm-title"><i class="ph-fill ph-fire" style="color:#f08c00"></i> Mais vendidos</div>' + carouselHtml(MM_TOP) + '</div>';
                content.innerHTML = html;
                refreshBadges();
                content.querySelectorAll('.mm-carousel').forEach(iniciarCarrossel);
                return;
            }
            const c = MM_CATS[key];
            if (!c) { content.innerHTML = '<div class="mm-empty">Categoria indisponível.</div>'; return; }
            content.innerHTML = '<div class="mm-title">' + esc(c.nome) + ' <small>' + c.produtos.length + (c.produtos.length === 1 ? ' item' : ' itens') + '</small></div>'
                + '<div class="mm-grid">' + c.produtos.map(cardHtml).join('') + '</div>';
            refreshBadges();
        }

        function select(key, user) {
            current = String(key);
            nav.querySelectorAll('.mm-chip').forEach(b => b.classList.toggle('active', b.dataset.key === current));
            render(current === 'destaques' ? 'destaques' : parseInt(current, 10));
            const active = nav.querySelector('.mm-chip.active');
            if (active && active.scrollIntoView) active.scrollIntoView({ block: 'nearest', inline: 'center', behavior: user ? 'smooth' : 'auto' });
            if (user) {
                const top = $('menuModern').getBoundingClientRect().top + window.scrollY - 8;
                if (window.scrollY > top) window.scrollTo({ top: top, behavior: 'smooth' });
            }
        }

        nav.addEventListener('click', (e) => {
            const b = e.target.closest('.mm-chip');
            if (!b) return;
            search.value = '';
            select(b.dataset.key, true);
        });
        function qtdNoCarrinho(id) {
            return cart.reduce((n, it) => n + (it.id === id ? (it.quantity || 1) : 0), 0);
        }
        function pintarBotao(btn) {
            const card = btn.closest('[data-pid]');
            if (!card) return;
            const n = qtdNoCarrinho(parseInt(card.dataset.pid, 10));
            btn.innerHTML = n > 0 ? '<span class="n">' + n + '</span>' : '<i class="ph-bold ph-plus"></i>';
            btn.setAttribute('aria-label', n > 0 ? n + ' no pedido, adicionar mais' : 'Adicionar ao pedido');
        }
        function refreshBadges() {
            content.querySelectorAll('.mm-add').forEach(b => { if (!b.classList.contains('ok')) pintarBotao(b); });
        }
        function adicionarDireto(p, btn) {
            addToCart(p);
            btn.classList.add('ok');
            btn.innerHTML = '<i class="ph-bold ph-check"></i>';
            if (navigator.vibrate) { try { navigator.vibrate(12); } catch (e) {} }
            const bar = $('mmCartBar');
            bar.classList.remove('pop'); void bar.offsetWidth; bar.classList.add('pop');
            setTimeout(() => { btn.classList.remove('ok'); pintarBotao(btn); }, 650);
        }
        content.addEventListener('click', (e) => {
            const seta = e.target.closest('.mm-car-btn');
            if (seta) {
                const wrap = seta.closest('.mm-carousel');
                if (wrap && wrap._girar) wrap._girar(seta.classList.contains('next') ? 1 : -1);
                return;
            }
            const el = e.target.closest('[data-pid]');
            if (!el || !byId[el.dataset.pid]) return;
            const btn = e.target.closest('.mm-add');
            if (btn) { e.stopPropagation(); adicionarDireto(byId[el.dataset.pid], btn); return; }
            openSheet(byId[el.dataset.pid]);
        });

        search.addEventListener('input', () => {
            const q = norm(search.value.trim());
            pararCarrosseis();
            if (!q) { select(current || 'destaques'); return; }
            nav.querySelectorAll('.mm-chip').forEach(b => b.classList.remove('active'));
            const found = [];
            MM_CATS.forEach(c => c.produtos.forEach(p => { if (norm(p.nome).includes(q) || norm(p.descricao).includes(q) || norm(c.nome).includes(q)) found.push(p); }));
            content.innerHTML = '<div class="mm-title">Resultados <small>' + found.length + '</small></div>'
                + (found.length ? '<div class="mm-grid">' + found.map(cardHtml).join('') + '</div>' : '<div class="mm-empty"><i class="ph-duotone ph-magnifying-glass"></i>Nada encontrado para "' + esc(search.value.trim()) + '".</div>');
            refreshBadges();
        });

        /* ---------- detalhe do produto ---------- */
        const ov = $('mmOv'), body = $('mmShBody'), hero = $('mmShHero');
        const cache = {};
        let S = null;

        function unit() {
            if (!S) return 0;
            let v = preco(S.p).atual;
            S.ings.forEach(i => { if (i.sel && !i.orig) v += i.preco; });
            return v;
        }
        function refreshTotals() {
            $('mmQty').textContent = S.qty;
            $('mmQtyMinus').disabled = S.qty <= 1;
            $('mmConfirmTotal').textContent = money(unit() * S.qty);
        }
        function rowHtml(i, idx) {
            return '<label class="mm-row' + (i.orig && !i.sel ? ' off' : '') + '" data-i="' + idx + '"><span class="mm-row-name">' + esc(i.nome) + '</span>'
                + (!i.orig && i.preco > 0 ? '<span class="mm-row-price">+ ' + money(i.preco) + '</span>' : '')
                + '<input type="checkbox" class="mm-switch"' + (i.sel ? ' checked' : '') + '></label>';
        }
        function renderIngs() {
            const orig = S.ings.map((i, idx) => [i, idx]).filter(x => x[0].orig);
            const extra = S.ings.map((i, idx) => [i, idx]).filter(x => !x[0].orig);
            let html = '';
            if (orig.length) html += '<div class="mm-ing-h">Ingredientes <small>desligue para tirar</small></div>' + orig.map(x => rowHtml(x[0], x[1])).join('');
            if (extra.length) {
                const LIM = 6, many = extra.length > LIM;
                html += '<div class="mm-ing-h">Adicionais <small>ligue para incluir</small></div><div id="mmExtras">'
                    + extra.map((x, k) => (many && k >= LIM && !S.showAll ? '' : rowHtml(x[0], x[1]))).join('') + '</div>'
                    + (many && !S.showAll ? '<button type="button" class="mm-more" id="mmMore">Ver todos os adicionais (' + extra.length + ')</button>' : '');
            }
            body.querySelector('#mmIngs').innerHTML = html;
        }

        function openSheet(p) {
            S = { p: p, ings: [], qty: 1, showAll: false };
            const x = preco(p);
            hero.style.backgroundImage = p.imagem ? 'url("' + String(p.imagem).replace(/"/g, '%22') + '")' : '';
            hero.innerHTML = p.imagem ? '' : '<i class="ph-duotone ph-fork-knife"></i>';
            body.innerHTML = '<h3 id="mmShName">' + esc(p.nome) + '</h3>'
                + (p.descricao ? '<p class="mm-sh-desc">' + esc(p.descricao) + '</p>' : '')
                + '<div class="mm-sh-price">' + precoHtml(p) + '</div>'
                + '<div id="mmIngs"><div class="mm-skel"></div><div class="mm-skel"></div><div class="mm-skel"></div></div>';
            body.scrollTop = 0;
            refreshTotals();
            ov.inert = false;
            ov.classList.add('open');
            document.body.classList.add('mm-lock');
            try { trackPixelEvent('ViewContent', { content_name: p.nome, content_category: p.categoria_nome || '', content_ids: [String(p.id)], value: x.atual }); } catch (e) {}
            loadIngs(p);
        }

        async function loadIngs(p) {
            let data = cache[p.id];
            if (!data) {
                try {
                    const r = await fetch(MM_URL + encodeURIComponent(p.id));
                    const j = await r.json();
                    data = j && j.success ? j : { ingredientes: [], todos_ingredientes: [] };
                } catch (e) { data = { ingredientes: [], todos_ingredientes: [] }; }
                cache[p.id] = data;
            }
            if (!S || S.p.id !== p.id) return;
            const origIds = new Set((data.ingredientes || []).map(i => String(i.id)));
            // O servidor decide o que é adicional (marcação do dono ou regra automática); aqui só tiramos inativos e repetidos.
            const vistos = new Set();
            const extras = (data.todos_ingredientes || []).filter(i => {
                if (origIds.has(String(i.id)) || i.ativo === false) return false;
                const valor = parseFloat(i.preco_adicional || 0);
                if (i.oferecer_adicional_efetivo === false) return false;
                if (i.oferecer_adicional_efetivo === undefined && !(valor > 0) && String(i.tipo || '').toLowerCase() === 'complemento') return false;
                const chave = norm(i.nome) + '|' + valor;
                if (vistos.has(chave)) return false;
                vistos.add(chave);
                return true;
            });
            S.ings = (data.ingredientes || []).map(i => ({ id: Number(i.id), nome: i.nome, preco: parseFloat(i.preco_adicional || 0), orig: true, sel: true }))
                .concat(extras.map(i => ({ id: Number(i.id), nome: i.nome, preco: parseFloat(i.preco_adicional || 0), orig: false, sel: false })));
            if (S.ings.length) renderIngs(); else body.querySelector('#mmIngs').innerHTML = '';
            refreshTotals();
        }

        function closeSheet() {
            if (ov.contains(document.activeElement)) document.activeElement.blur();
            ov.classList.remove('open');
            ov.inert = true;
            document.body.classList.remove('mm-lock');
            S = null;
        }

        body.addEventListener('change', (e) => {
            const row = e.target.closest('.mm-row');
            if (!row || !S) return;
            const i = S.ings[parseInt(row.dataset.i, 10)];
            i.sel = e.target.checked;
            row.classList.toggle('off', i.orig && !i.sel);
            refreshTotals();
        });
        body.addEventListener('click', (e) => {
            if (e.target.id === 'mmMore' && S) { S.showAll = true; renderIngs(); }
        });
        $('mmQtyMinus').addEventListener('click', () => { if (S && S.qty > 1) { S.qty--; refreshTotals(); } });
        $('mmQtyPlus').addEventListener('click', () => { if (S && S.qty < 99) { S.qty++; refreshTotals(); } });
        $('mmShClose').addEventListener('click', closeSheet);
        ov.addEventListener('click', (e) => { if (e.target === ov) closeSheet(); });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && S) closeSheet(); });

        $('mmConfirm').addEventListener('click', () => {
            if (!S) return;
            const p = S.p;
            const adicionados = S.ings.filter(i => !i.orig && i.sel).map(i => ({ id: i.id, nome: i.nome, preco_adicional: i.preco }));
            const removidos = S.ings.filter(i => i.orig && !i.sel).map(i => ({ id: i.id, nome: i.nome, preco_adicional: i.preco }));
            const preco_final = unit();
            const existente = cart.find(it => it.id === p.id
                && JSON.stringify(it.ingredientes_adicionados || []) === JSON.stringify(adicionados)
                && JSON.stringify(it.ingredientes_removidos || []) === JSON.stringify(removidos)
                && (!it.observacao || !it.observacao.trim()));
            if (existente) existente.quantity += S.qty;
            else cart.push({ id: p.id, nome: p.nome, preco_normal: preco_final, quantity: S.qty, ingredientes_adicionados: adicionados, ingredientes_removidos: removidos, observacao: '' });
            try { trackPixelEvent('AddToCart', { content_name: p.nome, content_category: p.categoria_nome || 'Geral', content_ids: [String(p.id)], value: preco_final, num_items: S.qty }); } catch (e) {}
            updateCart();
            closeSheet();
            showToast('Adicionado ao pedido', 'success');
        });

        /* ---------- barra do pedido ---------- */
        function updateBar() {
            const n = cart.reduce((s, it) => s + (it.quantity || 1), 0);
            const total = cart.reduce((s, it) => s + parseFloat(it.preco_normal || 0) * (it.quantity || 1), 0);
            $('mmCbN').textContent = n;
            $('mmCbTotal').textContent = money(total);
            $('mmCartBar').classList.toggle('show', n > 0);
            document.body.classList.toggle('mm-has-cart', n > 0);
            refreshBadges();
        }
        const baseUpdateCartUI = window.updateCartUI;
        window.updateCartUI = function () { baseUpdateCartUI.apply(this, arguments); updateBar(); };

        buildNav();
        select(nav.querySelector('.mm-chip') ? nav.querySelector('.mm-chip').dataset.key : 0);
        window.updateCartUI();
    })();
    </script>
</body>
</html>
