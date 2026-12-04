<?php
(function () {
// Menu lateral organizado por áreas, com o item principal "Novo pedido" em destaque.
// Os itens continuam vindo das permissões do usuário (AccessControl::getNavigationMenu).
$navigationMenu = $GLOBALS['navigationMenu'] ?? [];
$currentRoute = $_GET['view'] ?? 'dashboard';

// ícones mais expressivos (só apresentação; a permissão e o endereço continuam os mesmos)
$iconesMenu = [
    'dashboard' => 'ph-squares-four', 'pedidos' => 'ph-receipt', 'novo_pedido' => 'ph-plus-circle', 'delivery' => 'ph-moped',
    'historico_pedidos' => 'ph-clock-counter-clockwise', 'produtos' => 'ph-hamburger', 'estoque' => 'ph-package',
    'cardapio_impresso' => 'ph-book-open-text', 'financeiro' => 'ph-coins', 'gerenciar_faturas' => 'ph-invoice',
    'relatorios' => 'ph-chart-bar', 'gestao_clientes_fiado' => 'ph-handshake', 'clientes' => 'ph-users-three',
    'automacoes_ia' => 'ph-sparkle', 'impressoras' => 'ph-printer', 'configuracoes' => 'ph-gear-six', 'perfil' => 'ph-user-circle',
];

$grupos = [
    'Visão geral'   => ['dashboard'],
    'Vendas'        => ['pedidos', 'delivery', 'historico_pedidos'],
    'Cardápio'      => ['produtos', 'estoque', 'cardapio_impresso'],
    'Dinheiro'      => ['financeiro', 'gerenciar_faturas', 'relatorios', 'gestao_clientes_fiado'],
    'Clientes'      => ['clientes', 'automacoes_ia'],
    'Sistema'       => ['impressoras', 'configuracoes'],
];
$rodape = ['perfil', 'logout'];
$destaque = 'novo_pedido';

// quantos pedidos estão pendentes agora (bolinha no item "Pedidos")
$pendentes = 0;
if (isset($navigationMenu['pedidos']) && !empty($_SESSION['tenant_id']) && !empty($_SESSION['filial_id'])) {
    try {
        $r = \System\Database::getInstance()->fetch(
            "SELECT COUNT(*) AS n FROM pedido WHERE tenant_id = ? AND filial_id = ? AND data >= CURRENT_DATE AND LOWER(status) = 'pendente'",
            [$_SESSION['tenant_id'], $_SESSION['filial_id']]
        );
        $pendentes = (int)($r['n'] ?? 0);
    } catch (\Throwable $e) {
        $pendentes = 0;
    }
}

$ativo = function (string $key) use ($currentRoute) {
    return $currentRoute === $key
        || ($key === 'novo_pedido' && $currentRoute === 'gerar_pedido')
        || ($key === 'produtos' && in_array($currentRoute, ['gerenciar_produtos', 'crud_simples'], true))
        || ($key === 'financeiro' && in_array($currentRoute, ['novo_lancamento', 'lancamentos'], true))
        || ($key === 'relatorios' && $currentRoute === 'gerar_relatorios');
};
$item = function (string $key, array $m, string $classe = '') use ($iconesMenu, $ativo, $pendentes) {
    $icone = $iconesMenu[$key] ?? null;
    $iconeHtml = $icone ? 'ph-duotone ' . $icone : $m['icon'];
    $ehAtivo = $ativo($key);
    $out = '<a class="nav-link ' . $classe . ($ehAtivo ? ' active' : '') . '" href="' . htmlspecialchars($m['url']) . '"'
        . ' data-tooltip="' . htmlspecialchars($m['label']) . '" aria-label="' . htmlspecialchars($m['label']) . '"'
        . ($ehAtivo ? ' aria-current="page"' : '') . '>'
        . '<i class="' . htmlspecialchars($iconeHtml) . '" aria-hidden="true"></i>'
        . '<span>' . htmlspecialchars($m['label']) . '</span>';
    if ($key === 'pedidos' && $pendentes > 0) {
        $out .= '<b class="nav-badge" title="' . $pendentes . ' pendente(s)">' . ($pendentes > 99 ? '99+' : $pendentes) . '</b>';
    }
    return $out . '</a>';
};

$usados = [$destaque];
?>
<nav class="nav flex-column ds-nav" aria-label="Seções do sistema">
    <?php if (isset($navigationMenu[$destaque])): ?>
        <?php echo $item($destaque, $navigationMenu[$destaque], 'nav-cta'); ?>
    <?php endif; ?>

    <?php foreach ($grupos as $titulo => $chaves):
        $itens = array_values(array_filter($chaves, fn($k) => isset($navigationMenu[$k])));
        if (!$itens) { continue; } ?>
        <div class="nav-group" role="group" aria-label="<?php echo htmlspecialchars($titulo); ?>">
            <p class="nav-group-title"><span><?php echo htmlspecialchars($titulo); ?></span></p>
            <?php foreach ($itens as $k) { $usados[] = $k; echo $item($k, $navigationMenu[$k]); } ?>
        </div>
    <?php endforeach; ?>

    <?php
    // qualquer item novo que ainda não esteja em um grupo aparece em "Outros" (nada some do menu)
    $restantes = array_diff(array_keys($navigationMenu), $usados, $rodape);
    if ($restantes): ?>
        <div class="nav-group" role="group" aria-label="Outros">
            <p class="nav-group-title"><span>Outros</span></p>
            <?php foreach ($restantes as $k) { echo $item($k, $navigationMenu[$k]); } ?>
        </div>
    <?php endif; ?>
</nav>

<div class="sidebar-foot">
    <?php
    $nomeUsuario = trim((string)($_SESSION['user']['nome'] ?? $_SESSION['user']['login'] ?? $_SESSION['user_login'] ?? 'Usuário'));
    $inicial = mb_strtoupper(mb_substr($nomeUsuario, 0, 1));
    $perfilUrl = $navigationMenu['perfil']['url'] ?? null;
    ?>
    <<?php echo $perfilUrl ? 'a href="' . htmlspecialchars($perfilUrl) . '"' : 'div'; ?> class="foot-user" data-tooltip="<?php echo htmlspecialchars($nomeUsuario); ?>">
        <span class="foot-avatar" aria-hidden="true"><?php echo htmlspecialchars($inicial); ?></span>
        <span class="foot-name"><b><?php echo htmlspecialchars($nomeUsuario); ?></b><small>Minha conta</small></span>
    </<?php echo $perfilUrl ? 'a' : 'div'; ?>>
    <?php if (isset($navigationMenu['logout'])): ?>
        <a class="foot-out" href="<?php echo htmlspecialchars($navigationMenu['logout']['url']); ?>" data-tooltip="Sair" aria-label="Sair">
            <i class="ph-duotone ph-sign-out" aria-hidden="true"></i><span>Sair</span>
        </a>
    <?php endif; ?>
</div>
<?php })(); ?>
