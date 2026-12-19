<?php

namespace System;

class FinancialReportHelper
{
    private $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function consultarFaturamento(int $tenantId, int $filialId, array $data): array
    {
        [$dataInicio, $dataFim] = $this->resolveDateRange($data);
        $forma = strtolower(trim((string) ($data['forma_pagamento'] ?? 'todos')));

        $pagamentosPedido = $this->fetchPagamentosPedido($tenantId, $filialId, $dataInicio, $dataFim, $forma);
        $pagamentosFiado = $this->fetchPagamentosFiado($tenantId, $filialId, $dataInicio, $dataFim, $forma);

        $totalPedidos = array_sum(array_map('floatval', array_column($pagamentosPedido, 'total')));
        $totalFiado = array_sum(array_map('floatval', array_column($pagamentosFiado, 'total')));
        $totalGeral = $totalPedidos + $totalFiado;

        $periodoLabel = $this->formatPeriodLabel($dataInicio, $dataFim);
        $formaLabel = $this->formatFormaLabel($forma);

        if ($totalGeral <= 0 && empty($pagamentosPedido) && empty($pagamentosFiado)) {
            return [
                'success' => true,
                'message' => "Nenhum recebimento encontrado para {$formaLabel} no período {$periodoLabel}.",
                'data' => [
                    'periodo' => ['inicio' => $dataInicio, 'fim' => $dataFim],
                    'forma_pagamento' => $forma,
                    'total' => 0,
                ],
            ];
        }

        $msg = "*Faturamento — {$formaLabel}*\n";
        $msg .= "Período: {$periodoLabel}\n\n";
        $msg .= "Total recebido: " . $this->formatCurrency($totalGeral) . "\n";

        if (!empty($pagamentosPedido)) {
            $msg .= "\n*Pagamentos de pedidos:*\n";
            foreach ($pagamentosPedido as $row) {
                $msg .= '- ' . $row['forma_pagamento'] . ': ' . $this->formatCurrency((float) $row['total'])
                    . ' (' . (int) $row['quantidade'] . " pedido(s))\n";
            }
        }

        if (!empty($pagamentosFiado)) {
            $msg .= "\n*Recebimentos de fiado (quitação de dívidas):*\n";
            foreach ($pagamentosFiado as $row) {
                $msg .= '- ' . $row['forma_pagamento'] . ': ' . $this->formatCurrency((float) $row['total'])
                    . ' (' . (int) $row['quantidade'] . " lançamento(s))\n";
            }
        }

        return [
            'success' => true,
            'message' => $msg,
            'data' => [
                'periodo' => ['inicio' => $dataInicio, 'fim' => $dataFim],
                'forma_pagamento' => $forma,
                'total' => $totalGeral,
                'pagamentos_pedido' => $pagamentosPedido,
                'pagamentos_fiado' => $pagamentosFiado,
            ],
        ];
    }

