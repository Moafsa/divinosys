<?php
$config = \System\Config::getInstance();
$router = \System\Router::getInstance();
$db = \System\Database::getInstance();
require_once __DIR__ . '/../../system/MarketplaceHelper.php';

$nomeApp = \System\Tema::nomeApp();
$base = \System\Tema::baseUrl();
$restaurantes = \System\MarketplaceHelper::restaurantes($db);
$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
$moeda = fn($v) => 'R$ ' . number_format((float)$v, 2, ',', '.');

$cidades = array_values(array_unique(array_filter(array_column($restaurantes, 'cidade'))));
sort($cidades);

// categorias mais comuns para os atalhos
$contaCat = [];
foreach ($restaurantes as $r) { foreach ($r['categorias'] as $c) { $contaCat[$c] = ($contaCat[$c] ?? 0) + 1; } }
arsort($contaCat);
$atalhos = array_slice(array_keys($contaCat), 0, 8);

// pratos em destaque: ofertas primeiro, depois produtos com foto
$destaques = [];
foreach ($restaurantes as $r) {
    foreach ($r['produtos'] as $p) {
        $destaques[] = ['r' => $r, 'p' => $p, 'oferta' => !empty($p['em_promocao']) && (float)$p['preco_promocional'] > 0];
    }
}
usort($destaques, fn($a, $b) => [$b['oferta'], !empty($b['p']['imagem'])] <=> [$a['oferta'], !empty($a['p']['imagem'])]);
$destaques = array_slice($destaques, 0, 8);

