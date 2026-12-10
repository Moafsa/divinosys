<?php
/**
 * Lançamento dos pagamentos GolPay no sistema.
 *
 * O GolPay é uma forma de pagamento como as outras: o valor pode ser parcial (uma pessoa da mesa paga a
 * parte dela) e vira uma linha em pagamentos_pedido. O pedido só é Finalizado quando o saldo chega a zero,
 * com as mesmas regras de pagamentos_parciais.php (descontos, status_pagamento, liberação da mesa).
 */
class GolPayPedido
{
    private const ABERTOS = "COALESCE(NULLIF(TRIM(status), ''), 'Pendente') NOT IN ('Finalizado', 'Cancelado') AND COALESCE(status_pagamento, '') != 'quitado'";

    /** Pedidos em aberto de uma mesa (mesma regra do fechamento de mesa). */
    public static function pedidosAbertosMesa($db, $tenantId, $filialId, $mesaId, bool $travar = false): array
    {
        return $db->fetchAll(
            "SELECT idpedido, saldo_devedor, valor_total, status_pagamento, status, created_at FROM pedido
              WHERE idmesa = ? AND " . self::ABERTOS . " AND tenant_id = ? AND filial_id = ? ORDER BY created_at ASC" . ($travar ? ' FOR UPDATE' : ''),
            [$mesaId, $tenantId, $filialId]
        );
    }

    public static function totalDescontos($db, $tenantId, $filialId, $pedidoId): float
    {
        $r = $db->fetch("SELECT COALESCE(SUM(valor_desconto), 0) AS t FROM descontos_aplicados WHERE pedido_id = ? AND tenant_id = ? AND filial_id = ?", [$pedidoId, $tenantId, $filialId]);
        return (float) ($r['t'] ?? 0);
    }

    public static function totalPago($db, $tenantId, $filialId, $pedidoId): float
    {
        $r = $db->fetch("SELECT COALESCE(SUM(CASE WHEN forma_pagamento != 'DESCONTO' THEN valor_pago ELSE 0 END), 0) AS t FROM pagamentos_pedido WHERE pedido_id = ? AND tenant_id = ? AND filial_id = ?", [$pedidoId, $tenantId, $filialId]);
        return (float) ($r['t'] ?? 0);
    }

    /** Total do pedido já descontado (o que realmente precisa ser pago). */
    public static function totalLiquidoPedido($db, $tenantId, $filialId, $pedidoId): float
    {
        $p = $db->fetch("SELECT valor_total FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?", [$pedidoId, $tenantId, $filialId]);
        return (float) ($p['valor_total'] ?? 0) - self::totalDescontos($db, $tenantId, $filialId, $pedidoId);
    }

    public static function saldoPedido($db, $tenantId, $filialId, $pedidoId): float
    {
        return max(0, self::totalLiquidoPedido($db, $tenantId, $filialId, $pedidoId) - self::totalPago($db, $tenantId, $filialId, $pedidoId));
    }

    /**
     * Lança um pagamento (parcial ou total) num pedido. Deve rodar dentro de uma transação do chamador.
     * @return array ['quitado' => bool, 'saldo' => float, 'mesa_liberada' => bool]
     */
    public static function registrarNoPedido($db, $tenantId, $filialId, $pedidoId, float $valor, string $forma, ?string $nome, ?string $telefone, ?string $descricao, $usuarioId = null): array
    {
        if ($valor <= 0) throw new \Exception('O valor do pagamento deve ser maior que zero');
        $pedido = $db->fetch("SELECT idpedido, valor_total, status, idmesa FROM pedido WHERE idpedido = ? AND tenant_id = ? AND filial_id = ? FOR UPDATE", [$pedidoId, $tenantId, $filialId]);
        if (!$pedido) throw new \Exception('Pedido não encontrado');
        $status = trim((string) ($pedido['status'] ?? '')) ?: 'Pendente';
        if (in_array($status, ['Finalizado', 'Cancelado'], true)) throw new \Exception('Pedido já finalizado ou cancelado');

        $liquido = (float) $pedido['valor_total'] - self::totalDescontos($db, $tenantId, $filialId, $pedidoId);
        $novoPago = self::totalPago($db, $tenantId, $filialId, $pedidoId) + $valor;
        if ($novoPago > $liquido + 0.01) {
            throw new \Exception(sprintf('O valor (R$ %.2f) passa do saldo do pedido (R$ %.2f)', $valor, $liquido - ($novoPago - $valor)));
        }
        $saldo = max(0, $liquido - $novoPago);
        $quitado = $saldo <= 0.005;

        $db->insert('pagamentos_pedido', [
            'pedido_id' => $pedidoId, 'valor_pago' => $valor, 'forma_pagamento' => $forma,
            'nome_cliente' => $nome ?: null, 'telefone_cliente' => $telefone ?: null, 'descricao' => $descricao ?: null,
            'usuario_id' => $usuarioId, 'tenant_id' => $tenantId, 'filial_id' => $filialId,
        ]);

        $upd = ['valor_pago' => $novoPago, 'saldo_devedor' => $saldo, 'status_pagamento' => $quitado ? 'quitado' : 'parcial'];
        if ($quitado) {
            $upd['status'] = 'Finalizado';
            if ($nome) $upd['cliente'] = $nome;
            if ($telefone) $upd['telefone_cliente'] = $telefone;
        }
        $db->update('pedido', $upd, 'idpedido = ? AND tenant_id = ? AND filial_id = ?', [$pedidoId, $tenantId, $filialId]);

        $mesaLiberada = false;
        if ($quitado && $pedido['idmesa'] && (string) $pedido['idmesa'] !== '999') {
            $outros = $db->fetch(
                "SELECT COUNT(*) AS n FROM pedido WHERE idmesa = ? AND idpedido != ? AND " . self::ABERTOS . " AND tenant_id = ? AND filial_id = ?",
                [$pedido['idmesa'], $pedidoId, $tenantId, $filialId]
            );
            if ((int) $outros['n'] === 0) {
                $db->update('mesas', ['status' => '1', 'cliente_nome' => null, 'cliente_telefone' => null], 'id_mesa = ? AND tenant_id = ? AND filial_id = ?', [(string) $pedido['idmesa'], $tenantId, $filialId]);
                $mesaLiberada = true;
            }
        }
        return ['quitado' => $quitado, 'saldo' => $saldo, 'mesa_liberada' => $mesaLiberada];
    }

