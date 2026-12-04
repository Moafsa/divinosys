<?php
// sitemap.xml dinâmico: página inicial, cadastro e o cardápio online de cada estabelecimento que o ativou.
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');
require_once __DIR__ . '/system/Config.php';
require_once __DIR__ . '/system/Database.php';
require_once __DIR__ . '/system/Tema.php';
$base = \System\Tema::baseUrl();

$urls = [
    ['loc' => $base['url'], 'changefreq' => 'weekly', 'priority' => '1.0'],
    ['loc' => $base['url'] . 'index.php?view=restaurantes', 'changefreq' => 'daily', 'priority' => '0.9'],
    ['loc' => $base['url'] . 'index.php?view=register', 'changefreq' => 'monthly', 'priority' => '0.8'],
];
try {
    $db = \System\Database::getInstance();
    $filiais = $db->fetchAll("SELECT id, tenant_id, updated_at FROM filiais WHERE cardapio_online_ativo = true AND status = 'ativo' ORDER BY id");
    foreach ($filiais as $f) {
        $u = ['loc' => $base['url'] . 'index.php?view=cardapio_online&tenant=' . (int)$f['tenant_id'] . '&filial=' . (int)$f['id'], 'changefreq' => 'daily', 'priority' => '0.7'];
        if (!empty($f['updated_at']) && ($t = strtotime($f['updated_at']))) {
            $u['lastmod'] = date('c', $t);
        }
        $urls[] = $u;
    }
} catch (\Throwable $e) {
    error_log('sitemap: ' . $e->getMessage());
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as $u) {
    echo "  <url>\n    <loc>" . htmlspecialchars($u['loc'], ENT_XML1) . "</loc>\n";
    if (!empty($u['lastmod'])) { echo "    <lastmod>" . $u['lastmod'] . "</lastmod>\n"; }
    echo "    <changefreq>" . $u['changefreq'] . "</changefreq>\n    <priority>" . $u['priority'] . "</priority>\n  </url>\n";
}
echo "</urlset>\n";
