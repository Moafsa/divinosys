<?php
/**
 * Mesas do estabelecimento logado, com o status real (ocupada = tem pedido ainda não quitado).
 * Usada pelo app de pedido no celular. Só devolve as mesas do tenant/filial da sessão.
 */
require_once __DIR__ . '/_contexto.php'; // login + $pdo, $tenantId e $filialId vindos da sessão

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $stmt = $pdo->prepare("
        SELECT m.id_mesa, m.nome,
               CASE WHEN EXISTS (
                        SELECT 1 FROM pedido p
                         WHERE p.idmesa = m.id_mesa AND p.tenant_id = m.tenant_id AND p.filial_id = m.filial_id
                           AND p.status_pagamento <> 'quitado'
                           AND LOWER(p.status) NOT IN ('finalizado', 'cancelado')
                    ) THEN 'ocupada' ELSE 'livre' END AS status
          FROM mesas m
         WHERE m.tenant_id = ? AND m.filial_id = ?
         ORDER BY NULLIF(regexp_replace(m.id_mesa, '\D', '', 'g'), '')::int NULLS LAST, m.id_mesa
    ");
    $stmt->execute([$tenantId, $filialId]);
    $mesas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // opção de delivery
    $mesas[] = ['id_mesa' => 'delivery', 'nome' => 'Delivery', 'status' => 'livre'];

    echo json_encode(['success' => true, 'mesas' => $mesas]);
} catch (\Throwable $e) {
    error_log('api/mesas.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Não foi possível carregar as mesas.']);
}
