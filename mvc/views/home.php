<?php
$config = \System\Config::getInstance();
$session = \System\Session::getInstance();
$router = \System\Router::getInstance();

// Carregar planos do banco de dados
$db = \System\Database::getInstance();
$planos = $db->fetchAll("SELECT * FROM planos ORDER BY preco_mensal ASC");

require_once __DIR__ . '/../../system/MarketplaceHelper.php';
try {
    $vitrine = array_slice(\System\MarketplaceHelper::restaurantes($db), 0, 6);
} catch (\Throwable $e) {
    $vitrine = [];
}
$nomeApp = \System\Tema::nomeApp();
$base = \System\Tema::baseUrl();
$urlRegistro = $base['url'] . 'index.php?view=register';

$recursosSistema = [
    ['mesa', 'Mesas, comandas e balcão', 'Abra e feche mesas e comandas, junte pedidos no mesmo atendimento e acompanhe tudo em tempo real, do salão à cozinha.'],
    ['scooter', 'Delivery e entregadores', 'Controle taxa por bairro ou distância, acompanhe o pedido do preparo até a entrega e saiba quanto cada entregador levou.'],
    ['phone', 'Cardápio online próprio', 'Seu cardápio digital com link e QR Code: o cliente pede pelo celular, escolhe adicionais e paga online, e o pedido cai direto no sistema.'],
    ['printer', 'Impressão automática na cozinha', 'Cada pedido sai sozinho na impressora certa: cozinha, bar ou balcão, com cupom no tamanho da sua bobina (58 ou 80 mm).'],
    ['offline', 'Funciona até sem internet', 'Instale como aplicativo no computador. Se a internet cair, os pedidos continuam sendo feitos e são enviados sozinhos quando ela voltar.'],
    ['grafico', 'Financeiro e caixa', 'Receitas, despesas, fluxo de caixa, contas a receber e pagamentos de funcionários, com relatórios prontos para o contador.'],
    ['estoque', 'Estoque e produtos', 'Cadastre produtos, adicionais e ingredientes, receba alerta de estoque baixo e organize o cardápio arrastando categorias.'],
    ['robo', 'Assistente de IA e WhatsApp', 'Um assistente que ajuda a lançar pedidos, consultar vendas e automatizar cobranças e avisos para seus clientes.'],
    ['nota', 'Clientes, fiado e nota fiscal', 'Histórico de cada cliente, vendas no fiado com cobrança e emissão de NFC-e nos planos que incluem o recurso.'],
];

$passos = [
    ['Crie sua conta', 'Cadastre seu estabelecimento em poucos minutos e escolha o plano. Você começa com período de teste gratuito.'],
    ['Monte o cardápio', 'Cadastre categorias, produtos e adicionais, ou importe o que você já tem. Ative o cardápio online com um clique.'],
    ['Comece a vender', 'Lance pedidos no salão, receba pelo celular do cliente e veja tudo sair automaticamente na cozinha.'],
];

$faq = [
    ['Como funciona o período de teste?', 'Oferecemos 7 dias de teste gratuito para todos os planos. Durante este período, você tem acesso completo a todas as funcionalidades do plano escolhido, sem compromisso de pagamento.'],
    ['Quais formas de pagamento são aceitas?', 'Aceitamos cartões de crédito (Visa, Mastercard, Elo), PIX, boleto bancário e débito automático. Todos os pagamentos são processados de forma segura através do Asaas.'],
    ['Posso alterar meu plano a qualquer momento?', 'Sim! Você pode fazer upgrade ou downgrade do seu plano a qualquer momento. As alterações são aplicadas imediatamente e os valores são ajustados proporcionalmente.'],
    ['Meus dados estão seguros?', 'Sim. Utilizamos criptografia SSL, backups automáticos e servidores seguros. Os dados de cada estabelecimento são isolados e nunca são compartilhados com outros.'],
    ['Que tipo de suporte vocês oferecem?', 'Oferecemos suporte por email para o plano Starter, WhatsApp para Professional, suporte prioritário para Business e suporte dedicado 24/7 para Enterprise.'],
    ['O sistema funciona em celular e tablet?', 'Sim! O sistema é responsivo e funciona em smartphones, tablets e computadores. No computador você ainda pode instalá-lo como aplicativo e continuar fazendo pedidos mesmo sem internet.'],
    ['Preciso de uma impressora especial para a cozinha?', 'Não. Funciona com impressoras térmicas comuns, de 58 ou 80 mm, ligadas a um computador. Você pode ter várias impressoras (cozinha, bar, balcão) e escolher o que cada uma imprime.'],
];

