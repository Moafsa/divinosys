<?php
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../system/Config.php';
require_once __DIR__ . '/../../system/Database.php';
require_once __DIR__ . '/../../system/Session.php';

$config  = \System\Config::getInstance();
$session = \System\Session::getInstance();
$db      = \System\Database::getInstance();

$tenantId = $_SESSION['tenant_id'] ?? null;
$filialId = $_SESSION['filial_id'] ?? null;

// Acesso via share token (sem sessão)
if (!$tenantId && isset($_GET['share_token'], $_GET['tenant'], $_GET['filial'])) {
    $stTenant = (int)$_GET['tenant'];
    $stFilial = (int)$_GET['filial'];
    $appKey   = $config->getEnv('APP_KEY', 'divinosys-secret');
    $expected = hash_hmac('sha256', "{$stTenant}:{$stFilial}", $appKey);
    if (hash_equals($expected, $_GET['share_token'])) {
        $tenantId = $stTenant;
        $filialId = $stFilial;
    }
}

if (!$tenantId) {
    echo json_encode(['success' => false, 'error' => 'Sessão inválida']);
    exit;
}

$action = $_GET['action'] ?? 'get_cardapio';

if ($action === 'get_cardapio') {
    $params = [$tenantId];
    $filialCond = '';
    if ($filialId) {
        $filialCond = ' AND p.filial_id = ?';
        $params[] = $filialId;
    }

    $categorias = $db->fetchAll(
        "SELECT c.id, c.nome, c.icone, c.cor
         FROM categorias c
         WHERE c.tenant_id = ? AND c.ativo = true
         ORDER BY c.nome",
        [$tenantId]
    );

    foreach ($categorias as &$cat) {
        $pParams = [$tenantId, $cat['id']];
        $pFilial = '';
        if ($filialId) { $pFilial = ' AND filial_id = ?'; $pParams[] = $filialId; }

        $cat['produtos'] = $db->fetchAll(
            "SELECT id, nome, descricao, preco_normal, preco_mini, em_promocao, preco_promocional, ativo
             FROM produtos
             WHERE tenant_id = ? AND categoria_id = ? AND ativo = true{$pFilial}
             ORDER BY nome",
            $pParams
        );
    }
    unset($cat);

    // Info do estabelecimento + configuração salva
    $tenant = $db->fetch("SELECT nome, telefone FROM tenants WHERE id = ?", [$tenantId]);
    $filial = $filialId ? $db->fetch(
        "SELECT nome, telefone, logo_url, configuracao FROM filiais WHERE id = ? AND tenant_id = ?",
        [$filialId, $tenantId]
    ) : null;

    $ciConfig = null;
    if ($filial && $filial['configuracao']) {
        $full = json_decode($filial['configuracao'], true);
        $ciConfig = $full['cardapio_impresso'] ?? null;
    }

    echo json_encode([
        'success'    => true,
        'categorias' => $categorias,
        'tenant'     => $tenant,
        'filial'     => $filial,
        'logo_url'   => $filial['logo_url'] ?? null,
        'ci_config'  => $ciConfig,
    ]);
    exit;
}

// ── SALVAR CONFIGURAÇÃO ──────────────────────────────
if ($action === 'save_config') {
    if (!$filialId) {
        echo json_encode(['success' => false, 'error' => 'Sem filial']);
        exit;
    }
    $body = file_get_contents('php://input');
    $cfg  = json_decode($body, true);
    if (!is_array($cfg)) {
        echo json_encode(['success' => false, 'error' => 'JSON inválido']);
        exit;
    }
    // Merge na coluna JSONB existente
    $db->query(
        "UPDATE filiais
         SET configuracao = COALESCE(configuracao, '{}'::jsonb) || jsonb_build_object('cardapio_impresso', ?::jsonb)
         WHERE id = ? AND tenant_id = ?",
        [json_encode($cfg), $filialId, $tenantId]
    );
    echo json_encode(['success' => true]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Ação inválida']);
