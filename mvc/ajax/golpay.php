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
require_once __DIR__ . '/../model/GolPayMenu.php';

function out($data, int $code = 200) { ob_clean(); http_response_code($code); echo json_encode($data); exit; }

/**
 * Resolve o alvo da cobrança a partir do POST: um pedido (pedido_id) ou uma mesa (mesa_id).
 * Tudo vem do banco: o navegador só diz qual pedido/mesa.
 * @return array ['escopo','id','pedidos'=>int[],'saldo'=>float,'totalLiquido'=>float]
 */
function golpayAlvo($db, $tenantId, $filialId): array
{
    $mesaId = trim((string) ($_POST['mesa_id'] ?? ''));
    if ($mesaId !== '' && $mesaId !== '999') {
        $pedidos = GolPayPedido::pedidosAbertosMesa($db, $tenantId, $filialId, $mesaId);
        if (!$pedidos) out(['success' => false, 'error' => 'A mesa não tem pedidos em aberto'], 400);
        $saldo = 0.0; $liquido = 0.0; $ids = [];
        foreach ($pedidos as $p) {
            $ids[] = (int) $p['idpedido'];
            $saldo += max(0, (float) ($p['saldo_devedor'] ?? 0));
            $liquido += GolPayPedido::totalLiquidoPedido($db, $tenantId, $filialId, (int) $p['idpedido']);
        }
        return ['escopo' => 'mesa', 'id' => $mesaId, 'pedidos' => $ids, 'saldo' => $saldo, 'totalLiquido' => $liquido];
    }
    $pedidoId = (int) ($_POST['pedido_id'] ?? 0);
    $pedido = $db->fetch("SELECT idpedido, status FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?", [$pedidoId, $tenantId, $filialId]);
    if (!$pedido) out(['success' => false, 'error' => 'Pedido não encontrado'], 404);
    if (in_array(trim((string) $pedido['status']), ['Finalizado', 'Cancelado'], true)) out(['success' => false, 'error' => 'Pedido já finalizado'], 400);
    return [
        'escopo' => 'pedido', 'id' => $pedidoId, 'pedidos' => [$pedidoId],
        'saldo' => GolPayPedido::saldoPedido($db, $tenantId, $filialId, $pedidoId),
        'totalLiquido' => GolPayPedido::totalLiquidoPedido($db, $tenantId, $filialId, $pedidoId),
    ];
}

/**
 * Cria (ou reaproveita) uma cobrança GolPay de um VALOR (parcial) do pedido/mesa.
 * modo 'pix': recebido pelo GolPay e lançado como pagamento quando confirmar.
 * modo 'cashback': a pessoa pagou em dinheiro/maquininha; só concede o cashback sobre esse valor.
 * Cada tentativa tem identificador próprio (o GolPay não altera uma cobrança já criada), e o percentual
 * do cashback é calculado agora sobre os itens do pedido/mesa.
 */
