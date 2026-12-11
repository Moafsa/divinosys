<?php
/**
 * Retorno do "Conectar com GolPay": o navegador volta aqui com ?code=&state=.
 * Valida o state (CSRF) contra a sessão, troca o código pela chave no servidor,
 * guarda criptografada, registra o webhook e volta para Configurações.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../../system/Config.php';
require_once __DIR__ . '/../../system/Database.php';
require_once __DIR__ . '/../../system/Session.php';
require_once __DIR__ . '/../model/GolPayClient.php';

function volta(string $status, string $msg = '') {
    header('Location: ../../index.php?view=configuracoes&golpay=' . $status . ($msg !== '' ? '&golpay_msg=' . rawurlencode($msg) : ''));
    exit;
}

try {
    $session = \System\Session::getInstance();
    $db = \System\Database::getInstance();
    if (!$session->isLoggedIn()) volta('erro', 'Sessão expirada. Entre novamente e conecte de novo.');
    if ((int) $session->getUserNivel() > 1) volta('erro', 'Apenas administradores podem conectar o GolPay.');

    $state = $_GET['state'] ?? '';
    $esperado = $_SESSION['golpay_connect_state'] ?? '';
    unset($_SESSION['golpay_connect_state']);
    if ($esperado === '' || !hash_equals($esperado, $state)) volta('erro', 'Conexão inválida (state). Tente novamente.');
    $code = $_GET['code'] ?? '';
    if ($code === '') volta('erro', 'Conexão cancelada.');

    $tenantId = $session->getTenantId();
    $filialId = $session->getFilialId();
    if ($filialId === null) {
        $f = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
        $filialId = $f ? $f['id'] : null;
    }
    if (!$tenantId || !$filialId) volta('erro', 'Tenant/filial não encontrados.');

    $res = GolPayClient::exchangeCode($code);
    $client = new GolPayClient($res['apiKey'], GolPayClient::apiUrl());
    $wh = $client->setWebhook(rtrim(getenv('APP_PUBLIC_URL'), '/') . '/webhook/golpay.php?t=' . (int) $tenantId . '&f=' . (int) $filialId);

    $db->query(
        "INSERT INTO golpay_config (tenant_id, filial_id, api_key_enc, webhook_secret_enc, base_url, establishment_name, ativo, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, TRUE, NOW())
         ON CONFLICT (tenant_id, filial_id) DO UPDATE SET api_key_enc = EXCLUDED.api_key_enc, webhook_secret_enc = EXCLUDED.webhook_secret_enc,
           base_url = EXCLUDED.base_url, establishment_name = EXCLUDED.establishment_name, ativo = TRUE, updated_at = NOW()",
        [$tenantId, $filialId, GolPayClient::encrypt($res['apiKey']), GolPayClient::encrypt($wh['secret']), GolPayClient::apiUrl(), $res['name'] ?? null]
    );
    // Publica o cardápio online no marketplace do GolPay em segundo plano (não bloqueia a conexão se falhar).
    try { require_once __DIR__ . '/../model/GolPayMenu.php'; GolPayMenu::enfileirarTudo($db, (int) $tenantId, (int) $filialId); GolPayMenu::dispararSegundoPlano(); } catch (\Throwable $e) { error_log('GolPay menu sync: ' . $e->getMessage()); }
    volta('ok');
} catch (\Throwable $e) {
    error_log('GolPay callback: ' . $e->getMessage());
    volta('erro', $e->getMessage());
}
