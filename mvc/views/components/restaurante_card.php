<?php
// Cartão de um estabelecimento (vitrine). Espera $r (dados de MarketplaceHelper::restaurantes).
$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
$fotos = array_values(array_filter(array_column($r['produtos'], 'imagem')));
$capa = array_slice($fotos, 0, 3);
$busca = mb_strtolower($r['nome'] . ' ' . $r['local'] . ' ' . implode(' ', $r['categorias']) . ' ' . implode(' ', array_column($r['produtos'], 'nome')));
$cor = $r['cor'] ?: '#d9480f';
?>
<article class="rs-card" data-busca="<?php echo $h($busca); ?>" data-cidade="<?php echo $h($r['cidade']); ?>" data-aberto="<?php echo $r['aberto'] ? '1' : '0'; ?>" data-promo="<?php echo $r['promos'] > 0 ? '1' : '0'; ?>">
    <a class="rs-link" href="<?php echo $h($r['url']); ?>" aria-label="Ver o cardápio de <?php echo $h($r['nome']); ?>">
        <div class="rs-capa rs-capa-<?php echo count($capa) ?: 0; ?>" style="--cor: <?php echo $h($cor); ?>">
            <?php if ($capa): foreach ($capa as $img): ?>
                <img src="<?php echo $h($img); ?>" alt="" loading="lazy" onerror="this.style.display='none'">
            <?php endforeach; else: ?>
                <img class="rs-arte" src="assets/img/arte/<?php echo $h(basename(\System\ArteHelper::paraProduto($r['categorias'][0] ?? '', ''), '.svg')); ?>.svg" alt="" loading="lazy">
            <?php endif; ?>
            <span class="rs-status <?php echo $r['aberto'] ? 'on' : 'off'; ?>"><i></i><?php echo $r['aberto'] ? 'Aberto agora' : 'Fechado'; ?></span>
            <?php if ($r['promos'] > 0): ?><span class="rs-promo"><i class="ph-bold ph-tag"></i> <?php echo (int)$r['promos']; ?> em oferta</span><?php endif; ?>
        </div>
        <div class="rs-corpo">
            <div class="rs-logo" style="--cor: <?php echo $h($cor); ?>">
                <?php if ($r['logo']): ?><img src="<?php echo $h($r['logo']); ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?>
                <b><?php echo $h(mb_strtoupper(mb_substr($r['nome'], 0, 1))); ?></b>
            </div>
            <h3><?php echo $h($r['nome']); ?></h3>
            <p class="rs-local"><i class="ph-duotone ph-map-pin"></i> <?php echo $h($r['local'] ?: 'Endereço no cardápio'); ?></p>
            <ul class="rs-meta list-unstyled">
                <li><i class="ph-duotone ph-clock"></i> ~<?php echo (int)$r['tempo']; ?> min</li>
                <li><i class="ph-bold ph-fork-knife"></i> <?php echo (int)$r['total']; ?> itens</li>
            </ul>
            <?php if ($r['categorias']): ?>
                <ul class="rs-tags list-unstyled"><?php foreach (array_slice($r['categorias'], 0, 3) as $c): ?><li><?php echo $h($c); ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
        </div>
    </a>
    <div class="rs-acoes">
        <a class="rs-btn" href="<?php echo $h($r['url']); ?>">Ver cardápio e pedir</a>
        <a class="rs-mapa" href="<?php echo $h($r['mapa']); ?>" target="_blank" rel="noopener" aria-label="Como chegar em <?php echo $h($r['nome']); ?>" title="Como chegar"><i class="ph-duotone ph-navigation-arrow"></i></a>
    </div>
</article>
