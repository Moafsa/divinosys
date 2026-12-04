<?php
/**
 * Contexto autenticado das APIs de exportação/importação.
 *
 * Exige usuário logado e entrega, a partir da SESSÃO: $pdo (mesma conexão do sistema), $tenantId e $filialId.
 * Antes, esses arquivos abriam uma conexão própria, fixavam tenant 1/filial 1 e não pediam login.
 */
require_once __DIR__ . '/../vendor/autoload.php';

$__sessao = \System\Session::getInstance();

if (!$__sessao->isLoggedIn()) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Faça login para continuar.']);
    exit;
}

$tenantId = (int)$__sessao->getTenantId();
$filialId = (int)$__sessao->getFilialId();
if ($tenantId <= 0 || $filialId <= 0) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Estabelecimento não definido na sessão.']);
    exit;
}

$pdo = \System\Database::getInstance()->getConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