    /**
     * Lança um pagamento da mesa, distribuído pelos pedidos em aberto (mais antigos primeiro), como no
     * fechamento de mesa. Deve rodar dentro de uma transação do chamador.
     * @return array ['saldo_restante' => float, 'mesa_liberada' => bool]
     */
    public static function registrarNaMesa($db, $tenantId, $filialId, $mesaId, float $valor, string $forma, ?string $nome, ?string $telefone, ?string $descricao, $usuarioId = null): array
    {
        if ($valor <= 0) throw new \Exception('O valor do pagamento deve ser maior que zero');
        $pedidos = self::pedidosAbertosMesa($db, $tenantId, $filialId, $mesaId, true);
        if (!$pedidos) throw new \Exception('A mesa não tem pedidos em aberto');
        $saldoMesa = 0.0;
        foreach ($pedidos as $p) $saldoMesa += max(0, (float) ($p['saldo_devedor'] ?? 0));
        if ($valor > $saldoMesa + 0.01) {
            throw new \Exception(sprintf('O valor (R$ %.2f) passa do saldo da mesa (R$ %.2f)', $valor, $saldoMesa));
        }

        $resto = $valor;
        foreach ($pedidos as $p) {
            if ($resto <= 0.004) break;
            $pagar = min($resto, max(0, (float) ($p['saldo_devedor'] ?? 0)));
            if ($pagar <= 0.004) continue;
            $pid = (int) $p['idpedido'];
            $db->insert('pagamentos_pedido', [
                'pedido_id' => $pid, 'valor_pago' => $pagar, 'forma_pagamento' => $forma,
                'nome_cliente' => $nome, 'telefone_cliente' => $telefone, 'descricao' => $descricao,
                'usuario_id' => $usuarioId, 'tenant_id' => $tenantId, 'filial_id' => $filialId,
            ]);
            $pago = self::totalPago($db, $tenantId, $filialId, $pid);
            $novoSaldo = max(0, self::totalLiquidoPedido($db, $tenantId, $filialId, $pid) - $pago);
            $statusAtual = trim((string) ($p['status'] ?? '')) ?: 'Pendente';
            $novoStatusPag = 'pendente'; $novoStatus = $statusAtual;
            if ($novoSaldo <= 0.01) { $novoStatusPag = 'quitado'; $novoStatus = 'Finalizado'; }
            elseif ($pago > 0) { $novoStatusPag = 'parcial'; }
            $db->query(
                "UPDATE pedido SET valor_pago = ?, saldo_devedor = ?, status_pagamento = ?, status = ?, updated_at = NOW() WHERE idpedido = ? AND tenant_id = ? AND filial_id = ?",
                [$pago, $novoSaldo, $novoStatusPag, $novoStatus, $pid, $tenantId, $filialId]
            );
            $resto -= $pagar;
        }

        $abertos = self::pedidosAbertosMesa($db, $tenantId, $filialId, $mesaId);
        $mesaLiberada = false; $saldoRestante = 0.0;
        foreach ($abertos as $p) $saldoRestante += max(0, (float) ($p['saldo_devedor'] ?? 0));
        if (!$abertos) {
            $db->query("UPDATE mesas SET status = '1', cliente_nome = NULL, cliente_telefone = NULL WHERE id_mesa = ? AND tenant_id = ? AND filial_id = ?", [(string) $mesaId, $tenantId, $filialId]);
            $mesaLiberada = true;
        }
        return ['saldo_restante' => $saldoRestante, 'mesa_liberada' => $mesaLiberada];
    }