$todasComCidade = $restaurantes && count(array_filter(array_column($restaurantes, 'cidade'))) === count($restaurantes);
$cidadeTxt = ($todasComCidade && count($cidades) === 1) ? ' em ' . $cidades[0] : '';
\System\Tema::seo([
    'title' => 'Restaurantes e lanchonetes' . $cidadeTxt . ' · Peça online · ' . $nomeApp,
    'description' => 'Veja os restaurantes, lanchonetes e pizzarias' . $cidadeTxt . ' com cardápio online, horário de funcionamento e localização. Escolha, monte seu pedido e peça pelo celular.',
    'canonical' => $base['url'] . 'index.php?view=restaurantes',
    'robots' => 'index, follow, max-image-preview:large',
    'jsonld' => [[
        '@context' => 'https://schema.org',
        '@type' => 'ItemList',
        'name' => 'Restaurantes com cardápio online',
        'itemListElement' => array_map(fn($r, $i) => [
            '@type' => 'ListItem', 'position' => $i + 1,
            'item' => array_filter(['@type' => 'Restaurant', 'name' => $r['nome'], 'url' => $base['url'] . $r['url'], 'address' => $r['endereco'] ? ['@type' => 'PostalAddress', 'streetAddress' => $r['endereco'], 'addressLocality' => $r['cidade'] ?: null, 'addressRegion' => $r['estado'] ?: null, 'addressCountry' => 'BR'] : null]),
        ], $restaurantes, array_keys($restaurantes)),
    ]],
]);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Restaurantes · <?php echo $h($nomeApp); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body class="home vitrine">
    <header class="lp-nav">
        <nav class="container d-flex align-items-center justify-content-between" aria-label="Principal">
            <a class="lp-brand" href="<?php echo $h($base['raiz']); ?>"><span class="lp-brand-mark" aria-hidden="true"><i class="ph-bold ph-fork-knife"></i></span><span><?php echo $h($nomeApp); ?></span></a>
            <div class="d-flex align-items-center gap-2">
                <a class="btn btn-lp-ghost d-none d-sm-inline-flex" href="<?php echo $h($base['raiz']); ?>#planos">Para restaurantes</a>
                <a class="btn btn-lp-ghost" href="<?php echo $router->url('login'); ?>">Entrar</a>
            </div>
        </nav>
    </header>

    <main>
        <section class="rs-hero">
            <div class="container">
                <h1>Peça dos restaurantes<?php echo $cidadeTxt ?: ' perto de você'; ?></h1>
                <p>Veja quem está aberto agora, onde fica e o que tem no cardápio. É só escolher e pedir.</p>
                <form class="rs-busca" role="search" onsubmit="return false">
                    <div class="rs-campo"><i class="ph-bold ph-magnifying-glass"></i><input id="rsBusca" type="search" placeholder="Buscar restaurante, prato ou bairro" autocomplete="off" aria-label="Buscar"></div>
                    <?php if (count($cidades) > 1): ?>
                        <div class="rs-campo rs-cidade"><i class="ph-duotone ph-map-pin"></i>
                            <select id="rsCidade" aria-label="Cidade"><option value="">Todas as cidades</option><?php foreach ($cidades as $c): ?><option><?php echo $h($c); ?></option><?php endforeach; ?></select>
                        </div>
                    <?php endif; ?>
                </form>
                <div class="rs-chips" role="group" aria-label="Filtros">
                    <button type="button" class="rs-chip" data-filtro="aberto"><i class="ph-bold ph-door-open"></i> Aberto agora</button>
                    <button type="button" class="rs-chip" data-filtro="promo"><i class="ph-bold ph-tag"></i> Em oferta</button>
                    <?php foreach ($atalhos as $c): ?><button type="button" class="rs-chip" data-termo="<?php echo $h(mb_strtolower($c)); ?>"><?php echo $h($c); ?></button><?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="lp-section rs-secao">
            <div class="container">
                <?php if (!$restaurantes): ?>
                    <div class="rs-vazio"><img src="assets/img/arte/prato.svg" alt="" width="120" height="120"><h2>Em breve, os primeiros restaurantes</h2><p>Quando um estabelecimento ativar o cardápio online, ele aparece aqui.</p></div>
                <?php else: ?>
                    <div class="d-flex justify-content-between align-items-end mb-3 flex-wrap gap-2">
                        <h2 class="rs-titulo">Restaurantes</h2>
                        <span class="rs-contagem" id="rsContagem" aria-live="polite"><?php echo count($restaurantes); ?> estabelecimentos</span>
                    </div>
                    <div class="rs-grid" id="rsGrid">
                        <?php foreach ($restaurantes as $r) { include __DIR__ . '/components/restaurante_card.php'; } ?>
                    </div>
                    <p class="rs-nada" id="rsNada" hidden>Nenhum restaurante encontrado com esses filtros.</p>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($destaques): ?>
        <section class="lp-section lp-alt" aria-labelledby="destaquesTitulo">
            <div class="container">
                <h2 class="rs-titulo mb-3" id="destaquesTitulo">Pratos em destaque</h2>
                <div class="rs-pratos">
                    <?php foreach ($destaques as $d): $p = $d['p']; $r = $d['r'];
                        $preco = $d['oferta'] ? $p['preco_promocional'] : $p['preco_normal']; ?>
                        <a class="rs-prato" href="<?php echo $h($r['url']); ?>">
                            <span class="rs-prato-img">
                                <?php if (!empty($p['imagem'])): ?><img src="<?php echo $h($p['imagem']); ?>" alt="<?php echo $h($p['nome']); ?>" loading="lazy" onerror="this.src='<?php echo $h(\System\ArteHelper::paraProduto($p['nome'], $p['categoria'] ?? '')); ?>';this.onerror=null;this.classList.add('arte')">
                                <?php else: ?><img class="arte" src="<?php echo $h(\System\ArteHelper::paraProduto($p['nome'], $p['categoria'] ?? '')); ?>" alt="" loading="lazy"><?php endif; ?>
                                <?php if ($d['oferta']): ?><em>OFERTA</em><?php endif; ?>
                            </span>
                            <b><?php echo $h($p['nome']); ?></b>
                            <small><?php echo $h($r['nome']); ?></small>
                            <span class="rs-preco"><?php if ($d['oferta']): ?><s><?php echo $moeda($p['preco_normal']); ?></s><?php endif; ?><?php echo $moeda($preco); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <section class="lp-cta">
            <div class="container text-center position-relative">
                <img class="lp-cta-art lp-cta-l" src="assets/img/arte/pizza.svg" alt="" width="130" height="130" loading="lazy">
                <img class="lp-cta-art lp-cta-r" src="assets/img/arte/burger.svg" alt="" width="130" height="130" loading="lazy">
                <h2>Tem um restaurante ou lanchonete?</h2>
                <p>Ative seu cardápio online e apareça aqui para quem está com fome na sua região.</p>
                <a href="index.php?view=register" class="btn btn-lp-white btn-lp-lg">Cadastrar meu estabelecimento</a>
            </div>
        </section>
    </main>

    <footer class="lp-footer">
        <div class="container d-flex flex-column flex-md-row justify-content-between align-items-center gap-2">
            <div class="lp-brand lp-brand-light"><span class="lp-brand-mark" aria-hidden="true"><i class="ph-bold ph-fork-knife"></i></span><span><?php echo $h($nomeApp); ?></span></div>
            <p class="mb-0">Cardápios online de restaurantes, lanchonetes e delivery.</p>
            <a href="<?php echo $h($base['raiz']); ?>">Conheça o sistema</a>
        </div>
    </footer>

    <script>
    (function () {
        var cards = Array.prototype.slice.call(document.querySelectorAll('.rs-card'));
        if (!cards.length) return;
        var busca = document.getElementById('rsBusca'), cidade = document.getElementById('rsCidade');
        var chips = Array.prototype.slice.call(document.querySelectorAll('.rs-chip'));
        var contagem = document.getElementById('rsContagem'), nada = document.getElementById('rsNada');
        var estado = { aberto: false, promo: false, termo: '' };
        function norm(t) { return (t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }
        function aplicar() {
            var q = norm(busca.value), c = cidade ? cidade.value : '', visiveis = 0;
            cards.forEach(function (card) {
                var texto = norm(card.dataset.busca);
                var ok = (!q || texto.indexOf(q) !== -1)
                    && (!estado.termo || texto.indexOf(norm(estado.termo)) !== -1)
                    && (!c || card.dataset.cidade === c)
                    && (!estado.aberto || card.dataset.aberto === '1')
                    && (!estado.promo || card.dataset.promo === '1');
                card.hidden = !ok;
                if (ok) visiveis++;
            });
            contagem.textContent = visiveis + (visiveis === 1 ? ' estabelecimento' : ' estabelecimentos');
            nada.hidden = visiveis > 0;
        }
        busca.addEventListener('input', aplicar);
        if (cidade) cidade.addEventListener('change', aplicar);
        chips.forEach(function (chip) {
            chip.addEventListener('click', function () {
                if (chip.dataset.filtro) { estado[chip.dataset.filtro] = !estado[chip.dataset.filtro]; chip.classList.toggle('ativo', estado[chip.dataset.filtro]); }
                else { var ja = chip.classList.contains('ativo'); chips.forEach(function (x) { if (x.dataset.termo) x.classList.remove('ativo'); }); estado.termo = ja ? '' : chip.dataset.termo; chip.classList.toggle('ativo', !ja); }
                aplicar();
            });
        });
    })();
    </script>
</body>
</html>
