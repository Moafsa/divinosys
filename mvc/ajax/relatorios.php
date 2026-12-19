<?php
/**
 * Relatórios (JSON). Sempre do estabelecimento da sessão.
 *
 *   mvc/ajax/relatorios.php?action=geral|vendas|produtos|clientes|financeiro|fiado&data_inicio=AAAA-MM-DD&data_fim=AAAA-MM-DD
 *
 * Definições (iguais em todas as abas):
 *  - Venda   = pedido quitado (inclui o que foi para o fiado). Valor = pagamentos sem o desconto; sem pagamentos, o total do pedido.
 *  - Caixa   = dinheiro que entrou: pagamentos que não são fiado/desconto + recebimentos de fiado.
 *  - Fiado   = saldo que ainda falta receber dos pedidos a prazo.
 */
ob_start();
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../vendor/autoload.php';

function sair(int $http, array $corpo): void
{
    ob_end_clean();
    http_response_code($http);
    echo json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

$sessao = \System\Session::getInstance();
if (!$sessao->isLoggedIn()) {
    sair(401, ['success' => false, 'message' => 'Faça login para continuar.']);
}
$tenantId = (int)$sessao->getTenantId();
$filialId = (int)$sessao->getFilialId();
if ($tenantId <= 0 || $filialId <= 0) {
    sair(403, ['success' => false, 'message' => 'Estabelecimento não definido na sessão.']);
}

$db = \System\Database::getInstance();
$acao = (string)($_GET['action'] ?? $_POST['action'] ?? '');

$ini = (string)($_GET['data_inicio'] ?? $_POST['data_inicio'] ?? date('Y-m-01'));
$fim = (string)($_GET['data_fim'] ?? $_POST['data_fim'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ini) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fim) || $ini > $fim) {
    sair(400, ['success' => false, 'message' => 'Período inválido.']);
}
if ((strtotime($fim) - strtotime($ini)) / 86400 > 800) {
    sair(400, ['success' => false, 'message' => 'Escolha um período de até 2 anos.']);
}

/** Vendas do período: uma linha por pedido, com o valor líquido e o desconto. */
const SQL_VENDAS = "
    SELECT p.idpedido, p.data, p.hora_pedido, p.idmesa, p.delivery, p.usuario_id, p.cliente, p.telefone_cliente,
           COALESCE((SELECT SUM(pp.valor_pago) FROM pagamentos_pedido pp
                      WHERE pp.pedido_id = p.idpedido AND pp.tenant_id = p.tenant_id AND pp.filial_id = p.filial_id
                        AND UPPER(pp.forma_pagamento) <> 'DESCONTO'), p.valor_total) AS valor,
           COALESCE((SELECT SUM(pp.valor_pago) FROM pagamentos_pedido pp
                      WHERE pp.pedido_id = p.idpedido AND pp.tenant_id = p.tenant_id AND pp.filial_id = p.filial_id
                        AND UPPER(pp.forma_pagamento) = 'DESCONTO'), 0) AS desconto
      FROM pedido p
     WHERE p.tenant_id = :t AND p.filial_id = :f AND p.data BETWEEN :i AND :e AND p.status_pagamento = 'quitado'";

function q(\System\Database $db, string $sql, array $p): array
{
    $st = $db->query($sql, $p);
    return $st->fetchAll(\PDO::FETCH_ASSOC);
}

$f = fn($v) => round((float)$v, 2);

/** "dinheiro", "Dinheiro" e "DINHEIRO" são a mesma forma; PIX fica em maiúsculas. */
function nomeForma(?string $forma): string
{
    $forma = trim((string)$forma);
    if ($forma === '') {
        return 'Outros';
    }
    $m = mb_strtolower($forma);
    if ($m === 'pix') {
        return 'PIX';
    }
    if ($m === 'golpay') {
        return 'GolPay';
    }
    if (strpos($m, 'fiado') === 0) {
        return 'Fiado (a prazo)';
    }
    return mb_convert_case($m, MB_CASE_TITLE);
}