    public function consultarResumoFinanceiro(int $tenantId, int $filialId, array $data): array
    {
        [$dataInicio, $dataFim] = $this->resolveDateRange($data);
        $periodoLabel = $this->formatPeriodLabel($dataInicio, $dataFim);

        $porForma = $this->fetchPagamentosPedido($tenantId, $filialId, $dataInicio, $dataFim, 'todos');
        $fiadoRecebido = $this->fetchPagamentosFiado($tenantId, $filialId, $dataInicio, $dataFim, 'todos');

        $totalRecebidoPedidos = array_sum(array_map('floatval', array_column($porForma, 'total')));
        $totalRecebidoFiado = array_sum(array_map('floatval', array_column($fiadoRecebido, 'total')));

        $lancamentos = $this->db->fetch(
            "SELECT
                COALESCE(SUM(CASE WHEN tipo_lancamento = 'receita' THEN valor ELSE 0 END), 0) as receitas,
                COALESCE(SUM(CASE WHEN tipo_lancamento = 'despesa' THEN valor ELSE 0 END), 0) as despesas
             FROM lancamentos_financeiros
             WHERE tenant_id = ? AND filial_id = ?
             AND COALESCE(data_lancamento::timestamp, created_at) BETWEEN ? AND ?",
            [$tenantId, $filialId, $dataInicio . ' 00:00:00', $dataFim . ' 23:59:59']
        ) ?: ['receitas' => 0, 'despesas' => 0];

        $movimentacoes = $this->db->fetch(
            "SELECT
                COALESCE(SUM(CASE WHEN tipo IN ('entrada', 'receita') THEN valor ELSE 0 END), 0) as entradas,
                COALESCE(SUM(CASE WHEN tipo IN ('despesa', 'saida') THEN valor ELSE 0 END), 0) as saidas
             FROM movimentacoes_financeiras
             WHERE tenant_id = ? AND filial_id = ?
             AND data_movimentacao BETWEEN ? AND ?",
            [$tenantId, $filialId, $dataInicio, $dataFim]
        ) ?: ['entradas' => 0, 'saidas' => 0];

        $pedidos = $this->db->fetch(
            "SELECT
                COUNT(DISTINCT p.idpedido) as total_pedidos,
                COALESCE(SUM(
                    p.valor_total - COALESCE((
                        SELECT SUM(da.valor_desconto)
                        FROM descontos_aplicados da
                        WHERE da.pedido_id = p.idpedido
                          AND da.tenant_id = p.tenant_id
                          AND da.filial_id = p.filial_id
                    ), 0)
                ), 0) as faturamento_pedidos
             FROM pedido p
             WHERE p.tenant_id = ? AND p.filial_id = ?
             AND p.data BETWEEN ? AND ?
             AND p.status_pagamento = 'quitado'",
            [$tenantId, $filialId, $dataInicio, $dataFim]
        ) ?: ['total_pedidos' => 0, 'faturamento_pedidos' => 0];

        $totalReceitas = (float) $totalRecebidoPedidos
            + (float) $totalRecebidoFiado
            + (float) ($lancamentos['receitas'] ?? 0)
            + (float) ($movimentacoes['entradas'] ?? 0);

        $totalDespesas = (float) ($lancamentos['despesas'] ?? 0)
            + (float) ($movimentacoes['saidas'] ?? 0);

        $msg = "*Resumo Financeiro*\n";
        $msg .= "Período: {$periodoLabel}\n\n";
        $msg .= 'Total recebido (pagamentos): ' . $this->formatCurrency($totalRecebidoPedidos + $totalRecebidoFiado) . "\n";
        $msg .= 'Lançamentos manuais (receitas): ' . $this->formatCurrency((float) ($lancamentos['receitas'] ?? 0)) . "\n";
        $msg .= 'Movimentações (entradas): ' . $this->formatCurrency((float) ($movimentacoes['entradas'] ?? 0)) . "\n";
        $msg .= '*Total de receitas:* ' . $this->formatCurrency($totalReceitas) . "\n\n";
        $msg .= 'Despesas (lançamentos): ' . $this->formatCurrency((float) ($lancamentos['despesas'] ?? 0)) . "\n";
        $msg .= 'Despesas (movimentações): ' . $this->formatCurrency((float) ($movimentacoes['saidas'] ?? 0)) . "\n";
        $msg .= '*Total de despesas:* ' . $this->formatCurrency($totalDespesas) . "\n\n";
        $msg .= '*Saldo líquido:* ' . $this->formatCurrency($totalReceitas - $totalDespesas) . "\n\n";
        $msg .= 'Pedidos quitados: ' . (int) ($pedidos['total_pedidos'] ?? 0) . "\n";
        $msg .= 'Faturamento bruto de pedidos (líquido de descontos): '
            . $this->formatCurrency((float) ($pedidos['faturamento_pedidos'] ?? 0)) . "\n";

        if (!empty($porForma)) {
            $msg .= "\n*Recebimentos por forma (pedidos):*\n";
            foreach ($porForma as $row) {
                $msg .= '- ' . $row['forma_pagamento'] . ': ' . $this->formatCurrency((float) $row['total']) . "\n";
            }
        }

        return [
            'success' => true,
            'message' => $msg,
            'data' => [
                'periodo' => ['inicio' => $dataInicio, 'fim' => $dataFim],
                'total_receitas' => $totalReceitas,
                'total_despesas' => $totalDespesas,
                'saldo_liquido' => $totalReceitas - $totalDespesas,
                'pedidos_quitados' => (int) ($pedidos['total_pedidos'] ?? 0),
                'faturamento_pedidos' => (float) ($pedidos['faturamento_pedidos'] ?? 0),
            ],
        ];
    }

