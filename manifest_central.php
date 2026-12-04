<?php
// Manifesto do aplicativo "Central de Impressão" de UMA impressora: o atalho instalado já abre com o token dela.
require_once __DIR__ . '/system/Config.php';
require_once __DIR__ . '/system/Database.php';
require_once __DIR__ . '/system/ImpressaoHelper.php';

$db = \System\Database::getInstance();
$imp = \System\ImpressaoHelper::impressoraPorToken($db, $_GET['token'] ?? '');
if (!$imp) {
    http_response_code(404);
    exit;
}

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache');
$start = 'index.php?view=central_impressao&token=' . $imp['token'];
echo json_encode([
    'id' => '/?central=' . $imp['id'],
    'name' => 'Central de Impressão - ' . $imp['nome'],
    'short_name' => mb_substr($imp['nome'], 0, 12),
    'description' => 'Imprime automaticamente os pedidos na impressora ' . $imp['nome'] . '.',
    'lang' => 'pt-BR',
    'start_url' => $start,
    'scope' => './',
    'display' => 'standalone',
    'background_color' => '#0e1118',
    'theme_color' => '#0e1118',
    'icons' => [
        ['src' => 'assets/img/pwa/icon-central-any-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'assets/img/pwa/icon-central-any-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'assets/img/pwa/icon-central-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