/** Junta linhas ['forma'=>..., 'valor'=>..., 'pedidos'=>...] com a mesma forma (já normalizada) e ordena pelo valor. */
function juntarFormas(array $linhas): array
{
    $out = [];
    foreach ($linhas as $l) {
        $k = nomeForma($l['forma']);
        $out[$k] ??= ['forma' => $k, 'valor' => 0.0, 'pedidos' => 0];
        $out[$k]['valor'] += (float)$l['valor'];
        $out[$k]['pedidos'] += (int)($l['pedidos'] ?? 0);
    }
    usort($out, fn($a, $b) => $b['valor'] <=> $a['valor']);
    return array_map(fn($r) => ['forma' => $r['forma'], 'pedidos' => $r['pedidos'], 'valor' => round($r['valor'], 2)], $out);
}
$base = [':t' => $tenantId, ':f' => $filialId];

/** KPIs de um período. */
function kpis(\System\Database $db, array $base, string $i, string $e): array
{
    $r = q($db, "SELECT COUNT(*) AS pedidos, COALESCE(SUM(x.valor),0) AS faturamento, COALESCE(AVG(x.valor),0) AS ticket,
                        COUNT(*) FILTER (WHERE x.delivery = true) AS delivery, COALESCE(SUM(x.desconto),0) AS descontos
                   FROM (" . SQL_VENDAS . ") x", $base + [':i' => $i, ':e' => $e])[0];
    return [
        'pedidos' => (int)$r['pedidos'],
        'faturamento' => round((float)$r['faturamento'], 2),
        'ticket' => round((float)$r['ticket'], 2),
        'delivery_pct' => $r['pedidos'] > 0 ? round(100 * $r['delivery'] / $r['pedidos'], 1) : 0,
        'descontos' => round((float)$r['descontos'], 2),
    ];
}

try {
    switch ($acao) {

        // ------------------------------------------------------------------ VISÃO GERAL
        case 'geral':
            $atual = kpis($db, $base, $ini, $fim);
            $dias = (int)round((strtotime($fim) - strtotime($ini)) / 86400) + 1;
            $iniAnt = date('Y-m-d', strtotime("$ini -$dias days"));
            $fimAnt = date('Y-m-d', strtotime("$ini -1 day"));
            $anterior = kpis($db, $base, $iniAnt, $fimAnt);

            $porDia = q($db, "SELECT x.data::date AS dia, COUNT(*) AS pedidos, SUM(x.valor) AS valor
                                FROM (" . SQL_VENDAS . ") x GROUP BY x.data ORDER BY x.data", $base + [':i' => $ini, ':e' => $fim]);

            $formas = q($db, "SELECT CASE WHEN UPPER(pp.forma_pagamento) = 'FIADO' THEN 'Fiado (a prazo)' ELSE pp.forma_pagamento END AS forma,
                                     COUNT(DISTINCT pp.pedido_id) AS pedidos, SUM(pp.valor_pago) AS valor
                                FROM pagamentos_pedido pp
                                JOIN (" . SQL_VENDAS . ") x ON x.idpedido = pp.pedido_id
                               WHERE pp.tenant_id = :t AND pp.filial_id = :f AND UPPER(pp.forma_pagamento) <> 'DESCONTO'
                               GROUP BY 1 ORDER BY valor DESC", $base + [':i' => $ini, ':e' => $fim]);

            $origem = q($db, "SELECT CASE WHEN x.idmesa = '999' OR x.delivery = true THEN 'Delivery'
                                          WHEN x.idmesa = '998' THEN 'Balcão' ELSE 'Mesas' END AS origem,
                                     COUNT(*) AS pedidos, SUM(x.valor) AS valor
                                FROM (" . SQL_VENDAS . ") x GROUP BY 1 ORDER BY valor DESC", $base + [':i' => $ini, ':e' => $fim]);

            $fiado = q($db, "SELECT COALESCE(SUM(valor_total - COALESCE(valor_pago,0)),0) AS aberto, COUNT(DISTINCT cliente_id) AS clientes
                               FROM vendas_fiadas WHERE tenant_id = :t AND status <> 'pago' AND (valor_total - COALESCE(valor_pago,0)) > 0.01", [':t' => $tenantId])[0];

            $dep = q($db, "SELECT COALESCE(SUM(valor),0) AS v FROM lancamentos_financeiros
                            WHERE tenant_id = :t AND filial_id = :f AND tipo_lancamento = 'despesa' AND COALESCE(data_lancamento::timestamp, created_at) BETWEEN :i AND :e",
                     $base + [':i' => $ini . ' 00:00:00', ':e' => $fim . ' 23:59:59'])[0];

            sair(200, ['success' => true, 'periodo' => [$ini, $fim], 'anterior' => [$iniAnt, $fimAnt],
                'atual' => $atual, 'anterior_kpis' => $anterior,
                'por_dia' => array_map(fn($r) => ['dia' => $r['dia'], 'pedidos' => (int)$r['pedidos'], 'valor' => $f($r['valor'])], $porDia),
                'formas' => juntarFormas($formas),
                'origem' => array_map(fn($r) => ['origem' => $r['origem'], 'pedidos' => (int)$r['pedidos'], 'valor' => $f($r['valor'])], $origem),
                'fiado_aberto' => $f($fiado['aberto']), 'fiado_clientes' => (int)$fiado['clientes'],
                'despesas' => $f($dep['v'])]);

        // ------------------------------------------------------------------ VENDAS
        case 'vendas':
            $p = $base + [':i' => $ini, ':e' => $fim];
            $semana = q($db, "SELECT EXTRACT(DOW FROM x.data)::int AS dow, COUNT(*) AS pedidos, SUM(x.valor) AS valor,
                                     COUNT(DISTINCT x.data) AS dias
                                FROM (" . SQL_VENDAS . ") x GROUP BY 1 ORDER BY 1", $p);
            $hora = q($db, "SELECT EXTRACT(HOUR FROM x.hora_pedido)::int AS hora, COUNT(*) AS pedidos, SUM(x.valor) AS valor
                              FROM (" . SQL_VENDAS . ") x GROUP BY 1 ORDER BY 1", $p);
            $atendente = q($db, "SELECT COALESCE(u.login, 'Sem atendente') AS atendente, COUNT(*) AS pedidos, SUM(x.valor) AS valor, AVG(x.valor) AS ticket
                                   FROM (" . SQL_VENDAS . ") x LEFT JOIN usuarios u ON u.id = x.usuario_id
                                  GROUP BY 1 ORDER BY valor DESC LIMIT 15", $p);
            $dia = q($db, "SELECT x.data::date AS dia, COUNT(*) AS pedidos, SUM(x.valor) AS valor, AVG(x.valor) AS ticket,
                                  COUNT(*) FILTER (WHERE x.delivery = true) AS delivery, SUM(x.desconto) AS descontos
                             FROM (" . SQL_VENDAS . ") x GROUP BY x.data ORDER BY x.data DESC", $p);
            $melhor = null;
            foreach ($dia as $d) {
                if ($melhor === null || (float)$d['valor'] > (float)$melhor['valor']) {
                    $melhor = $d;
                }
            }
            sair(200, ['success' => true,
                'semana' => array_map(fn($r) => ['dow' => (int)$r['dow'], 'pedidos' => (int)$r['pedidos'], 'valor' => $f($r['valor']),
                    'media_dia' => $r['dias'] > 0 ? $f($r['valor'] / $r['dias']) : 0], $semana),
                'hora' => array_map(fn($r) => ['hora' => (int)$r['hora'], 'pedidos' => (int)$r['pedidos'], 'valor' => $f($r['valor'])], $hora),
                'atendente' => array_map(fn($r) => ['atendente' => $r['atendente'], 'pedidos' => (int)$r['pedidos'], 'valor' => $f($r['valor']), 'ticket' => $f($r['ticket'])], $atendente),
                'dia' => array_map(fn($r) => ['dia' => $r['dia'], 'pedidos' => (int)$r['pedidos'], 'valor' => $f($r['valor']), 'ticket' => $f($r['ticket']),
                    'delivery' => (int)$r['delivery'], 'descontos' => $f($r['descontos'])], $dia),
                'melhor_dia' => $melhor ? ['dia' => $melhor['dia'], 'valor' => $f($melhor['valor']), 'pedidos' => (int)$melhor['pedidos']] : null]);

        // ------------------------------------------------------------------ PRODUTOS
        case 'produtos':
            $p = $base + [':i' => $ini, ':e' => $fim];
            $rank = q($db, "SELECT pr.id, pr.nome, COALESCE(c.nome, 'Sem categoria') AS categoria,
                                   SUM(pi.quantidade) AS qtd, SUM(pi.valor_total) AS valor, COUNT(DISTINCT pi.pedido_id) AS pedidos
                              FROM pedido_itens pi
                              JOIN (" . SQL_VENDAS . ") x ON x.idpedido = pi.pedido_id
                              JOIN produtos pr ON pr.id = pi.produto_id
                              LEFT JOIN categorias c ON c.id = pr.categoria_id
                             WHERE pi.tenant_id = :t AND pi.filial_id = :f
                             GROUP BY pr.id, pr.nome, c.nome ORDER BY valor DESC", $p);
            $total = 0.0;
            foreach ($rank as $r) {
                $total += (float)$r['valor'];
            }
            $acum = 0.0;
            $lista = [];
            foreach ($rank as $r) {
                $acum += (float)$r['valor'];
                $pct = $total > 0 ? 100 * $acum / $total : 0;
                $lista[] = ['id' => (int)$r['id'], 'nome' => $r['nome'], 'categoria' => $r['categoria'], 'qtd' => (int)$r['qtd'],
                    'valor' => $f($r['valor']), 'pedidos' => (int)$r['pedidos'],
                    'participacao' => $total > 0 ? round(100 * $r['valor'] / $total, 1) : 0,
                    'curva' => $pct <= 80 ? 'A' : ($pct <= 95 ? 'B' : 'C')];
            }
            $categorias = q($db, "SELECT COALESCE(c.nome, 'Sem categoria') AS categoria, SUM(pi.quantidade) AS qtd, SUM(pi.valor_total) AS valor
                                    FROM pedido_itens pi
                                    JOIN (" . SQL_VENDAS . ") x ON x.idpedido = pi.pedido_id
                                    JOIN produtos pr ON pr.id = pi.produto_id
                                    LEFT JOIN categorias c ON c.id = pr.categoria_id
                                   WHERE pi.tenant_id = :t AND pi.filial_id = :f
                                   GROUP BY 1 ORDER BY valor DESC", $p);
            $parados = q($db, "SELECT pr.id, pr.nome, COALESCE(c.nome, 'Sem categoria') AS categoria
                                 FROM produtos pr LEFT JOIN categorias c ON c.id = pr.categoria_id
                                WHERE pr.tenant_id = :t AND pr.filial_id = :f AND pr.ativo = true
                                  AND NOT EXISTS (SELECT 1 FROM pedido_itens pi JOIN (" . SQL_VENDAS . ") x ON x.idpedido = pi.pedido_id
                                                   WHERE pi.produto_id = pr.id AND pi.tenant_id = pr.tenant_id)
                                ORDER BY pr.nome LIMIT 60", $p);
            $ativos = (int)q($db, "SELECT COUNT(*) AS n FROM produtos WHERE tenant_id = :t AND filial_id = :f AND ativo = true", $base)[0]['n'];
            $comCusto = (int)q($db, "SELECT COUNT(*) AS n FROM produtos WHERE tenant_id = :t AND filial_id = :f AND ativo = true AND COALESCE(preco_custo,0) > 0", $base)[0]['n'];
            sair(200, ['success' => true, 'total' => $f($total), 'itens' => array_slice($lista, 0, 200),
                'qtd_produtos_vendidos' => count($lista),
                'categorias' => array_map(fn($r) => ['categoria' => $r['categoria'], 'qtd' => (int)$r['qtd'], 'valor' => $f($r['valor'])], $categorias),
                'parados' => $parados, 'ativos' => $ativos, 'com_custo' => $comCusto]);

        // ------------------------------------------------------------------ CLIENTES
        case 'clientes':
            $p = $base + [':i' => $ini, ':e' => $fim];
            // pedido sem cliente identificado: nomes genéricos do balcão/mesa e sem telefone
            $generico = "(LOWER(TRIM(COALESCE(cliente,''))) IN ('', 'cliente mesa', 'cliente cadastrado', 'cliente') AND COALESCE(telefone_cliente,'') = '')";
            $ident = q($db, "SELECT COUNT(*) FILTER (WHERE NOT $generico) AS identificados, COUNT(*) AS total
                               FROM (" . SQL_VENDAS . ") x", $p)[0];
            $top = q($db, "SELECT chave, MAX(nome) AS nome, MAX(telefone) AS telefone, COUNT(*) AS pedidos, SUM(valor) AS valor,
                                  AVG(valor) AS ticket, MAX(data) AS ultima
                             FROM (SELECT COALESCE(NULLIF(x.telefone_cliente,''), LOWER(TRIM(x.cliente))) AS chave, x.cliente AS nome,
                                          x.telefone_cliente AS telefone, x.valor, x.data
                                     FROM (" . SQL_VENDAS . ") x
                                    WHERE NOT (LOWER(TRIM(COALESCE(x.cliente,''))) IN ('', 'cliente mesa', 'cliente cadastrado', 'cliente') AND COALESCE(x.telefone_cliente,'') = '')) t
                            GROUP BY chave ORDER BY valor DESC LIMIT 25", $p);
            // novos x recorrentes: "novo" = primeira compra identificada dentro do período
            $nr = q($db, "WITH periodo AS (
                              SELECT DISTINCT COALESCE(NULLIF(x.telefone_cliente,''), LOWER(TRIM(x.cliente))) AS chave
                                FROM (" . SQL_VENDAS . ") x
                               WHERE NOT (LOWER(TRIM(COALESCE(x.cliente,''))) IN ('', 'cliente mesa', 'cliente cadastrado', 'cliente') AND COALESCE(x.telefone_cliente,'') = '')),
                          antes AS (
                              SELECT DISTINCT COALESCE(NULLIF(p.telefone_cliente,''), LOWER(TRIM(p.cliente))) AS chave
                                FROM pedido p WHERE p.tenant_id = :t AND p.filial_id = :f AND p.data < :i)
                          SELECT COUNT(*) FILTER (WHERE a.chave IS NULL) AS novos, COUNT(*) FILTER (WHERE a.chave IS NOT NULL) AS recorrentes
                            FROM periodo pe LEFT JOIN antes a ON a.chave = pe.chave", $p)[0];
            sair(200, ['success' => true,
                'pedidos_total' => (int)$ident['total'], 'pedidos_identificados' => (int)$ident['identificados'],
                'novos' => (int)$nr['novos'], 'recorrentes' => (int)$nr['recorrentes'],
                'top' => array_map(fn($r) => ['nome' => $r['nome'], 'telefone' => $r['telefone'], 'pedidos' => (int)$r['pedidos'],
                    'valor' => $f($r['valor']), 'ticket' => $f($r['ticket']), 'ultima' => $r['ultima']], $top)]);

        // ------------------------------------------------------------------ FINANCEIRO (caixa)
        case 'financeiro':
            $ts = $ini . ' 00:00:00';
            $te = $fim . ' 23:59:59';
            $pt = $base + [':i' => $ts, ':e' => $te];

            $entPedidos = q($db, "SELECT pp.forma_pagamento AS forma, SUM(pp.valor_pago) AS valor
                                    FROM pagamentos_pedido pp
                                   WHERE pp.tenant_id = :t AND pp.filial_id = :f AND pp.created_at BETWEEN :i AND :e
                                     AND UPPER(pp.forma_pagamento) NOT IN ('FIADO','DESCONTO') GROUP BY 1", $pt);
            $entFiado = q($db, "SELECT COALESCE(pf.forma_pagamento, 'Outros') AS forma, SUM(pf.valor_pago) AS valor
                                  FROM pagamentos_fiado pf
                                 WHERE pf.tenant_id = :t AND pf.filial_id = :f AND COALESCE(pf.data_pagamento, pf.created_at) BETWEEN :i AND :e GROUP BY 1", $pt);
            $receitasLanc = q($db, "SELECT COALESCE(SUM(valor),0) AS v FROM lancamentos_financeiros
                                     WHERE tenant_id = :t AND filial_id = :f AND tipo_lancamento = 'receita' AND COALESCE(data_lancamento::timestamp, created_at) BETWEEN :i AND :e", $pt)[0]['v'];
            $despCat = q($db, "SELECT COALESCE(c.nome, 'Sem categoria') AS categoria, COUNT(*) AS qtd, SUM(l.valor) AS valor
                                 FROM lancamentos_financeiros l LEFT JOIN categorias_financeiras c ON c.id = l.categoria_id
                                WHERE l.tenant_id = :t AND l.filial_id = :f AND l.tipo_lancamento = 'despesa' AND COALESCE(l.data_lancamento::timestamp, l.created_at) BETWEEN :i AND :e
                                GROUP BY 1 ORDER BY valor DESC", $pt);
            $maiores = q($db, "SELECT l.descricao, COALESCE(c.nome, 'Sem categoria') AS categoria, l.valor, COALESCE(l.data_lancamento, l.created_at::date) AS dia
                                 FROM lancamentos_financeiros l LEFT JOIN categorias_financeiras c ON c.id = l.categoria_id
                                WHERE l.tenant_id = :t AND l.filial_id = :f AND l.tipo_lancamento = 'despesa' AND COALESCE(l.data_lancamento::timestamp, l.created_at) BETWEEN :i AND :e
                                ORDER BY l.valor DESC LIMIT 10", $pt);

            // fluxo por dia: entradas (pedidos + fiado + receitas lançadas) x saídas (despesas)
            $dia = [];
            $soma = function (array $linhas, string $campoDia, string $tipo) use (&$dia, $f) {
                foreach ($linhas as $l) {
                    $d = (string)$l[$campoDia];
                    $dia[$d] ??= ['dia' => $d, 'entradas' => 0.0, 'saidas' => 0.0];
                    $dia[$d][$tipo] += (float)$l['valor'];
                }
            };
            $soma(q($db, "SELECT pp.created_at::date AS d, SUM(pp.valor_pago) AS valor FROM pagamentos_pedido pp
                           WHERE pp.tenant_id = :t AND pp.filial_id = :f AND pp.created_at BETWEEN :i AND :e AND UPPER(pp.forma_pagamento) NOT IN ('FIADO','DESCONTO') GROUP BY 1", $pt), 'd', 'entradas');
            $soma(q($db, "SELECT COALESCE(pf.data_pagamento, pf.created_at)::date AS d, SUM(pf.valor_pago) AS valor FROM pagamentos_fiado pf
                           WHERE pf.tenant_id = :t AND pf.filial_id = :f AND COALESCE(pf.data_pagamento, pf.created_at) BETWEEN :i AND :e GROUP BY 1", $pt), 'd', 'entradas');
            $soma(q($db, "SELECT COALESCE(l.data_lancamento, l.created_at::date) AS d, SUM(l.valor) AS valor FROM lancamentos_financeiros l
                           WHERE l.tenant_id = :t AND l.filial_id = :f AND l.tipo_lancamento = 'receita' AND COALESCE(l.data_lancamento::timestamp, l.created_at) BETWEEN :i AND :e GROUP BY 1", $pt), 'd', 'entradas');
            $soma(q($db, "SELECT COALESCE(l.data_lancamento, l.created_at::date) AS d, SUM(l.valor) AS valor FROM lancamentos_financeiros l
                           WHERE l.tenant_id = :t AND l.filial_id = :f AND l.tipo_lancamento = 'despesa' AND COALESCE(l.data_lancamento::timestamp, l.created_at) BETWEEN :i AND :e GROUP BY 1", $pt), 'd', 'saidas');
            ksort($dia);
            $acum = 0.0;
            $serie = [];
            foreach ($dia as $d) {
                $acum += $d['entradas'] - $d['saidas'];
                $serie[] = ['dia' => $d['dia'], 'entradas' => $f($d['entradas']), 'saidas' => $f($d['saidas']), 'saldo_dia' => $f($d['entradas'] - $d['saidas']), 'acumulado' => $f($acum)];
            }

            $formasLista = juntarFormas(array_merge($entPedidos, $entFiado));
            $entradas = array_sum(array_column($formasLista, 'valor')) + (float)$receitasLanc;
            $despesas = 0.0;
            foreach ($despCat as $c) {
                $despesas += (float)$c['valor'];
            }
            $fatur = kpis($db, $base, $ini, $fim)['faturamento'];
            $recFiadoPeriodo = array_sum(array_map(fn($r) => (float)$r['valor'], $entFiado));
            sair(200, ['success' => true,
                'entradas' => $f($entradas), 'despesas' => $f($despesas), 'resultado_caixa' => $f($entradas - $despesas),
                'faturamento' => $fatur, 'resultado_competencia' => $f($fatur - $despesas),
                'recebido_fiado' => $f($recFiadoPeriodo), 'receitas_lancadas' => $f($receitasLanc),
                'formas' => array_map(fn($r) => ['forma' => $r['forma'], 'valor' => $r['valor']], $formasLista),
                'despesas_categoria' => array_map(fn($r) => ['categoria' => $r['categoria'], 'qtd' => (int)$r['qtd'], 'valor' => $f($r['valor']),
                    'pct' => $despesas > 0 ? round(100 * $r['valor'] / $despesas, 1) : 0], $despCat),
                'maiores_despesas' => array_map(fn($r) => ['descricao' => $r['descricao'], 'categoria' => $r['categoria'], 'valor' => $f($r['valor']), 'dia' => $r['dia']], $maiores),
                'serie' => $serie]);

        // ------------------------------------------------------------------ FIADO
        case 'fiado':
            $hoje = date('Y-m-d');
            $abertos = q($db, "SELECT v.id, v.cliente_id, c.nome, c.telefone, v.pedido_id, (v.valor_total - COALESCE(v.valor_pago,0)) AS saldo,
                                      COALESCE((SELECT COALESCE(pp.created_at, pp.data::timestamp) FROM pedido pp WHERE pp.idpedido = v.pedido_id), v.created_at)::date AS data_pedido
                                 FROM vendas_fiadas v JOIN clientes_fiado c ON c.id = v.cliente_id
                                WHERE v.tenant_id = :t AND v.status <> 'pago' AND (v.valor_total - COALESCE(v.valor_pago,0)) > 0.01", [':t' => $tenantId]);
            $faixas = ['0-30 dias' => [0, 0.0], '31-60 dias' => [0, 0.0], '61-90 dias' => [0, 0.0], 'Mais de 90 dias' => [0, 0.0]];
            $clientes = [];
            $total = 0.0;
            foreach ($abertos as $a) {
                $idade = (int)floor((strtotime($hoje) - strtotime($a['data_pedido'])) / 86400);
                $k = $idade <= 30 ? '0-30 dias' : ($idade <= 60 ? '31-60 dias' : ($idade <= 90 ? '61-90 dias' : 'Mais de 90 dias'));
                $faixas[$k][0]++;
                $faixas[$k][1] += (float)$a['saldo'];
                $total += (float)$a['saldo'];
                $cid = $a['cliente_id'];
                $clientes[$cid] ??= ['nome' => $a['nome'], 'telefone' => $a['telefone'], 'pedidos' => 0, 'saldo' => 0.0, 'mais_antigo' => $a['data_pedido']];
                $clientes[$cid]['pedidos']++;
                $clientes[$cid]['saldo'] += (float)$a['saldo'];
                if ($a['data_pedido'] < $clientes[$cid]['mais_antigo']) {
                    $clientes[$cid]['mais_antigo'] = $a['data_pedido'];
                }
            }
            uasort($clientes, fn($x, $y) => $y['saldo'] <=> $x['saldo']);
            $top = array_slice(array_values($clientes), 0, 20);

            $rec = q($db, "SELECT COALESCE(pf.data_pagamento, pf.created_at)::date AS dia, COALESCE(pf.forma_pagamento,'Outros') AS forma, SUM(pf.valor_pago) AS valor
                             FROM pagamentos_fiado pf
                            WHERE pf.tenant_id = :t AND pf.filial_id = :f AND COALESCE(pf.data_pagamento, pf.created_at) BETWEEN :i AND :e
                            GROUP BY 1, 2 ORDER BY 1 DESC", $base + [':i' => $ini . ' 00:00:00', ':e' => $fim . ' 23:59:59']);
            $recTotal = array_sum(array_map(fn($r) => (float)$r['valor'], $rec));
            // quanto foi vendido a prazo no período (para ver se a carteira cresce ou diminui)
            $novoFiado = q($db, "SELECT COALESCE(SUM(pp.valor_pago),0) AS v FROM pagamentos_pedido pp
                                   WHERE pp.tenant_id = :t AND pp.filial_id = :f AND UPPER(pp.forma_pagamento) = 'FIADO' AND pp.created_at BETWEEN :i AND :e",
                            $base + [':i' => $ini . ' 00:00:00', ':e' => $fim . ' 23:59:59'])[0]['v'];
            sair(200, ['success' => true, 'total_aberto' => $f($total), 'clientes' => count($clientes), 'pedidos' => count($abertos),
                'faixas' => array_map(fn($k, $v) => ['faixa' => $k, 'pedidos' => $v[0], 'valor' => $f($v[1])], array_keys($faixas), array_values($faixas)),
                'top' => array_map(fn($c) => ['nome' => $c['nome'], 'telefone' => $c['telefone'], 'pedidos' => $c['pedidos'], 'saldo' => $f($c['saldo']), 'mais_antigo' => $c['mais_antigo']], $top),
                'recebido_periodo' => $f($recTotal), 'vendido_a_prazo_periodo' => $f($novoFiado),
                'recebimentos' => array_map(fn($r) => ['dia' => $r['dia'], 'forma' => nomeForma($r['forma']), 'valor' => $f($r['valor'])], $rec)]);

        default:
            sair(400, ['success' => false, 'message' => 'Relatório não reconhecido.']);
    }
} catch (\Throwable $e) {
    error_log('relatorios.php (' . $acao . '): ' . $e->getMessage());
    sair(500, ['success' => false, 'message' => 'Não foi possível gerar este relatório agora.']);
}