    private function fetchPagamentosPedido(int $tenantId, int $filialId, string $dataInicio, string $dataFim, string $forma): array
    {
        $params = [$tenantId, $filialId, $dataInicio, $dataFim];
        $formaSql = $this->buildFormaPagamentoSql('pp.forma_pagamento', $forma, $params);

        // Mesma base do relatório (relatorios.php → entradasPorForma): data do pedido, quitados, sem DESCONTO
        $sql = "
            SELECT
                pp.forma_pagamento,
                SUM(pp.valor_pago) as total,
                COUNT(DISTINCT p.idpedido) as quantidade
            FROM pagamentos_pedido pp
            INNER JOIN pedido p ON p.idpedido = pp.pedido_id
                AND p.tenant_id = pp.tenant_id
                AND p.filial_id = pp.filial_id
            WHERE pp.tenant_id = ? AND pp.filial_id = ?
            AND p.status_pagamento = 'quitado'
            AND p.data BETWEEN ? AND ?
            AND UPPER(COALESCE(pp.forma_pagamento, '')) != 'DESCONTO'
            {$formaSql}
            GROUP BY pp.forma_pagamento
            ORDER BY total DESC
        ";

        return $this->db->fetchAll($sql, $params) ?: [];
    }

    private function fetchPagamentosFiado(int $tenantId, int $filialId, string $dataInicio, string $dataFim, string $forma): array
    {
        $params = [$tenantId, $filialId, $dataInicio . ' 00:00:00', $dataFim . ' 23:59:59'];
        $formaSql = $this->buildFormaPagamentoSql('pf.forma_pagamento', $forma, $params);

        $sql = "
            SELECT
                pf.forma_pagamento,
                SUM(pf.valor_pago) as total,
                COUNT(*) as quantidade
            FROM pagamentos_fiado pf
            WHERE pf.tenant_id = ? AND pf.filial_id = ?
            AND COALESCE(pf.data_pagamento, pf.created_at) BETWEEN ? AND ?
            AND UPPER(pf.forma_pagamento) NOT LIKE '%DESCONTO%'
            {$formaSql}
            GROUP BY pf.forma_pagamento
            ORDER BY total DESC
        ";

        return $this->db->fetchAll($sql, $params) ?: [];
    }

    private function buildFormaPagamentoSql(string $column, string $forma, array &$params): string
    {
        if ($forma === '' || $forma === 'todos') {
            return '';
        }

        switch ($forma) {
            case 'dinheiro':
                return " AND UPPER({$column}) LIKE '%DINHEIRO%'";
            case 'pix':
                return " AND UPPER({$column}) LIKE '%PIX%'";
            case 'cartao':
            case 'cartao_debito':
            case 'cartao_credito':
                return " AND (UPPER({$column}) LIKE '%CART%' OR UPPER({$column}) LIKE '%CRÉDIT%' OR UPPER({$column}) LIKE '%CREDIT%' OR UPPER({$column}) LIKE '%DÉBIT%' OR UPPER({$column}) LIKE '%DEBIT%')";
            case 'fiado':
                return " AND UPPER({$column}) = 'FIADO'";
            default:
                $params[] = '%' . strtoupper($forma) . '%';
                return " AND UPPER({$column}) LIKE ?";
        }
    }

    private function resolveDateRange(array $data): array
    {
        $dataInicio = trim((string) ($data['data_inicio'] ?? ''));
        $dataFim = trim((string) ($data['data_fim'] ?? ''));

        if ($dataInicio !== '' && $dataFim !== '') {
            return [$dataInicio, $dataFim];
        }

        if ($dataInicio !== '') {
            return [$dataInicio, $dataInicio];
        }

        $periodo = strtolower(trim((string) ($data['periodo'] ?? 'hoje')));
        $today = date('Y-m-d');

        switch ($periodo) {
            case 'ontem':
                $yesterday = date('Y-m-d', strtotime('-1 day'));
                return [$yesterday, $yesterday];
            case 'semana':
                return [date('Y-m-d', strtotime('-6 days')), $today];
            case 'mes':
                return [date('Y-m-01'), $today];
            case 'hoje':
            default:
                return [$today, $today];
        }
    }

    private function formatPeriodLabel(string $dataInicio, string $dataFim): string
    {
        if ($dataInicio === $dataFim) {
            return date('d/m/Y', strtotime($dataInicio));
        }

        return date('d/m/Y', strtotime($dataInicio)) . ' a ' . date('d/m/Y', strtotime($dataFim));
    }

    private function formatFormaLabel(string $forma): string
    {
        $labels = [
            'todos' => 'todas as formas',
            'dinheiro' => 'dinheiro',
            'pix' => 'PIX',
            'cartao' => 'cartão',
            'cartao_debito' => 'cartão débito',
            'cartao_credito' => 'cartão crédito',
            'fiado' => 'fiado',
        ];

        return $labels[$forma] ?? $forma;
    }

    private function formatCurrency(float $value): string
    {
        return 'R$ ' . number_format($value, 2, ',', '.');
    }
}