    /**
     * Chamado quando o GolPay confirma o pagamento (webhook ou consulta). Marca a cobrança como paga e,
     * no modo 'pix', lança o pagamento no pedido/mesa. Seguro para chamadas repetidas e simultâneas.
     * @return array ['pago' => bool, 'registrado' => bool, 'erro' => ?string, 'resultado' => ?array]
     */
    public static function marcarPago($db, $tenantId, $filialId, string $externalOrderId, $usuarioId = null): array
    {
        $cob = $db->fetch("SELECT * FROM golpay_cobrancas WHERE external_order_id = ? AND tenant_id = ? AND filial_id = ?", [$externalOrderId, $tenantId, $filialId]);
        if (!$cob) return ['pago' => false, 'registrado' => false, 'erro' => 'Cobrança não encontrada', 'resultado' => null];
        if ($cob['status'] !== 'PAID') {
            $db->query("UPDATE golpay_cobrancas SET status = 'PAID', paid_at = NOW(), updated_at = NOW() WHERE external_order_id = ? AND status <> 'PAID'", [$externalOrderId]);
        }
        return self::lancarPagamento($db, $tenantId, $filialId, $externalOrderId, $usuarioId);
    }

    /** Abre uma transação (ou um savepoint, se o chamador já estiver numa). */
    private static function iniciar($db): string
    {
        if ($db->getConnection()->inTransaction()) { $db->query('SAVEPOINT golpay_lancamento'); return 'sp'; }
        $db->beginTransaction();
        return 'tx';
    }
    private static function concluir($db, string $modo): void { if ($modo === 'sp') $db->query('RELEASE SAVEPOINT golpay_lancamento'); else $db->commit(); }
    private static function desfazer($db, string $modo): void { if ($modo === 'sp') $db->query('ROLLBACK TO SAVEPOINT golpay_lancamento'); else $db->rollback(); }

    /** Lança (ou tenta de novo) o pagamento de uma cobrança já paga no GolPay. Só uma chamada lança. */
    public static function lancarPagamento($db, $tenantId, $filialId, string $externalOrderId, $usuarioId = null): array
    {
        $cob = $db->fetch("SELECT * FROM golpay_cobrancas WHERE external_order_id = ? AND tenant_id = ? AND filial_id = ?", [$externalOrderId, $tenantId, $filialId]);
        if (!$cob || $cob['status'] !== 'PAID') return ['pago' => false, 'registrado' => false, 'erro' => null, 'resultado' => null];
        if ($cob['modo'] !== 'pix' || $cob['pagamento_registrado_em']) return ['pago' => true, 'registrado' => true, 'erro' => null, 'resultado' => null];

        $modoTx = self::iniciar($db);
        try {
            // Trava de idempotência: quem conseguir marcar primeiro é quem lança.
            $n = $db->rowCount("UPDATE golpay_cobrancas SET pagamento_registrado_em = NOW(), erro_registro = NULL, updated_at = NOW() WHERE external_order_id = ? AND pagamento_registrado_em IS NULL", [$externalOrderId]);
            if ($n === 0) { self::concluir($db, $modoTx); return ['pago' => true, 'registrado' => true, 'erro' => null, 'resultado' => null]; }
            $valor = (float) $cob['valor'];
            $descricao = 'Pago via GolPay (' . $externalOrderId . ')';
            $res = $cob['mesa_id'] !== null && $cob['mesa_id'] !== ''
                ? self::registrarNaMesa($db, $tenantId, $filialId, $cob['mesa_id'], $valor, 'GolPay', $cob['nome_cliente'], $cob['telefone_cliente'], $descricao, $usuarioId)
                : self::registrarNoPedido($db, $tenantId, $filialId, (int) $cob['pedido_id'], $valor, 'GolPay', $cob['nome_cliente'], $cob['telefone_cliente'], $descricao, $usuarioId);
            self::concluir($db, $modoTx);
            return ['pago' => true, 'registrado' => true, 'erro' => null, 'resultado' => $res];
        } catch (\Throwable $e) {
            self::desfazer($db, $modoTx);
            // Pago no GolPay mas não coube no pedido (ex.: outra forma de pagamento quitou antes): fica pendente de lançamento manual.
            $db->query("UPDATE golpay_cobrancas SET erro_registro = ?, updated_at = NOW() WHERE external_order_id = ?", [mb_substr($e->getMessage(), 0, 500), $externalOrderId]);
            error_log('GolPay lancarPagamento ' . $externalOrderId . ': ' . $e->getMessage());
            return ['pago' => true, 'registrado' => false, 'erro' => $e->getMessage(), 'resultado' => null];
        }
    }
}
