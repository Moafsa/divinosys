<?php
/**
 * AJAX da integração GolPay: configuração, teste, criar cobrança (QR) e status.
 * Ao confirmar o pagamento, o pedido é finalizado (forma_pagamento = 'GolPay').
 */
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../system/Config.php';
require_once __DIR__ . '/../../system/Database.php';
require_once __DIR__ . '/../../system/Session.php';
require_once __DIR__ . '/../model/GolPayClient.php';
require_once __DIR__ . '/../model/GolPayPedido.php';

function out($data, int $code = 200) { ob_clean(); http_response_code($code); echo json_encode($data); exit; }

/** Cria (ou reaproveita) a cobrança GolPay do pedido. Valor sempre do banco. */
function golpayEnsureCharge($db, $client, $tenantId, $filialId, int $pedidoId): array
{
    $pedido = $db->fetch("SELECT idpedido, valor_total, valor_pago, status FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?", [$pedidoId, $tenantId, $filialId]);
    if (!$pedido) out(['success' => false, 'error' => 'Pedido não encontrado'], 404);
    if ($pedido['status'] === 'Finalizado') out(['success' => false, 'error' => 'Pedido já finalizado'], 400);
    $valor = round((float) $pedido['valor_total'] - (float) ($pedido['valor_pago'] ?? 0), 2);
    if ($valor <= 0) out(['success' => false, 'error' => 'Pedido sem saldo a cobrar'], 400);
    $ext = "dv-{$tenantId}-{$filialId}-{$pedidoId}";
    $charge = $client->createCharge($ext, $valor, $client->cashbackDoPedido($db, $tenantId, $filialId, $pedidoId));
    $db->query(
        "INSERT INTO golpay_cobrancas (tenant_id, filial_id, pedido_id, external_order_id, golpay_charge_id, valor, status)
         VALUES (?, ?, ?, ?, ?, ?, 'AWAITING_SCAN')
         ON CONFLICT (external_order_id) DO UPDATE SET golpay_charge_id = EXCLUDED.golpay_charge_id, valor = EXCLUDED.valor, status = 'AWAITING_SCAN', updated_at = NOW()",
        [$tenantId, $filialId, $pedidoId, $ext, $charge['id'] ?? null, $valor]
    );
    return ['ext' => $ext, 'valor' => $valor, 'charge' => $charge];
}

