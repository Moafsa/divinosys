<?php
/**
 * IA da plataforma (OpenRouter), só para o superadmin.
 * Ações: get (configuração + lista de modelos), save, test.
 * Acesso estrito: exige sessão real com nível 999 (não cria sessão temporária).
 * A chave nunca volta ao navegador: só os 4 últimos caracteres.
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
require_once __DIR__ . '/../../system/LLMClient.php';
require_once __DIR__ . '/../model/GolPayClient.php';

function out($data, int $code = 200) { ob_clean(); http_response_code($code); echo json_encode($data); exit; }

$session = \System\Session::getInstance();
if (!$session->isLoggedIn() || (int) $session->getUserNivel() !== 999) {
    out(['success' => false, 'error' => 'Acesso negado'], 403);
}

$db = \System\Database::getInstance();
$action = $_POST['action'] ?? $_GET['action'] ?? '';

function modelosDoPost(): array
{
    $lista = [];
    foreach (['modelo_principal', 'modelo_fallback1', 'modelo_fallback2'] as $c) {
        $m = trim((string) ($_POST[$c] ?? ''));
        if ($m !== '' && !\System\LLMClient::modeloUsavel($m)) {
            out(['success' => false, 'error' => preg_match('/:batch$/i', $m)
                ? "\"$m\" é uma variante só para processamento em lote e não funciona no chat. Escolha o mesmo modelo sem o \":batch\"."
                : 'Modelo inválido: ' . $m], 400);
        }
        $lista[$c] = $m;
    }
    return $lista;
}

try {
    switch ($action) {
        case 'get':
            $row = $db->fetch("SELECT api_key_enc, modelo_principal, modelo_fallback1, modelo_fallback2, atualizado_em FROM ia_config WHERE id = 1") ?: [];
            $chave = \GolPayClient::decrypt($row['api_key_enc'] ?? null);
            $modelos = [];
            $erroModelos = null;
            try { $modelos = \System\LLMClient::catalogo(); } catch (\Throwable $e) { $erroModelos = $e->getMessage(); }
            out([
                'success' => true,
                'tem_chave' => (bool) $chave,
                'chave_final' => $chave ? substr($chave, -4) : null,
                'modelo_principal' => $row['modelo_principal'] ?? '',
                'modelo_fallback1' => $row['modelo_fallback1'] ?? '',
                'modelo_fallback2' => $row['modelo_fallback2'] ?? '',
                'atualizado_em' => $row['atualizado_em'] ?? null,
                'modelos' => $modelos,
                'erro_modelos' => $erroModelos,
            ]);

        case 'save':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['success' => false, 'error' => 'Método inválido'], 405);
            $m = modelosDoPost();
            if ($m['modelo_principal'] === '') out(['success' => false, 'error' => 'Escolha o modelo principal'], 400);
            $chave = trim((string) ($_POST['api_key'] ?? ''));
            if ($chave !== '' && !preg_match('/^sk-or-[A-Za-z0-9_\-]{10,}$/', $chave)) {
                out(['success' => false, 'error' => 'A chave da OpenRouter começa com "sk-or-". Confira se copiou a chave certa.'], 400);
            }
            $existe = $db->fetch("SELECT api_key_enc FROM ia_config WHERE id = 1");
            if (!$chave && empty($existe['api_key_enc'])) out(['success' => false, 'error' => 'Informe a chave da OpenRouter'], 400);
            $enc = $chave !== '' ? \GolPayClient::encrypt($chave) : ($existe['api_key_enc'] ?? null);
            $db->query(
                "INSERT INTO ia_config (id, api_key_enc, modelo_principal, modelo_fallback1, modelo_fallback2, atualizado_em)
                 VALUES (1, ?, ?, ?, ?, NOW())
                 ON CONFLICT (id) DO UPDATE SET api_key_enc = EXCLUDED.api_key_enc, modelo_principal = EXCLUDED.modelo_principal,
                     modelo_fallback1 = EXCLUDED.modelo_fallback1, modelo_fallback2 = EXCLUDED.modelo_fallback2, atualizado_em = NOW()",
                [$enc, $m['modelo_principal'], $m['modelo_fallback1'] ?: null, $m['modelo_fallback2'] ?: null]
            );
            \System\LLMClient::limparCache();
            error_log('IA: configuração da plataforma atualizada pelo superadmin #' . $session->getUserId());
            out(['success' => true]);

        case 'test':
            // Testa cada modelo configurado, um por vez, com a chave salva: uma frase curta, custo mínimo.
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['success' => false, 'error' => 'Método inválido'], 405);
            $cfg = \System\LLMClient::config(true);
            if (!$cfg['chave'] || !$cfg['modelos']) out(['success' => false, 'error' => 'Salve a chave e o modelo principal antes de testar'], 400);
            $res = [];
            foreach ($cfg['modelos'] as $modelo) {
                $t0 = microtime(true);
                $ch = curl_init(\System\LLMClient::baseUrl() . '/chat/completions');
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 45,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $cfg['chave'], 'X-Title: Divino Delivery'],
                    CURLOPT_POSTFIELDS => json_encode(['model' => $modelo, 'max_tokens' => 20, 'messages' => [['role' => 'user', 'content' => 'Responda apenas: OK']]]),
                ]);
                $resp = curl_exec($ch); $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
                $j = json_decode((string) $resp, true);
                $ok = !$cerr && $http === 200 && !empty($j['choices']) && empty($j['error']);
                $msg = $ok ? null : ($cerr ?: ($j['error']['message'] ?? ('HTTP ' . $http)));
                $res[] = ['modelo' => $modelo, 'ok' => $ok, 'ms' => (int) round((microtime(true) - $t0) * 1000), 'erro' => $msg ? mb_substr((string) $msg, 0, 200) : null];
            }
            out(['success' => true, 'resultados' => $res]);

        default:
            out(['success' => false, 'error' => 'Ação inválida'], 400);
    }
} catch (\Throwable $e) {
    error_log('superadmin_ia: ' . $e->getMessage());
    out(['success' => false, 'error' => 'Erro interno'], 500);
}
