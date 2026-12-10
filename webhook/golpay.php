<?php
/**
 * Webhook do GolPay (charge.paid / charge.expired / charge.cancelled).
 * Autenticidade: HMAC-SHA256 de "<timestamp>.<corpo>" com o secret entregue ao
 * configurar (header X-GolPay-Signature), janela de 5 minutos contra replay.
 */
require_once __DIR__ . '/../system/Config.php';
require_once __DIR__ . '/../system/Database.php';
require_once __DIR__ . '/../mvc/model/GolPayClient.php';
require_once __DIR__ . '/../mvc/model/GolPayPedido.php';
header('Content-Type: application/json');

try {
    $tenantId = (int) ($_GET['t'] ?? 0);
    $filialId = (int) ($_GET['f'] ?? 0);
    $body = file_get_contents('php://input');
    $ts = $_SERVER['HTTP_X_GOLPAY_TIMESTAMP'] ?? '';
    $sig = $_SERVER['HTTP_X_GOLPAY_SIGNATURE'] ?? '';
    if (!$tenantId || !$filialId || $ts === '' || $sig === '') { http_response_code(400); echo '{"error":"bad request"}'; exit; }
    if (abs(time() - (int) $ts) > 300) { http_response_code(400); echo '{"error":"stale"}'; exit; }

    $db = \System\Database::getInstance();
    $cfg = $db->fetch("SELECT webhook_secret_enc FROM golpay_config WHERE tenant_id = ? AND filial_id = ? AND ativo = TRUE", [$tenantId, $filialId]);
    $secret = $cfg ? GolPayClient::decrypt($cfg['webhook_secret_enc']) : null;
    if (!$secret) { http_response_code(401); echo '{"error":"unauthorized"}'; exit; }
    if (!hash_equals(hash_hmac('sha256', $ts . '.' . $body, $secret), $sig)) { http_response_code(401); echo '{"error":"bad signature"}'; exit; }

    $data = json_decode($body, true);
    $ext = $data['externalOrderId'] ?? '';
    // Só aceita cobranças deste tenant/filial (o prefixo é montado em golpay.php).
    if (!preg_match('/^dv-' . $tenantId . '-' . $filialId . '-(c\d+|\d+(-\d+)?)$/', $ext)) { http_response_code(200); echo '{"ignored":true}'; exit; }

    if (($data['event'] ?? '') === 'charge.paid') {
        GolPayPedido::marcarPago($db, $tenantId, $filialId, $ext);
    } elseif (in_array($data['event'] ?? '', ['charge.expired', 'charge.cancelled'], true)) {
        $db->query("UPDATE golpay_cobrancas SET status = ?, updated_at = NOW() WHERE external_order_id = ? AND status <> 'PAID'", [$data['status'] ?? 'EXPIRED', $ext]);
    }
    echo '{"ok":true}';
} catch (\Throwable $e) {
    error_log('GolPay webhook: ' . $e->getMessage());
    http_response_code(500);
    echo '{"error":"internal"}';
}