try {
    $session = \System\Session::getInstance();
    $db = \System\Database::getInstance();
    if (!$session->isLoggedIn()) out(['success' => false, 'error' => 'Não autenticado'], 401);
    $tenantId = $session->getTenantId();
    $filialId = $session->getFilialId();
    if ($filialId === null) {
        $f = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? LIMIT 1", [$tenantId]);
        $filialId = $f ? $f['id'] : null;
    }
    if (!$tenantId || !$filialId) out(['success' => false, 'error' => 'Tenant/filial não encontrados'], 400);

    $action = $_GET['action'] ?? '';
    $baseUrlDefault = getenv('GOLPAY_API_URL') ?: 'https://api.golpay.app';

    switch ($action) {
        case 'getConfig': {
            $row = $db->fetch("SELECT establishment_name, base_url, ativo FROM golpay_config WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId]);
            out(['success' => true, 'configured' => (bool) $row, 'config' => $row]);
        }
        case 'connectUrl': {
            if ((int) $session->getUserNivel() > 1) out(['success' => false, 'error' => 'Apenas administradores podem conectar o GolPay'], 403);
            $state = bin2hex(random_bytes(16));
            $_SESSION['golpay_connect_state'] = $state;
            $url = GolPayClient::webUrl() . '/pos/conectar?' . http_build_query(['client' => 'divinosys', 'redirect_uri' => GolPayClient::callbackUrl(), 'state' => $state]);
            out(['success' => true, 'url' => $url]);
        }
        case 'saveConfig': {
            // Só admin altera a chave de pagamento.
            if ((int) $session->getUserNivel() > 1) out(['success' => false, 'error' => 'Apenas administradores podem configurar o GolPay'], 403);
            $apiKey = trim($_POST['api_key'] ?? '');
            if ($apiKey === '') out(['success' => false, 'error' => 'Informe a chave de integração do GolPay'], 400);
            $client = new GolPayClient($apiKey, $baseUrlDefault);
            $me = $client->me(); // valida a chave
            // Webhook (opcional mas recomendado): recebe o pagamento na hora.
            $publicUrl = getenv('APP_PUBLIC_URL') ?: '';
            $secretEnc = null;
            if ($publicUrl && str_starts_with($publicUrl, 'https://')) {
                $wh = $client->setWebhook(rtrim($publicUrl, '/') . '/webhook/golpay.php?t=' . (int) $tenantId . '&f=' . (int) $filialId);
                $secretEnc = GolPayClient::encrypt($wh['secret']);
            }
            $db->query(
                "INSERT INTO golpay_config (tenant_id, filial_id, api_key_enc, webhook_secret_enc, base_url, establishment_name, ativo, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, TRUE, NOW())
                 ON CONFLICT (tenant_id, filial_id) DO UPDATE SET api_key_enc = EXCLUDED.api_key_enc, webhook_secret_enc = EXCLUDED.webhook_secret_enc,
                   base_url = EXCLUDED.base_url, establishment_name = EXCLUDED.establishment_name, ativo = TRUE, updated_at = NOW()",
                [$tenantId, $filialId, GolPayClient::encrypt($apiKey), $secretEnc, $baseUrlDefault, $me['name'] ?? null]
            );
            out(['success' => true, 'establishment' => $me['name'] ?? null, 'cashbackPercent' => $me['cashbackPercent'] ?? null, 'webhook' => $secretEnc !== null]);
        }
        case 'getCategorias': {
            // Categorias são por filial. As linhas sem filial (NULL) são sobras sem produtos e duplicavam a lista;
            // só entram como alternativa quando a filial não tem categorias próprias.
            $sqlCats = "SELECT c.id, c.nome, g.percentual,
                               (SELECT COUNT(*) FROM produtos p WHERE p.categoria_id = c.id AND p.tenant_id = c.tenant_id) AS produtos
                          FROM categorias c
                          LEFT JOIN golpay_cashback_categoria g ON g.categoria_id = c.id AND g.tenant_id = c.tenant_id AND g.filial_id = ?
                         WHERE c.tenant_id = ? AND c.filial_id %s
                         ORDER BY c.nome";
            $cats = $db->fetchAll(sprintf($sqlCats, '= ?'), [$filialId, $tenantId, $filialId]);
            if (!$cats) $cats = $db->fetchAll(sprintf($sqlCats, 'IS NULL'), [$filialId, $tenantId]);
            foreach ($cats as &$cat) { $cat['produtos'] = (int) $cat['produtos']; } unset($cat);
            $padrao = null;
            $client = GolPayClient::forTenant($db, $tenantId, $filialId);
            if ($client) { try { $padrao = round(((float) ($client->me()['cashbackPercent'] ?? 0)) * 100, 2); } catch (\Throwable $e) {} }
            out(['success' => true, 'padrao' => $padrao, 'categorias' => $cats]);
        }
        case 'saveCategorias': {
            if ((int) $session->getUserNivel() > 1) out(['success' => false, 'error' => 'Apenas administradores'], 403);
            $dados = json_decode($_POST['categorias'] ?? '[]', true);
            if (!is_array($dados)) out(['success' => false, 'error' => 'Dados inválidos'], 400);
            foreach ($dados as $catId => $pct) {
                $catId = (int) $catId;
                $dono = $db->fetch("SELECT id FROM categorias WHERE id = ? AND tenant_id = ? AND (filial_id = ? OR filial_id IS NULL)", [$catId, $tenantId, $filialId]);
                if (!$dono) continue; // nunca grava categoria de outro tenant/filial
                if ($pct === '' || $pct === null) {
                    $db->query("DELETE FROM golpay_cashback_categoria WHERE tenant_id = ? AND filial_id = ? AND categoria_id = ?", [$tenantId, $filialId, $catId]);
                    continue;
                }
                $v = (float) str_replace(',', '.', (string) $pct);
                if ($v < 0 || $v > 30) out(['success' => false, 'error' => 'O cashback deve ficar entre 0% e 30%'], 400);
                $db->query(
                    "INSERT INTO golpay_cashback_categoria (tenant_id, filial_id, categoria_id, percentual, updated_at) VALUES (?, ?, ?, ?, NOW())
                     ON CONFLICT (tenant_id, filial_id, categoria_id) DO UPDATE SET percentual = EXCLUDED.percentual, updated_at = NOW()",
                    [$tenantId, $filialId, $catId, $v]
                );
            }
            out(['success' => true]);
        }
        case 'disable': {
            if ((int) $session->getUserNivel() > 1) out(['success' => false, 'error' => 'Apenas administradores'], 403);
            try { $c = GolPayClient::forTenant($db, $tenantId, $filialId); if ($c) $c->disconnect(); } catch (\Throwable $e) { error_log('GolPay disconnect: ' . $e->getMessage()); }
            $db->query("DELETE FROM golpay_config WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId]);
            out(['success' => true]);
        }
        case 'createCharge': {
            $client = GolPayClient::forTenant($db, $tenantId, $filialId);
            if (!$client) out(['success' => false, 'error' => 'GolPay não configurado para esta filial'], 400);
            $r = golpayEnsureCharge($db, $client, $tenantId, $filialId, (int) ($_POST['pedido_id'] ?? 0));
            out(['success' => true, 'externalOrderId' => $r['ext'], 'valor' => $r['valor'], 'qrPngBase64' => $r['charge']['qrPngBase64'] ?? null, 'expiresAt' => $r['charge']['expiresAt'] ?? null]);
        }
        case 'manualCashback': {
            // Venda paga em dinheiro/maquininha: dá cashback GolPay ao cliente (telefone/CPF).
            // O FGOL do cashback sai da carteira do restaurante; se faltar, devolve link de compra.
            $client = GolPayClient::forTenant($db, $tenantId, $filialId);
            if (!$client) out(['success' => false, 'error' => 'GolPay não configurado para esta filial'], 400);
            $payer = array_filter([
                'payerPhone' => trim($_POST['phone'] ?? ''),
                'payerCpf' => trim($_POST['cpf'] ?? ''),
                'payerOtpCode' => trim($_POST['otp'] ?? ''),
            ], fn($v) => $v !== '');
            if (empty($payer['payerPhone']) && empty($payer['payerCpf'])) out(['success' => false, 'error' => 'Informe o telefone ou CPF do cliente'], 400);
            $r = golpayEnsureCharge($db, $client, $tenantId, $filialId, (int) ($_POST['pedido_id'] ?? 0));
            [$http, $res] = $client->settleManual($r['ext'], $payer);
            if ($http >= 400) {
                out(['success' => false, 'error' => $res['error'] ?? 'Falha ao registrar o cashback', 'needsOtp' => !empty($res['needsOtp']),
                     'needsRecharge' => !empty($res['needsRecharge']), 'shortfallBrl' => $res['shortfallBrl'] ?? null, 'rechargeUrl' => $res['rechargeUrl'] ?? null]);
            }
            // Cobrança paga no GolPay; o pedido NÃO é fechado aqui — o caixa fecha com a forma de pagamento real.
            GolPayPedido::marcarPago($db, $tenantId, $filialId, $r['ext'], false);
            out(['success' => true]);
        }
        case 'status': {
            $ext = $_GET['external_order_id'] ?? '';
            $cob = $db->fetch("SELECT * FROM golpay_cobrancas WHERE external_order_id = ? AND tenant_id = ? AND filial_id = ?", [$ext, $tenantId, $filialId]);
            if (!$cob) out(['success' => false, 'error' => 'Cobrança não encontrada'], 404);
            if ($cob['status'] === 'PAID') out(['success' => true, 'status' => 'PAID']);
            $client = GolPayClient::forTenant($db, $tenantId, $filialId);
            if (!$client) out(['success' => false, 'error' => 'GolPay não configurado'], 400);
            $st = $client->chargeStatus($ext);
            $status = $st['status'] ?? 'UNKNOWN';
            if ($status === 'PAID') GolPayPedido::marcarPago($db, $tenantId, $filialId, $ext);
            elseif (in_array($status, ['EXPIRED', 'CANCELLED'], true)) {
                $db->query("UPDATE golpay_cobrancas SET status = ?, updated_at = NOW() WHERE external_order_id = ?", [$status, $ext]);
            }
            out(['success' => true, 'status' => $status, 'cashbackAmount' => $st['cashbackAmount'] ?? null]);
        }
        default:
            out(['success' => false, 'error' => 'Ação inválida'], 400);
    }
} catch (\Throwable $e) {
    error_log('GolPay AJAX: ' . $e->getMessage());
    out(['success' => false, 'error' => $e->getMessage()], 500);
}