// ---- SEO: dados estruturados (JSON-LD) ----
$ofertas = [];
foreach ($planos as $pl) {
    $ofertas[] = [
        '@type' => 'Offer',
        'name' => 'Plano ' . $pl['nome'],
        'price' => number_format((float)$pl['preco_mensal'], 2, '.', ''),
        'priceCurrency' => 'BRL',
        'availability' => 'https://schema.org/InStock',
        'url' => $urlRegistro . '&plan=' . (int)$pl['id'],
    ];
}
\System\Tema::seo(['jsonld' => array_values(array_filter([
    [
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        'name' => $nomeApp,
        'url' => $base['url'],
        'logo' => $base['url'] . 'assets/img/pwa/icon-512.png',
    ],
    [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => $nomeApp,
        'url' => $base['url'],
        'inLanguage' => 'pt-BR',
    ],
    [
        '@context' => 'https://schema.org',
        '@type' => 'SoftwareApplication',
        'name' => $nomeApp,
        'applicationCategory' => 'BusinessApplication',
        'operatingSystem' => 'Web, Windows, Android, iOS',
        'description' => 'Sistema de gestão para restaurantes, lanchonetes e delivery: pedidos, mesas e comandas, cardápio online, impressão automática, financeiro, estoque e relatórios.',
        'inLanguage' => 'pt-BR',
        'featureList' => array_column($recursosSistema, 1),
        'offers' => $ofertas ? ['@type' => 'AggregateOffer', 'priceCurrency' => 'BRL', 'lowPrice' => $ofertas[0]['price'], 'highPrice' => end($ofertas)['price'], 'offerCount' => count($ofertas), 'offers' => $ofertas] : null,
    ],
    [
        '@context' => 'https://schema.org',
        '@type' => 'FAQPage',
        'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]], $faq),
    ],
]))]);

$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');

