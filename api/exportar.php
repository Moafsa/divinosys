<?php
/**
 * Exportação do Financeiro em CSV (abre direto no Excel / Google Planilhas).
 *
 *   api/exportar.php?tipo=lancamentos|pedidos|quitados|fiado&data_inicio=AAAA-MM-DD&data_fim=AAAA-MM-DD
 *   (lancamentos aceita ainda: tipo_lancamento=receita|despesa, categoria_id, conta_id, status)
 *
 * Só exporta o estabelecimento da sessão. Separador ";" e vírgula decimal (padrão do Excel em português).
 */
require_once __DIR__ . '/_contexto.php';

$tipo = (string)($_GET['tipo'] ?? '');
$ini = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['data_inicio'] ?? '')) ? $_GET['data_inicio'] : null;
$fim = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['data_fim'] ?? '')) ? $_GET['data_fim'] : null;

/** Texto seguro para planilha: evita que "=...", "+...", "@..." virem fórmula ao abrir no Excel. */
$txt = function ($v): string {
    $v = trim((string)$v);
    return ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
};
$din = fn($v) => $v === null || $v === '' ? '' : number_format((float)$v, 2, ',', '');
$dat = fn($v) => $v ? date('d/m/Y', strtotime((string)$v)) : '';
$dth = fn($v) => $v ? date('d/m/Y H:i', strtotime((string)$v)) : '';

$consultas = [];

