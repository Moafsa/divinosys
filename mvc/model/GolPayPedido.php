<?php
/** Marca a cobrança GolPay como paga e finaliza o pedido (idempotente). */
class GolPayPedido
{
    /** $finalizar=false: só registra a cobrança como paga (cashback dado), sem fechar o pedido (venda em dinheiro/maquininha). */
    public static function marcarPago($db, $tenantId, $filialId, string $externalOrderId, bool $finalizar = true): bool
    {
        $cob = $db->fetch("SELECT * FROM golpay_cobrancas WHERE external_order_id = ? AND tenant_id = ? AND filial_id = ?", [$externalOrderId, $tenantId, $filialId]);
        if (!$cob) return false;
        if ($cob['status'] === 'PAID') return true;
        $db->beginTransaction();
        try {
            // UPDATE condicional: só uma chamada (webhook ou polling) finaliza.
            $n = $db->rowCount("UPDATE golpay_cobrancas SET status = 'PAID', paid_at = NOW(), updated_at = NOW() WHERE external_order_id = ? AND status <> 'PAID'", [$externalOrderId]);
            if ($n > 0 && $finalizar) {
                $pedido = $db->fetch("SELECT idmesa FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?", [$cob['pedido_id'], $tenantId, $filialId]);
                $db->query(
                    "UPDATE pedido SET status = 'Finalizado', forma_pagamento = 'GolPay', valor_pago = valor_total WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                    [$cob['pedido_id'], $tenantId, $filialId]
                );
                if ($pedido && (string) $pedido['idmesa'] !== '999') {
                    $db->query("UPDATE mesas SET status = '1' WHERE id_mesa = ? AND tenant_id = ? AND filial_id = ?", [$pedido['idmesa'], $tenantId, $filialId]);
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
        return true;
    }
}