// nomes legíveis (com acento) dos recursos de cada plano
$nomesRecursos = [
    'backup_diario' => 'Backup diário', 'emissao_nfe' => 'Emissão de NFC-e', 'suporte_email' => 'Suporte por e-mail',
    'suporte_whatsapp' => 'Suporte por WhatsApp', 'suporte_prioritario' => 'Suporte prioritário', 'suporte_24_7' => 'Suporte 24/7',
    'chatbot_vendas' => 'Chatbot de vendas', 'chatbot_cobranca' => 'Chatbot de cobrança', 'relatorios_basicos' => 'Relatórios básicos',
    'relatorios_avancados' => 'Relatórios avançados', 'api_acesso' => 'Acesso à API', 'multi_filiais' => 'Várias filiais',
    'cardapio_online' => 'Cardápio online', 'integracao_pagamentos' => 'Pagamentos online',
];
$rotuloRecurso = fn($k) => $nomesRecursos[$k] ?? ucfirst(str_replace('_', ' ', (string)$k));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $h($nomeApp); ?> · Sistema de gestão para restaurantes, lanchonetes e delivery</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body class="home">
    <a class="visually-hidden-focusable lp-skip" href="#conteudo">Ir para o conteúdo</a>

    <header class="lp-nav">
        <nav class="container d-flex align-items-center justify-content-between" aria-label="Principal">
            <a class="lp-brand" href="<?php echo $h($base['raiz']); ?>" aria-label="<?php echo $h($nomeApp); ?> – página inicial">
                <span class="lp-brand-mark" aria-hidden="true"><i class="ph-bold ph-fork-knife"></i></span>
                <span><?php echo $h($nomeApp); ?></span>
            </a>
            <ul class="lp-links list-unstyled mb-0 d-none d-lg-flex">
                <li><a href="<?php echo $router->url('restaurantes'); ?>">Restaurantes</a></li>
                <li><a href="#recursos">Recursos</a></li>
                <li><a href="#como-funciona">Como funciona</a></li>
                <li><a href="#planos">Planos</a></li>
                <li><a href="#faq">Dúvidas</a></li>
            </ul>
            <div class="d-flex align-items-center gap-2">
                <a class="btn btn-lp-ghost" href="<?php echo $router->url('login'); ?>">Entrar</a>
                <a class="btn btn-lp d-none d-sm-inline-flex" href="#planos">Testar grátis</a>
            </div>
        </nav>
    </header>

    <main id="conteudo">
        <section class="lp-hero">
            <div class="container">
                <div class="row align-items-center gy-5 gx-lg-5">
                    <div class="col-lg-6">
                        <span class="lp-chip"><i class="ph-bold ph-lightning"></i> Pedidos, cozinha e caixa no mesmo lugar</span>
                        <h1 class="lp-title">Sistema de gestão para <em>restaurantes, lanchonetes</em> e delivery</h1>
                        <p class="lp-lead">Receba pedidos no salão e pelo cardápio online, imprima na cozinha automaticamente e controle o caixa. Funciona no computador, no tablet e no celular, e até sem internet.</p>
                        <div class="d-flex flex-column flex-sm-row gap-3 mt-4">
                            <a href="#planos" class="btn btn-lp btn-lp-lg"><i class="ph-bold ph-rocket-launch me-2"></i>Começar teste grátis</a>
                            <a href="#recursos" class="btn btn-lp-outline btn-lp-lg">Ver o que o sistema faz</a>
                        </div>
                        <ul class="lp-checks list-unstyled mt-4 mb-0">
                            <li><i class="ph-bold ph-check-circle"></i> 7 dias de teste, sem compromisso</li>
                            <li><i class="ph-bold ph-check-circle"></i> Cardápio online com QR Code</li>
                            <li><i class="ph-bold ph-check-circle"></i> Impressão automática na cozinha</li>
                        </ul>
                    </div>
                    <div class="col-lg-6">
                        <div class="lp-visual">
                            <!-- ilustração da tela de pedido (HTML/CSS) cercada de pratos -->
                            <div class="lp-mock" role="img" aria-label="Exemplo da tela de novo pedido com produtos, categorias e o painel do pedido">
                                <div class="lp-mock-main">
                                    <div class="lp-mock-top"><b>Novo pedido</b><span>Mesa 4</span></div>
                                    <div class="lp-mock-pills"><i class="on">Todos</i><i>Lanches</i><i>Bebidas</i><i>Porções</i></div>
                                    <div class="lp-mock-grid">
                                        <div><img src="assets/img/arte/burger.svg" alt=""><b>X-Burger</b><em>R$ 28,00</em></div>
                                        <div><img src="assets/img/arte/fries.svg" alt=""><b>Batata média</b><em>R$ 18,00</em></div>
                                        <div><img src="assets/img/arte/drink.svg" alt=""><b>Suco natural</b><em>R$ 9,00</em></div>
                                        <div><img src="assets/img/arte/pizza.svg" alt=""><b>Pizza fatia</b><em>R$ 14,00</em></div>
                                    </div>
                                </div>
                                <div class="lp-mock-side">
                                    <b>Meu pedido</b>
                                    <div class="row-i"><span>2× X-Burger</span><em>R$ 56,00</em></div>
                                    <div class="row-i"><span>1× Suco natural</span><em>R$ 9,00</em></div>
                                    <div class="tot"><span>Total</span><em>R$ 65,00</em></div>
                                    <div class="btn-fake"><i class="ph-bold ph-printer"></i> Enviar para cozinha</div>
                                </div>
                            </div>
                            <img class="lp-float lp-f1" src="assets/img/arte/burger.svg" alt="" width="120" height="120">
                            <img class="lp-float lp-f2" src="assets/img/arte/drink.svg" alt="" width="104" height="104">
                            <img class="lp-float lp-f3" src="assets/img/arte/cake.svg" alt="" width="96" height="96">
                            <div class="lp-chipcard lp-c1"><span class="dot"></span><div><b>Novo pedido #214</b><small>Mesa 4 · agora</small></div></div>
                            <div class="lp-chipcard lp-c2"><i class="ph-bold ph-printer"></i><div><b>Impresso na cozinha</b><small>há 2 segundos</small></div></div>
                            <div class="lp-chipcard lp-c3"><i class="ph-bold ph-check-circle"></i><div><b>Pix recebido</b><small>R$ 65,00</small></div></div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="lp-who" aria-label="Para quem é">
            <div class="container">
                <p class="lp-who-title">Feito para quem vive de servir bem</p>
                <ul class="lp-who-list list-unstyled">
                    <li><img src="assets/img/arte/burger.svg" alt="" width="64" height="64" loading="lazy"><span>Hamburguerias</span></li>
                    <li><img src="assets/img/arte/pizza.svg" alt="" width="64" height="64" loading="lazy"><span>Pizzarias</span></li>
                    <li><img src="assets/img/arte/fries.svg" alt="" width="64" height="64" loading="lazy"><span>Lanchonetes e petiscos</span></li>
                    <li><img src="assets/img/arte/drink.svg" alt="" width="64" height="64" loading="lazy"><span>Bares e sucos</span></li>
                    <li><img src="assets/img/arte/cake.svg" alt="" width="64" height="64" loading="lazy"><span>Confeitarias e açaí</span></li>
                    <li><img src="assets/img/arte/prato.svg" alt="" width="64" height="64" loading="lazy"><span>Restaurantes</span></li>
                </ul>
            </div>
        </section>

        <?php if ($vitrine): ?>
        <section id="restaurantes" class="lp-section lp-alt" aria-labelledby="vitrineTitulo">
            <div class="container">
                <div class="lp-head">
                    <h2 id="vitrineTitulo">Restaurantes que já usam o <?php echo $h($nomeApp); ?></h2>
                    <p>Veja o cardápio, o horário e onde ficam. É assim que seus clientes vão encontrar você.</p>
                </div>
                <div class="rs-grid">
                    <?php foreach ($vitrine as $r) { include __DIR__ . '/components/restaurante_card.php'; } ?>
                </div>
                <div class="text-center mt-4">
                    <a class="btn btn-lp-outline btn-lp-lg" href="<?php echo $router->url('restaurantes'); ?>">Ver todos os restaurantes <i class="ph-bold ph-arrow-right ms-2"></i></a>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <section class="lp-facts" aria-label="Em números">
            <div class="container">
                <ul class="list-unstyled">
                    <li><b>7 dias</b><span>de teste grátis, sem compromisso</span></li>
                    <li><b>58 e 80 mm</b><span>impressoras térmicas comuns</span></li>
                    <li><b>Salão e delivery</b><span>mesas, comandas e entregas juntos</span></li>
                    <li><b>Sem internet</b><span>os pedidos não se perdem</span></li>
                </ul>
            </div>
        </section>

        <section id="recursos" class="lp-section">
            <div class="container">
                <div class="lp-head">
                    <span class="lp-eyebrow">Recursos</span>
                    <h2>Tudo o que seu restaurante precisa, em um só lugar</h2>
                    <p>Do pedido na mesa ao fechamento do caixa, sem planilhas e sem trocar de programa.</p>
                </div>
                <div class="bento">
                    <article class="bento-card bento-lg bento-dark">
                        <div>
                            <span class="bento-tag"><i class="fas fa-store"></i> Cardápio online</span>
                            <h3>Seu cardápio digital, com link e QR Code</h3>
                            <p>O cliente pede pelo celular, escolhe adicionais e paga online. O pedido cai direto no sistema, sem digitar nada.</p>
                            <ul class="bento-list"><li>QR Code para a mesa e para o balcão</li><li>Pagamento online e na entrega</li><li>Ofertas e mais vendidos em destaque</li></ul>
                        </div>
                        <img src="assets/img/arte/phone.svg" alt="" width="190" height="190" loading="lazy">
                    </article>
                    <article class="bento-card bento-lg bento-brand">
                        <div>
                            <span class="bento-tag"><i class="fas fa-print"></i> Impressão automática</span>
                            <h3>O pedido sai sozinho na cozinha</h3>
                            <p>Cozinha, bar e balcão recebem só o que é deles, no tamanho da sua bobina. Sem ninguém avisar ninguém.</p>
                            <ul class="bento-list"><li>Várias impressoras, uma por setor</li><li>Se a impressora cair, o pedido espera na fila</li><li>Reimpressão com um clique</li></ul>
                        </div>
                        <img src="assets/img/arte/printer.svg" alt="" width="190" height="190" loading="lazy">
                    </article>
                    <article class="bento-card bento-md"><img src="assets/img/arte/mesa.svg" alt="" width="76" height="76" loading="lazy"><h3>Mesas, comandas e balcão</h3><p>Abra e feche mesas e comandas, junte pedidos no mesmo atendimento e acompanhe do salão à cozinha em tempo real.</p></article>
                    <article class="bento-card bento-md"><img src="assets/img/arte/scooter.svg" alt="" width="76" height="76" loading="lazy"><h3>Delivery e entregadores</h3><p>Taxa por bairro ou distância, acompanhamento do preparo até a entrega e quanto cada entregador levou.</p></article>
                    <article class="bento-card bento-md"><img src="assets/img/arte/offline.svg" alt="" width="76" height="76" loading="lazy"><h3>Funciona até sem internet</h3><p>Instale no computador. Se a internet cair, os pedidos continuam e são enviados sozinhos quando ela voltar.</p></article>
                    <article class="bento-card bento-md"><img src="assets/img/arte/grafico.svg" alt="" width="76" height="76" loading="lazy"><h3>Financeiro e caixa</h3><p>Receitas, despesas, fluxo de caixa, contas a receber e relatórios prontos para o contador.</p></article>
                    <article class="bento-card bento-md"><img src="assets/img/arte/estoque.svg" alt="" width="76" height="76" loading="lazy"><h3>Estoque e produtos</h3><p>Produtos, adicionais e ingredientes, alerta de estoque baixo e categorias organizadas arrastando.</p></article>
                    <article class="bento-card bento-md"><img src="assets/img/arte/nota.svg" alt="" width="76" height="76" loading="lazy"><h3>Clientes, fiado e nota fiscal</h3><p>Histórico de cada cliente, vendas no fiado com cobrança e emissão de NFC-e nos planos que incluem.</p></article>
                    <article class="bento-card bento-wide bento-dark">
                        <img src="assets/img/arte/robo.svg" alt="" width="120" height="120" loading="lazy">
                        <div>
                            <span class="bento-tag"><i class="fas fa-magic"></i> Assistente de IA e WhatsApp</span>
                            <h3>Um ajudante que não tira folga</h3>
                            <p>Ajuda a lançar pedidos, consultar vendas e automatiza cobranças e avisos para os seus clientes.</p>
                        </div>
                    </article>
                </div>
            </div>
        </section>

        <section id="como-funciona" class="lp-section lp-alt">
            <div class="container">
                <div class="lp-head">
                    <span class="lp-eyebrow">Como funciona</span>
                    <h2>Comece a vender em três passos</h2>
                </div>
                <ol class="row g-4 list-unstyled lp-steps">
                    <?php foreach ($passos as $i => $p): ?>
                        <li class="col-md-4">
                            <div class="lp-step h-100">
                                <span class="lp-num"><?php echo $i + 1; ?></span>
                                <h3><?php echo $h($p[0]); ?></h3>
                                <p><?php echo $h($p[1]); ?></p>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </section>

        <section id="planos" class="lp-section">
            <div class="container">
                <div class="lp-head">
                    <span class="lp-eyebrow">Planos</span>
                    <h2>Escolha o plano ideal para o seu negócio</h2>
                    <p>Planos flexíveis, do pequeno balcão às redes com várias filiais. Troque de plano quando quiser.</p>
                </div>

                <div class="text-center mb-4">
                    <div class="btn-group lp-period" role="group" aria-label="Periodicidade">
                        <input type="radio" class="btn-check" name="periodicidade" id="mensal" value="mensal" checked>
                        <label class="btn btn-outline-primary" for="mensal">Mensal</label>
                        <input type="radio" class="btn-check" name="periodicidade" id="semestral" value="semestral">
                        <label class="btn btn-outline-primary" for="semestral">Semestral <span class="badge bg-success">-10%</span></label>
                        <input type="radio" class="btn-check" name="periodicidade" id="anual" value="anual">
                        <label class="btn btn-outline-primary" for="anual">Anual <span class="badge bg-success">-20%</span></label>
                    </div>
                </div>

                <div class="row g-4 justify-content-center">
                    <?php foreach ($planos as $index => $plano): ?>
                        <div class="col-lg-3 col-md-6">
                            <div class="pricing-card h-100 <?php echo $index == 1 ? 'featured' : ''; ?>" data-plan-id="<?php echo (int)$plano['id']; ?>">
                                <?php if ($index == 1): ?><span class="lp-pop">Mais popular</span><?php endif; ?>
                                <?php if (isset($plano['trial_days']) && $plano['trial_days'] > 0): ?>
                                    <span class="lp-trial"><i class="ph-bold ph-gift me-1"></i><?php echo (int)$plano['trial_days']; ?> dias grátis</span>
                                <?php endif; ?>
                                <h3 class="plan-name"><?php echo $h($plano['nome']); ?></h3>
                                <div class="plan-price" data-base-price="<?php echo $h($plano['preco_mensal']); ?>">
                                    R$ <span class="price-value"><?php echo number_format($plano['preco_mensal'], 2, ',', '.'); ?></span>
                                </div>
                                <div class="plan-period">
                                    <span class="period-text">por mês</span>
                                    <div class="discount-info" style="display: none;">
                                        <small class="text-success"><span class="original-price"></span> <span class="discount-amount"></span></small>
                                    </div>
                                </div>
                                <ul class="plan-features">
                                    <li><i class="ph-bold ph-check"></i> <?php echo $plano['max_mesas'] == -1 ? 'Mesas ilimitadas' : $plano['max_mesas'] . ' mesas'; ?></li>
                                    <li><i class="ph-bold ph-check"></i> <?php echo $plano['max_usuarios'] == -1 ? 'Usuários ilimitados' : $plano['max_usuarios'] . ' usuários'; ?></li>
                                    <li><i class="ph-bold ph-check"></i> <?php echo $plano['max_produtos'] == -1 ? 'Produtos ilimitados' : $plano['max_produtos'] . ' produtos'; ?></li>
                                    <li><i class="ph-bold ph-check"></i> <?php echo $plano['max_pedidos_mes'] == -1 ? 'Pedidos ilimitados' : number_format($plano['max_pedidos_mes'], 0, ',', '.') . ' pedidos/mês'; ?></li>
                                    <?php if ($plano['max_filiais'] > 0): ?>
                                        <li><i class="ph-bold ph-check"></i> <?php echo (int)$plano['max_filiais']; ?> <?php echo (int)$plano['max_filiais'] === 1 ? 'filial' : 'filiais'; ?></li>
                                    <?php elseif ($plano['max_filiais'] == -1): ?>
                                        <li><i class="ph-bold ph-check"></i> Filiais ilimitadas</li>
                                    <?php else: ?>
                                        <li class="off"><i class="ph-bold ph-x"></i> Sem filiais</li>
                                    <?php endif; ?>
                                    <?php
                                    $recursos = json_decode($plano['recursos'] ?? '', true);
                                    if (is_array($recursos)) {
                                        foreach ($recursos as $recurso => $ativo) {
                                            if ($ativo) {
                                                echo '<li><i class="ph-bold ph-check"></i> ' . $h($rotuloRecurso($recurso)) . '</li>';
                                            }
                                        }
                                    }
                                    ?>
                                </ul>
                                <button type="button" class="btn-plan" onclick="selectPlan(<?php echo (int)$plano['id']; ?>)">
                                    <?php echo $index == 1 ? 'Começar com este plano' : 'Escolher ' . $h($plano['nome']); ?>
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <h3 class="text-center mt-5 mb-4 lp-sub">Comparação detalhada dos planos</h3>
                <div class="table-responsive lp-table">
                    <table class="table align-middle">
                        <caption class="visually-hidden">Comparação dos planos</caption>
                        <thead>
                            <tr>
                                <th scope="col">Recursos</th>
                                <?php foreach ($planos as $plano): ?><th scope="col" class="text-center"><?php echo $h($plano['nome']); ?></th><?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $linhas = [['Mesas', 'max_mesas'], ['Usuários', 'max_usuarios'], ['Produtos', 'max_produtos'], ['Pedidos por mês', 'max_pedidos_mes'], ['Filiais', 'max_filiais']];
                            foreach ($linhas as [$rotulo, $campo]): ?>
                                <tr>
                                    <th scope="row"><?php echo $h($rotulo); ?></th>
                                    <?php foreach ($planos as $plano): ?>
                                        <td class="text-center"><?php echo $plano[$campo] == -1 ? '<i class="ph-bold ph-infinity" aria-label="ilimitado"></i>' : number_format($plano[$campo], 0, ',', '.'); ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                            <tr>
                                <th scope="row">Preço mensal</th>
                                <?php foreach ($planos as $plano): ?><td class="text-center"><strong>R$ <?php echo number_format($plano['preco_mensal'], 2, ',', '.'); ?></strong></td><?php endforeach; ?>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <section id="faq" class="lp-section lp-alt">
            <div class="container">
                <div class="lp-head">
                    <span class="lp-eyebrow">Dúvidas</span>
                    <h2>Perguntas frequentes</h2>
                    <p>Tire suas dúvidas sobre os planos e sobre o sistema.</p>
                </div>
                <div class="row">
                    <div class="col-lg-8 mx-auto">
                        <div class="accordion" id="faqAccordion">
                            <?php foreach ($faq as $i => $f): ?>
                                <div class="accordion-item">
                                    <h3 class="accordion-header" id="faq<?php echo $i + 1; ?>">
                                        <button class="accordion-button <?php echo $i ? 'collapsed' : ''; ?>" type="button" data-bs-toggle="collapse" data-bs-target="#collapse<?php echo $i + 1; ?>" aria-expanded="<?php echo $i ? 'false' : 'true'; ?>" aria-controls="collapse<?php echo $i + 1; ?>">
                                            <?php echo $h($f[0]); ?>
                                        </button>
                                    </h3>
                                    <div id="collapse<?php echo $i + 1; ?>" class="accordion-collapse collapse <?php echo $i ? '' : 'show'; ?>" aria-labelledby="faq<?php echo $i + 1; ?>" data-bs-parent="#faqAccordion">
                                        <div class="accordion-body"><?php echo $h($f[1]); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="lp-cta">
            <div class="container text-center position-relative">
                <img class="lp-cta-art lp-cta-l" src="assets/img/arte/pizza.svg" alt="" width="130" height="130" loading="lazy">
                <img class="lp-cta-art lp-cta-r" src="assets/img/arte/burger.svg" alt="" width="130" height="130" loading="lazy">
                <h2>Pronto para organizar seu restaurante?</h2>
                <p>Crie sua conta e teste todos os recursos por 7 dias, sem compromisso.</p>
                <a href="#planos" class="btn btn-lp-white btn-lp-lg">Escolher meu plano</a>
            </div>
        </section>
    </main>

    <footer class="lp-footer">
        <div class="container d-flex flex-column flex-md-row justify-content-between align-items-center gap-2">
            <div class="lp-brand lp-brand-light">
                <span class="lp-brand-mark" aria-hidden="true"><i class="ph-bold ph-fork-knife"></i></span>
                <span><?php echo $h($nomeApp); ?></span>
            </div>
            <p class="mb-0">Sistema de gestão completo para restaurantes, lanchonetes e delivery.</p>
            <a href="<?php echo $router->url('login'); ?>">Entrar no sistema</a>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Rolagem suave nos links internos
        document.querySelectorAll('a[href^="#"]').forEach(function (anchor) {
            anchor.addEventListener('click', function (e) {
                var alvo = document.querySelector(this.getAttribute('href'));
                if (alvo && this.getAttribute('href').length > 1) {
                    e.preventDefault();
                    alvo.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            });
        });

        // Periodicidade e descontos
        function updatePricing() {
            var periodo = document.querySelector('input[name="periodicidade"]:checked').value;
            document.querySelectorAll('.pricing-card').forEach(function (card) {
                var base = parseFloat(card.querySelector('[data-base-price]').getAttribute('data-base-price'));
                var valor = card.querySelector('.price-value');
                var info = card.querySelector('.discount-info');
                var original = card.querySelector('.original-price');
                var economia = card.querySelector('.discount-amount');
                var meses = periodo === 'semestral' ? 6 : (periodo === 'anual' ? 12 : 1);
                var desconto = periodo === 'semestral' ? 0.10 : (periodo === 'anual' ? 0.20 : 0);
                var cheio = base * meses;
                var novo = (cheio - cheio * desconto) / meses;
                if (desconto > 0) {
                    info.style.display = 'block';
                    original.textContent = 'De R$ ' + cheio.toFixed(2).replace('.', ',');
                    economia.textContent = 'Economize R$ ' + (cheio * desconto).toFixed(2).replace('.', ',');
                } else {
                    info.style.display = 'none';
                }
                valor.textContent = novo.toFixed(2).replace('.', ',');
            });
        }
        document.querySelectorAll('input[name="periodicidade"]').forEach(function (r) { r.addEventListener('change', updatePricing); });

        // Escolha do plano: segue para o cadastro com o plano e o período
        function selectPlan(planId) {
            var periodo = document.querySelector('input[name="periodicidade"]:checked').value;
            window.location.href = 'index.php?view=register&plan=' + planId + '&period=' + periodo;
        }
    </script>
</body>
</html>