if ($tipo === 'lancamentos') {
    $where = ['l.tenant_id = ?', 'l.filial_id = ?'];
    $par = [$tenantId, $filialId];
    if ($ini && $fim) {
        $where[] = 'l.created_at BETWEEN ? AND ?';
        $par[] = $ini . ' 00:00:00';
        $par[] = $fim . ' 23:59:59';
    }
    if (in_array($_GET['tipo_lancamento'] ?? '', ['receita', 'despesa'], true)) {
        $where[] = 'l.tipo_lancamento = ?';
        $par[] = $_GET['tipo_lancamento'];
    }
    foreach (['categoria_id' => 'l.categoria_id', 'conta_id' => 'l.conta_id'] as $campo => $col) {
        if (ctype_digit((string)($_GET[$campo] ?? ''))) {
            $where[] = "$col = ?";
            $par[] = (int)$_GET[$campo];
        }
    }
    if (in_array($_GET['status'] ?? '', ['pendente', 'pago', 'confirmado', 'cancelado'], true)) {
        $where[] = 'l.status = ?';
        $par[] = $_GET['status'];
    }
    $arquivo = 'lancamentos';
    $cab = ['ID', 'Data', 'Tipo', 'Descrição', 'Categoria', 'Conta', 'Valor (R$)', 'Status', 'Forma de pagamento', 'Pedido', 'Observações', 'Usuário'];
    $sql = "SELECT l.id, l.created_at, l.tipo_lancamento, l.descricao, c.nome AS categoria, cf.nome AS conta, l.valor, l.status,
                   l.forma_pagamento, l.pedido_id, l.observacoes, u.login AS usuario
            FROM lancamentos_financeiros l
            LEFT JOIN categorias_financeiras c ON c.id = l.categoria_id
            LEFT JOIN contas_financeiras cf ON cf.id = l.conta_id
            LEFT JOIN usuarios u ON u.id = l.usuario_id
            WHERE " . implode(' AND ', $where) . " ORDER BY l.created_at DESC, l.id DESC";
    $linha = fn($r) => [$r['id'], $dth($r['created_at']), $txt($r['tipo_lancamento']), $txt($r['descricao']), $txt($r['categoria']), $txt($r['conta']),
        $din($r['valor']), $txt($r['status']), $txt($r['forma_pagamento']), $r['pedido_id'], $txt($r['observacoes']), $txt($r['usuario'])];

} elseif ($tipo === 'pedidos' || $tipo === 'quitados') {
    $where = ['p.tenant_id = ?', 'p.filial_id = ?'];
    $par = [$tenantId, $filialId];
    if ($ini && $fim) {
        $where[] = 'p.data BETWEEN ? AND ?';
        $par[] = $ini;
        $par[] = $fim;
    }
    if ($tipo === 'quitados') {
        $where[] = "p.status_pagamento = 'quitado'";
    }
    $arquivo = $tipo === 'quitados' ? 'pedidos_quitados' : 'pedidos';
    $cab = ['Pedido', 'Data', 'Hora', 'Cliente', 'Telefone', 'Origem', 'Status', 'Pagamento', 'Total (R$)', 'Descontos (R$)', 'Pago de fato (R$)', 'No fiado (R$)', 'Formas de pagamento', 'Observação', 'Atendente'];
    $sql = "SELECT p.idpedido, p.data, p.hora_pedido, p.cliente, p.telefone_cliente, p.idmesa, p.status, p.status_pagamento, p.valor_total,
                   COALESCE((SELECT SUM(da.valor_desconto) FROM descontos_aplicados da WHERE da.pedido_id = p.idpedido AND da.tenant_id = p.tenant_id AND da.filial_id = p.filial_id), 0) AS descontos,
                   COALESCE((SELECT SUM(pp.valor_pago) FROM pagamentos_pedido pp WHERE pp.pedido_id = p.idpedido AND pp.tenant_id = p.tenant_id AND pp.filial_id = p.filial_id AND UPPER(pp.forma_pagamento) NOT IN ('FIADO','DESCONTO')), 0) AS pago_real,
                   COALESCE((SELECT SUM(pp.valor_pago) FROM pagamentos_pedido pp WHERE pp.pedido_id = p.idpedido AND pp.tenant_id = p.tenant_id AND pp.filial_id = p.filial_id AND UPPER(pp.forma_pagamento) = 'FIADO'), 0) AS no_fiado,
                   (SELECT STRING_AGG(DISTINCT pp.forma_pagamento, ' + ') FROM pagamentos_pedido pp WHERE pp.pedido_id = p.idpedido AND pp.tenant_id = p.tenant_id AND pp.filial_id = p.filial_id AND UPPER(pp.forma_pagamento) <> 'DESCONTO') AS formas,
                   p.observacao, u.login AS atendente
            FROM pedido p
            LEFT JOIN usuarios u ON u.id = p.usuario_id
            WHERE " . implode(' AND ', $where) . " ORDER BY p.data DESC, p.hora_pedido DESC, p.idpedido DESC";
    $linha = function ($r) use ($txt, $din, $dat) {
        $origem = $r['idmesa'] === '999' ? 'Delivery' : ($r['idmesa'] === '998' ? 'Balcão' : ('Mesa ' . $r['idmesa']));
        return [$r['idpedido'], $dat($r['data']), substr((string)$r['hora_pedido'], 0, 5), $txt($r['cliente']), $txt($r['telefone_cliente']), $origem,
            $txt($r['status']), $txt($r['status_pagamento']), $din($r['valor_total']), $din($r['descontos']), $din($r['pago_real']), $din($r['no_fiado']),
            $txt($r['formas']), $txt($r['observacao']), $txt($r['atendente'])];
    };

} elseif ($tipo === 'fiado') {
    // fiado em aberto: o que cada cliente ainda deve, pedido a pedido
    $where = ['v.tenant_id = ?', "v.status <> 'pago'", '(v.valor_total - COALESCE(v.valor_pago, 0)) > 0.01'];
    $par = [$tenantId];
    $arquivo = 'fiado_em_aberto';
    $cab = ['Cliente', 'Telefone', 'Pedido', 'Data do pedido', 'Vencimento', 'Valor do fiado (R$)', 'Já pago (R$)', 'Saldo (R$)', 'Situação'];
    $sql = "SELECT c.nome AS cliente, c.telefone, v.pedido_id, v.valor_total, COALESCE(v.valor_pago, 0) AS pago, v.data_vencimento, v.status,
                   COALESCE((SELECT COALESCE(pp.created_at, pp.data::timestamp) FROM pedido pp WHERE pp.idpedido = v.pedido_id), v.created_at) AS data_pedido
            FROM vendas_fiadas v
            JOIN clientes_fiado c ON c.id = v.cliente_id
            WHERE " . implode(' AND ', $where) . " ORDER BY c.nome, data_pedido, v.id";
    $linha = fn($r) => [$txt($r['cliente']), $txt($r['telefone']), $r['pedido_id'], $dat($r['data_pedido']), $dat($r['data_vencimento']), $din($r['valor_total']),
        $din($r['pago']), $din((float)$r['valor_total'] - (float)$r['pago']), (float)$r['pago'] > 0.005 ? 'Parcial' : 'Pendente'];

} else {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Tipo de exportação inválido.']);
    exit;
}

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($par);
} catch (\Throwable $e) {
    error_log('api/exportar.php: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Não foi possível gerar a exportação.']);
    exit;
}

$nome = $arquivo . ($ini && $fim && $tipo !== 'fiado' ? "_{$ini}_a_{$fim}" : '_' . date('Y-m-d')) . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $nome . '"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$saida = fopen('php://output', 'w');
fwrite($saida, "\xEF\xBB\xBF"); // BOM: o Excel reconhece os acentos
fputcsv($saida, $cab, ';');
while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
    fputcsv($saida, $linha($r), ';');
}
fclose($saida);
