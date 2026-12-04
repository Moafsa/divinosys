<?php
// robots.txt dinâmico: só deixa os buscadores verem as páginas públicas (início, cadastro e cardápios online).
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');
require_once __DIR__ . '/system/Tema.php';
$base = \System\Tema::baseUrl();

$privadas = [
    'dashboard', 'cliente_dashboard', 'historico_pedidos', 'perfil', 'gerar_pedido', 'pedidos', 'fechar_pedido', 'delivery',
    'gerenciar_produtos', 'crud_simples', 'estoque', 'financeiro', 'novo_lancamento', 'gerar_relatorios', 'relatorios',
    'lancamentos', 'agenda', 'clientes', 'entregadores', 'ai_chat', 'configuracoes', 'gestao_clientes_fiado', 'vendas_fiadas',
    'automacoes_ia', 'relatorios_financeiros',
    'gestao_mesas_pedidos', 'superadmin_dashboard', 'tenant_dashboard', 'onboarding',
    'subscription_expired', 'gerenciar_faturas', 'asaas_config', 'notas_fiscais', 'cardapio_impresso', 'impressoras',
    'central_impressao', 'login', 'login_admin', 'logout',
];

echo "User-agent: *\n";
echo "Allow: /\n";
echo "Disallow: /mvc/\nDisallow: /system/\nDisallow: /storage/\nDisallow: /vendor/\nDisallow: /api/\nDisallow: /webhook/\nDisallow: /logs/\nDisallow: /backups/\n";
echo "Disallow: /*?*action=\n";
foreach ($privadas as $v) {
    echo "Disallow: /*view=$v\n";
}
echo "\nSitemap: " . $base['url'] . "sitemap.xml\n";