function golpayCriarCobranca($db, $client, $tenantId, $filialId, array $alvo, float $valor, string $modo, string $nome, string $telefone): array
{
    $valor = round($valor, 2);
    if ($valor <= 0) out(['success' => false, 'error' => 'Informe um valor maior que zero'], 400);
    $limite = $modo === 'pix' ? $alvo['saldo'] : $alvo['totalLiquido'];
    if ($valor > $limite + 0.01) {
        out(['success' => false, 'error' => sprintf('O valor (R$ %s) passa do %s (R$ %s)', number_format($valor, 2, ',', '.'), $modo === 'pix' ? 'saldo a pagar' : 'total', number_format($limite, 2, ',', '.'))], 400);
    }
    $pct = $client->cashbackDosPedidos($db, $tenantId, $filialId, $alvo['pedidos']);
    $pctDb = $pct === null ? null : round($pct, 4);
    $col = $alvo['escopo'] === 'mesa' ? 'mesa_id' : 'pedido_id';

    // Cashback: não passa do total (evita dar cashback duas vezes sobre o mesmo consumo).
    if ($modo === 'cashback') {
        $ja = $db->fetch(
            "SELECT COALESCE(SUM(valor), 0) AS t FROM golpay_cobrancas WHERE tenant_id = ? AND filial_id = ? AND modo = 'cashback' AND status = 'PAID' AND $col = ? "
            . "AND created_at >= (SELECT MIN(created_at) FROM pedido WHERE idpedido IN (" . implode(',', array_map('intval', $alvo['pedidos'])) . "))",
            [$tenantId, $filialId, (string) $alvo['id']]
        );
        if ((float) $ja['t'] + $valor > $alvo['totalLiquido'] + 0.01) {
            out(['success' => false, 'error' => 'Esse valor somado ao cashback já dado passa do total do pedido'], 400);
        }
    }

    // Reaproveita uma cobrança aberta idêntica (clique repetido, código por WhatsApp, recarga de FGOL).
    $reuso = $db->fetch(
        "SELECT id, external_order_id FROM golpay_cobrancas WHERE tenant_id = ? AND filial_id = ? AND $col = ? AND modo = ? AND status = 'AWAITING_SCAN'
            AND ABS(valor - ?) < 0.005 AND created_at > NOW() - INTERVAL '10 minutes'
            AND ((cashback_percent IS NULL AND ?::numeric IS NULL) OR ABS(COALESCE(cashback_percent, 0) - COALESCE(?::numeric, 0)) < 0.00005)
          ORDER BY id DESC LIMIT 1",
        [$tenantId, $filialId, (string) $alvo['id'], $modo, $valor, $pctDb, $pctDb]
    );
    if ($reuso) {
        $ext = $reuso['external_order_id'];
    } else {
        $nova = $db->fetch(
            "INSERT INTO golpay_cobrancas (tenant_id, filial_id, pedido_id, mesa_id, external_order_id, valor, status, modo, cashback_percent, nome_cliente, telefone_cliente)
             VALUES (?, ?, ?, ?, ?, ?, 'AWAITING_SCAN', ?, ?, ?, ?) RETURNING id",
            [$tenantId, $filialId, $alvo['escopo'] === 'pedido' ? $alvo['id'] : null, $alvo['escopo'] === 'mesa' ? $alvo['id'] : null,
             'tmp-' . bin2hex(random_bytes(8)), $valor, $modo, $pctDb, $nome !== '' ? mb_substr($nome, 0, 120) : null, $telefone !== '' ? mb_substr($telefone, 0, 30) : null]
        );
        $ext = "dv-{$tenantId}-{$filialId}-c{$nova['id']}";
        $db->query("UPDATE golpay_cobrancas SET external_order_id = ? WHERE id = ?", [$ext, $nova['id']]);
    }
    try {
        $charge = $client->createCharge($ext, $valor, $pct);
    } catch (\Throwable $e) {
        $db->query("UPDATE golpay_cobrancas SET status = 'CANCELLED', updated_at = NOW() WHERE external_order_id = ? AND status = 'AWAITING_SCAN'", [$ext]);
        throw $e;
    }
    $db->query("UPDATE golpay_cobrancas SET golpay_charge_id = ?, updated_at = NOW() WHERE external_order_id = ?", [$charge['id'] ?? null, $ext]);
    return ['ext' => $ext, 'valor' => $valor, 'charge' => $charge, 'percentual' => $pct];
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
            out(['success' => true, 'configured' => (bool) $row, 'config' => $row, 'menu' => $row ? GolPayMenu::resumo($db, (int) $tenantId, (int) $filialId) : null]);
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
        case 'syncMenu': {
            // Reenfileira o cardápio inteiro (o envio segue em segundo plano, respeitando o limite do GolPay).
            if ((int) $session->getUserNivel() > 1) out(['success' => false, 'error' => 'Apenas administradores'], 403);
            $n = GolPayMenu::enfileirarTudo($db, (int) $tenantId, (int) $filialId);
            GolPayMenu::dispararSegundoPlano();
            out(['success' => true, 'enfileirados' => $n]);
        }
        case 'disable': {
            if ((int) $session->getUserNivel() > 1) out(['success' => false, 'error' => 'Apenas administradores'], 403);
            try { $c = GolPayClient::forTenant($db, $tenantId, $filialId); if ($c) $c->disconnect(); } catch (\Throwable $e) { error_log('GolPay disconnect: ' . $e->getMessage()); }
            $db->query("DELETE FROM golpay_config WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId]);
            out(['success' => true]);
        }
        case 'createCharge': {
            // Recebimento pelo GolPay (PIX/FGOL) de um valor parcial do pedido ou da mesa.
            $client = GolPayClient::forTenant($db, $tenantId, $filialId);
            if (!$client) out(['success' => false, 'error' => 'GolPay não configurado para esta filial'], 400);
            $alvo = golpayAlvo($db, $tenantId, $filialId);
            $r = golpayCriarCobranca($db, $client, $tenantId, $filialId, $alvo, (float) str_replace(',', '.', (string) ($_POST['valor'] ?? 0)), 'pix',
                trim($_POST['nome_cliente'] ?? ''), trim($_POST['telefone_cliente'] ?? ''));
            out(['success' => true, 'externalOrderId' => $r['ext'], 'valor' => $r['valor'], 'cashbackPercent' => $r['percentual'],
                 'qrPngBase64' => $r['charge']['qrPngBase64'] ?? null, 'expiresAt' => $r['charge']['expiresAt'] ?? null]);
        }
        case 'manualCashback': {
            // Quem pagou em dinheiro/maquininha ganha o cashback GolPay sobre o valor que pagou (telefone do cliente).
            // O FGOL do cashback sai da carteira do restaurante; se faltar, devolve link de compra.
            $client = GolPayClient::forTenant($db, $tenantId, $filialId);
            if (!$client) out(['success' => false, 'error' => 'GolPay não configurado para esta filial'], 400);
            $payer = array_filter([
                'payerPhone' => trim($_POST['phone'] ?? ''),
                'payerCpf' => trim($_POST['cpf'] ?? ''),
                'payerOtpCode' => trim($_POST['otp'] ?? ''),
            ], fn($v) => $v !== '');
            if (empty($payer['payerPhone']) && empty($payer['payerCpf'])) out(['success' => false, 'error' => 'Informe o telefone ou CPF do cliente'], 400);
            $alvo = golpayAlvo($db, $tenantId, $filialId);
            $r = golpayCriarCobranca($db, $client, $tenantId, $filialId, $alvo, (float) str_replace(',', '.', (string) ($_POST['valor'] ?? 0)), 'cashback', '', (string) ($payer['payerPhone'] ?? ''));
            [$http, $res] = $client->settleManual($r['ext'], $payer);
            if ($http >= 400) {
                out(['success' => false, 'error' => $res['error'] ?? 'Falha ao registrar o cashback', 'needsOtp' => !empty($res['needsOtp']),
                     'needsRecharge' => !empty($res['needsRecharge']), 'shortfallBrl' => $res['shortfallBrl'] ?? null, 'rechargeUrl' => $res['rechargeUrl'] ?? null]);
            }
            // Só confirma o cashback; o pagamento em si é lançado pelo caixa com a forma real (Dinheiro, Cartão...).
            GolPayPedido::marcarPago($db, $tenantId, $filialId, $r['ext']);
            out(['success' => true, 'valor' => $r['valor'], 'cashbackPercent' => $r['percentual']]);
        }
        case 'status': {
            $ext = $_GET['external_order_id'] ?? '';
            $cob = $db->fetch("SELECT * FROM golpay_cobrancas WHERE external_order_id = ? AND tenant_id = ? AND filial_id = ?", [$ext, $tenantId, $filialId]);
            if (!$cob) out(['success' => false, 'error' => 'Cobrança não encontrada'], 404);
            $status = $cob['status'];
            if ($status !== 'PAID') {
                $client = GolPayClient::forTenant($db, $tenantId, $filialId);
                if (!$client) out(['success' => false, 'error' => 'GolPay não configurado'], 400);
                $st = $client->chargeStatus($ext);
                $status = $st['status'] ?? 'UNKNOWN';
                if (in_array($status, ['EXPIRED', 'CANCELLED'], true)) {
                    $db->query("UPDATE golpay_cobrancas SET status = ?, updated_at = NOW() WHERE external_order_id = ? AND status <> 'PAID'", [$status, $ext]);
                }
            }
            if ($status === 'PAID') {
                $m = GolPayPedido::marcarPago($db, $tenantId, $filialId, $ext, $session->get('user_id'));
                out(['success' => true, 'status' => 'PAID', 'registrado' => $m['registrado'], 'erro' => $m['erro'], 'resultado' => $m['resultado']]);
            }
            out(['success' => true, 'status' => $status]);
        }
        case 'pendentes': {
            // Pagamentos já confirmados no GolPay que ainda não foram lançados no pedido/mesa (rede de segurança).
            $mesaId = trim((string) ($_GET['mesa_id'] ?? '')); $pedidoId = (int) ($_GET['pedido_id'] ?? 0);
            $rows = $db->fetchAll(
                "SELECT external_order_id, valor, erro_registro, paid_at FROM golpay_cobrancas
                  WHERE tenant_id = ? AND filial_id = ? AND modo = 'pix' AND status = 'PAID' AND pagamento_registrado_em IS NULL
                    AND (pedido_id = ? OR (mesa_id IS NOT NULL AND mesa_id = ?)) ORDER BY id",
                [$tenantId, $filialId, $pedidoId, $mesaId]
            );
            out(['success' => true, 'pendentes' => $rows]);
        }
        case 'lancar': {
            $m = GolPayPedido::lancarPagamento($db, $tenantId, $filialId, (string) ($_POST['external_order_id'] ?? ''), $session->get('user_id'));
            out(['success' => $m['registrado'], 'registrado' => $m['registrado'], 'erro' => $m['erro'], 'resultado' => $m['resultado']]);
        }
        default:
            out(['success' => false, 'error' => 'Ação inválida'], 400);
    }
} catch (\Throwable $e) {
    error_log('GolPay AJAX: ' . $e->getMessage());
    out(['success' => false, 'error' => $e->getMessage()], 500);
}
