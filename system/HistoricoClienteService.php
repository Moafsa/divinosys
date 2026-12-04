<?php

namespace System;

require_once __DIR__ . '/TelefoneHelper.php';

/**
 * Histórico completo de um cliente: pedidos, o que foi pedido em cada um e como foi pago.
 *
 * Quais pedidos entram:
 *  1. os lançados no fiado do cliente (vendas_fiadas);
 *  2. os ligados ao cadastro do cliente (pedido.usuario_global_id);
 *  3. os feitos com o mesmo telefone, SOMENTE quando o nome no pedido é compatível ou genérico ("Cliente Mesa").
 *     Há telefones usados por pessoas diferentes: esses pedidos ficam de fora (e o arquivo avisa quantos).
 *
 * "Em aberto" considera apenas o fiado do próprio cliente (um pedido pode ter sido dividido com outra pessoa).
 */
class HistoricoClienteService
{
    private Database $db;
    private int $tenantId;
    private int $filialId;

    public function __construct(Database $db, int $tenantId, int $filialId)
    {
        $this->db = $db;
        $this->tenantId = $tenantId;
        $this->filialId = $filialId;
    }

    public static function nomeGenerico(?string $nome): bool
    {
        $n = mb_strtolower(trim((string)$nome));
        return $n === '' || in_array($n, ['cliente', 'cliente mesa', 'cliente cadastrado', 'cliente não identificado', 'cliente nao identificado', 'cliente delivery', 'delivery', 'balcão', 'balcao'], true)
            || (bool)preg_match('/^(cliente\s+)?mesa\s*\d*$/u', $n);
    }

    private static function semAcento(string $s): string
    {
        $s = mb_strtolower(trim($s));
        return strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
    }

    /** O nome escrito no pedido pode ser deste cliente? (mesmo primeiro nome, um contido no outro, ou nome genérico) */
    public static function nomeCompativel(?string $noPedido, array $nomesDoCliente): bool
    {
        if (self::nomeGenerico($noPedido)) {
            return true;
        }
        $a = self::semAcento((string)$noPedido);
        $a1 = preg_split('/\s+/', $a)[0] ?? '';
        foreach ($nomesDoCliente as $nome) {
            if (self::nomeGenerico($nome)) {
                continue;
            }
            $b = self::semAcento((string)$nome);
            $b1 = preg_split('/\s+/', $b)[0] ?? '';
            if ($a === $b || (mb_strlen($a1) >= 3 && $a1 === $b1) || (mb_strlen($a) >= 4 && str_contains($b, $a)) || (mb_strlen($b) >= 4 && str_contains($a, $b))) {
                return true;
            }
        }
        return false;
    }

    /** Chave de telefone utilizável (8 últimos dígitos); vazio para telefones ausentes ou de preenchimento (0000..., 9999...). */
    private static function chaveValida(?string $telefone): string
    {
        $k = TelefoneHelper::chaveAgrupamento($telefone);
        return (strlen($k) === 8 && !preg_match('/^(\d)\1{7}$/', $k) && $k !== '12345678') ? $k : '';
    }

    private static function marcadores(array $itens): string
    {
        return implode(',', array_fill(0, count($itens), '?'));
    }

    /**
     * @param string $ref  "f-12" (cliente do fiado) ou "345" (cadastro de cliente)
     * @return array|null  null quando o cliente não existe neste estabelecimento
     */
    public function montar(string $ref, ?string $ini = null, ?string $fim = null, bool $somenteAbertos = false): ?array
    {
        $fiadoIds = [];
        $cadastroIds = [];
        $nomes = [];
        $telefone = '';
        $documento = '';

        if (preg_match('/^f-(\d+)$/', $ref, $m)) {
            $c = $this->db->fetch("SELECT id, nome, telefone, cpf_cnpj FROM clientes_fiado WHERE id = ? AND tenant_id = ?", [(int)$m[1], $this->tenantId]);
            if (!$c) {
                return null;
            }
            $fiadoIds[] = (int)$c['id'];
        } elseif (ctype_digit($ref)) {
            $c = $this->db->fetch("SELECT id, nome, telefone, cpf AS cpf_cnpj FROM usuarios_globais WHERE id = ?", [(int)$ref]);
            if (!$c) {
                return null;
            }
            // o cadastro é compartilhado entre estabelecimentos: só vale se tiver relação com ESTE
            $relacao = $this->db->fetch(
                "SELECT 1 AS x WHERE EXISTS (SELECT 1 FROM pedido WHERE usuario_global_id = ? AND tenant_id = ?)
                    OR EXISTS (SELECT 1 FROM cliente_estabelecimentos WHERE usuario_global_id = ? AND tenant_id = ?)
                    OR EXISTS (SELECT 1 FROM pagamentos_pedido WHERE usuario_global_id = ? AND tenant_id = ?)",
                [(int)$ref, $this->tenantId, (int)$ref, $this->tenantId, (int)$ref, $this->tenantId]
            );
            if (!$relacao) {
                return null;
            }
            $cadastroIds[] = (int)$c['id'];
        } else {
            return null;
        }
        $nomes[] = (string)$c['nome'];
        $telefone = (string)($c['telefone'] ?? '');
        $documento = (string)($c['cpf_cnpj'] ?? '');
        $chave = self::chaveValida($telefone);
        $sqlChave = "RIGHT(REGEXP_REPLACE(COALESCE(%s, ''), '[^0-9]', '', 'g'), 8) = ?";

        if ($chave !== '') {
            foreach ($this->db->fetchAll("SELECT id, nome FROM clientes_fiado WHERE tenant_id = ? AND " . sprintf($sqlChave, 'telefone'), [$this->tenantId, $chave]) as $r) {
                if (self::nomeCompativel($r['nome'], $nomes) || self::nomeGenerico($nomes[0])) {
                    $fiadoIds[] = (int)$r['id'];
                    $nomes[] = (string)$r['nome'];
                }
            }
            foreach ($this->db->fetchAll("SELECT id, nome FROM usuarios_globais WHERE " . sprintf($sqlChave, 'telefone') . " LIMIT 200", [$chave]) as $r) {
                if (self::nomeCompativel($r['nome'], $nomes)) {
                    $cadastroIds[] = (int)$r['id'];
                }
            }
        }
        $fiadoIds = array_values(array_unique($fiadoIds));
        $cadastroIds = array_values(array_unique($cadastroIds));

        // 1) fiado do cliente
        $vendas = $fiadoIds
            ? $this->db->fetchAll("SELECT id, pedido_id, valor_total, COALESCE(valor_pago, 0) AS valor_pago, status, created_at, data_vencimento
                                     FROM vendas_fiadas WHERE tenant_id = ? AND cliente_id IN (" . self::marcadores($fiadoIds) . ")", array_merge([$this->tenantId], $fiadoIds))
            : [];
        $vendasPorPedido = [];
        $avulsas = [];
        foreach ($vendas as $v) {
            if ($v['pedido_id']) {
                $vendasPorPedido[(int)$v['pedido_id']][] = $v;
            } else {
                $avulsas[] = $v;
            }
        }
        $ids = array_fill_keys(array_keys($vendasPorPedido), 'Fiado');

        // 2) cadastro
        if ($cadastroIds) {
            foreach ($this->db->fetchAll("SELECT idpedido FROM pedido WHERE tenant_id = ? AND filial_id = ? AND usuario_global_id IN (" . self::marcadores($cadastroIds) . ")",
                array_merge([$this->tenantId, $this->filialId], $cadastroIds)) as $r) {
                $ids[(int)$r['idpedido']] ??= 'Cadastro';
            }
        }

        // 3) mesmo telefone, com nome compatível
        $deOutroNome = 0;
        if ($chave !== '') {
            foreach ($this->db->fetchAll("SELECT idpedido, cliente FROM pedido WHERE tenant_id = ? AND filial_id = ? AND " . sprintf($sqlChave, 'telefone_cliente'),
                [$this->tenantId, $this->filialId, $chave]) as $r) {
                $pid = (int)$r['idpedido'];
                if (isset($ids[$pid])) {
                    continue;
                }
                if (self::nomeCompativel($r['cliente'], $nomes)) {
                    $ids[$pid] = 'Telefone';
                } else {
                    $deOutroNome++;
                }
            }
        }

        $pedidos = $this->detalhar($ids, $vendasPorPedido, $fiadoIds);

        foreach ($avulsas as $v) {
            $aberto = $v['status'] === 'pago' ? 0.0 : max(0, (float)$v['valor_total'] - (float)$v['valor_pago']);
            $pedidos[] = ['id' => null, 'data' => substr((string)$v['created_at'], 0, 10), 'hora' => '', 'origem' => 'Lançamento de fiado sem pedido', 'status' => '',
                'nome_no_pedido' => '', 'observacao' => '', 'vinculo' => 'Fiado', 'total' => round((float)$v['valor_total'], 2), 'desconto' => 0.0, 'itens' => [],
                'pagamentos' => $this->recebimentos([(int)$v['id']]), 'pago' => round((float)$v['valor_pago'], 2), 'fiado' => round((float)$v['valor_total'], 2),
                'em_aberto' => round($aberto, 2), 'situacao' => $aberto > 0.01 ? 'Em aberto' : 'Pago', 'dividido' => false, 'cancelado' => false];
        }

        // filtros
        $pedidos = array_values(array_filter($pedidos, function ($p) use ($ini, $fim, $somenteAbertos) {
            if ($ini && $p['data'] < $ini) {
                return false;
            }
            if ($fim && $p['data'] > $fim) {
                return false;
            }
            return !$somenteAbertos || $p['em_aberto'] > 0.01;
        }));
        usort($pedidos, fn($a, $b) => [$a['data'], $a['hora'], $a['id']] <=> [$b['data'], $b['hora'], $b['id']]);

        $resumo = ['pedidos' => 0, 'total' => 0.0, 'descontos' => 0.0, 'pago' => 0.0, 'em_aberto' => 0.0, 'formas' => []];
        foreach ($pedidos as $p) {
            if ($p['cancelado']) {
                continue;
            }
            $resumo['pedidos']++;
            $resumo['total'] += $p['total'];
            $resumo['descontos'] += $p['desconto'];
            $resumo['pago'] += $p['pago'];
            $resumo['em_aberto'] += $p['em_aberto'];
            foreach ($p['pagamentos'] as $pg) {
                $resumo['formas'][$pg['forma']] = ($resumo['formas'][$pg['forma']] ?? 0) + $pg['valor'];
            }
        }
        arsort($resumo['formas']);

        // nome mais informativo para o cabeçalho
        $nomeExibicao = $nomes[0];
        foreach ($nomes as $n) {
            if (self::nomeGenerico($nomeExibicao) && !self::nomeGenerico($n)) {
                $nomeExibicao = $n;
            }
        }

        return ['cliente' => ['nome' => $nomeExibicao, 'telefone' => $telefone, 'documento' => $documento],
            'pedidos' => $pedidos, 'resumo' => $resumo, 'excluidos_outro_nome' => $deOutroNome,
            'periodo' => [$ini, $fim], 'somente_abertos' => $somenteAbertos];
    }

    /** Recebimentos de fiado (baixas) das vendas informadas. */
    private function recebimentos(array $vendaIds): array
    {
        if (!$vendaIds) {
            return [];
        }
        $linhas = $this->db->fetchAll("SELECT COALESCE(data_pagamento, created_at) AS quando, forma_pagamento, valor_pago FROM pagamentos_fiado
                                         WHERE tenant_id = ? AND venda_fiada_id IN (" . self::marcadores($vendaIds) . ") ORDER BY 1",
            array_merge([$this->tenantId], $vendaIds));
        return array_map(fn($r) => ['data' => (string)$r['quando'], 'forma' => self::nomeForma($r['forma_pagamento']), 'valor' => round((float)$r['valor_pago'], 2), 'tipo' => 'Recebimento de fiado'], $linhas);
    }

    public static function nomeForma(?string $forma): string
    {
        $m = mb_strtolower(trim((string)$forma));
        if ($m === '') {
            return 'Não informada';
        }
        return $m === 'pix' ? 'PIX' : mb_convert_case($m, MB_CASE_TITLE);
    }

    private function detalhar(array $ids, array $vendasPorPedido, array $fiadoIds): array
    {
        $saida = [];
        foreach (array_chunk(array_keys($ids), 400) as $lote) {
            $in = self::marcadores($lote);
            $base = array_merge([$this->tenantId], $lote);

            $cab = $this->db->fetchAll("SELECT idpedido, data, hora_pedido, idmesa, delivery, cliente, status, status_pagamento, valor_total, saldo_devedor, observacao, forma_pagamento
                                          FROM pedido WHERE tenant_id = ? AND idpedido IN ($in)", $base);

            $itens = [];
            foreach ($this->db->fetchAll("SELECT pi.pedido_id, pi.quantidade, pi.valor_unitario, pi.valor_total, pi.tamanho, pi.observacao, pi.ingredientes_com, pi.ingredientes_sem,
                                                 COALESCE(pr.nome, 'Produto removido (código ' || pi.produto_id || ')') AS nome
                                            FROM pedido_itens pi LEFT JOIN produtos pr ON pr.id = pi.produto_id
                                           WHERE pi.tenant_id = ? AND pi.pedido_id IN ($in) ORDER BY pi.id", $base) as $i) {
                $itens[(int)$i['pedido_id']][] = [
                    'nome' => $i['nome'], 'qtd' => (int)$i['quantidade'], 'unitario' => round((float)$i['valor_unitario'], 2), 'total' => round((float)$i['valor_total'], 2),
                    'tamanho' => ($i['tamanho'] && $i['tamanho'] !== 'normal') ? $i['tamanho'] : '',
                    'com' => self::lista($i['ingredientes_com']), 'sem' => self::lista($i['ingredientes_sem']), 'obs' => trim((string)$i['observacao']),
                ];
            }

            $pagtos = [];
            foreach ($this->db->fetchAll("SELECT pedido_id, forma_pagamento, valor_pago, created_at FROM pagamentos_pedido WHERE tenant_id = ? AND pedido_id IN ($in) ORDER BY created_at, id", $base) as $r) {
                $pagtos[(int)$r['pedido_id']][] = $r;
            }
            $descontos = [];
            foreach ($this->db->fetchAll("SELECT pedido_id, SUM(valor_desconto) AS v FROM descontos_aplicados WHERE tenant_id = ? AND pedido_id IN ($in) GROUP BY 1", $base) as $r) {
                $descontos[(int)$r['pedido_id']] = (float)$r['v'];
            }
            $outrosFiados = [];
            foreach ($this->db->fetchAll("SELECT pedido_id, cliente_id FROM vendas_fiadas WHERE tenant_id = ? AND pedido_id IN ($in)", $base) as $r) {
                if (!in_array((int)$r['cliente_id'], $fiadoIds, true)) {
                    $outrosFiados[(int)$r['pedido_id']] = true;
                }
            }

            foreach ($cab as $p) {
                $pid = (int)$p['idpedido'];
                $minhas = $vendasPorPedido[$pid] ?? [];
                $dividido = isset($outrosFiados[$pid]);

                $pagamentos = [];
                $lancadoFiado = 0.0;
                $descontoPag = 0.0;
                foreach ($pagtos[$pid] ?? [] as $r) {
                    $forma = mb_strtoupper(trim((string)$r['forma_pagamento']));
                    if ($forma === 'FIADO') {
                        $lancadoFiado += (float)$r['valor_pago'];
                    } elseif ($forma === 'DESCONTO') {
                        $descontoPag += (float)$r['valor_pago'];
                    } elseif ((float)$r['valor_pago'] > 0) {
                        $pagamentos[] = ['data' => (string)$r['created_at'], 'forma' => self::nomeForma($r['forma_pagamento']), 'valor' => round((float)$r['valor_pago'], 2), 'tipo' => 'Pagamento no pedido'];
                    }
                }
                $pagamentos = array_merge($pagamentos, $this->recebimentos(array_map(fn($v) => (int)$v['id'], $minhas)));
                $pago = array_sum(array_column($pagamentos, 'valor'));
                $total = (float)$p['valor_total'];
                $desconto = max($descontos[$pid] ?? 0.0, $descontoPag);
                $cancelado = stripos((string)$p['status'], 'cancel') === 0;

                if ($cancelado) {
                    $aberto = 0.0;
                } elseif ($minhas) {
                    $aberto = 0.0;
                    foreach ($minhas as $v) {
                        if ($v['status'] !== 'pago') {
                            $aberto += max(0, (float)$v['valor_total'] - (float)$v['valor_pago']);
                        }
                    }
                } elseif ($dividido || $p['status_pagamento'] === 'quitado') {
                    $aberto = 0.0;
                } else {
                    $aberto = (float)$p['saldo_devedor'] > 0.01 ? (float)$p['saldo_devedor'] : max(0, $total - $desconto - $pago);
                }

                $fiado = $minhas ? array_sum(array_map(fn($v) => (float)$v['valor_total'], $minhas)) : $lancadoFiado;
                $situacao = $cancelado ? 'Cancelado' : ($aberto > 0.01 ? ($pago > 0.01 ? 'Parcial' : 'Em aberto') : 'Pago');

                $saida[] = [
                    'id' => $pid, 'data' => (string)$p['data'], 'hora' => substr((string)$p['hora_pedido'], 0, 5),
                    'origem' => ($p['idmesa'] === '999' || $p['delivery']) ? 'Delivery' : ($p['idmesa'] === '998' ? 'Balcão' : 'Mesa ' . $p['idmesa']),
                    'status' => (string)$p['status'], 'nome_no_pedido' => (string)$p['cliente'], 'observacao' => trim((string)$p['observacao']),
                    'vinculo' => $ids[$pid], 'total' => round($total, 2), 'desconto' => round($desconto, 2), 'itens' => $itens[$pid] ?? [],
                    'pagamentos' => $pagamentos, 'pago' => round($pago, 2), 'fiado' => round($fiado, 2), 'em_aberto' => round($aberto, 2),
                    'situacao' => $situacao, 'dividido' => $dividido, 'cancelado' => $cancelado,
                ];
            }
        }
        return $saida;
    }

    private static function lista($valor): array
    {
        $v = trim((string)$valor);
        if ($v === '' || $v === '[]') {
            return [];
        }
        if ($v[0] === '[') {
            $j = json_decode($v, true);
            if (is_array($j)) {
                return array_values(array_filter(array_map(fn($x) => is_array($x) ? (string)($x['nome'] ?? '') : (string)$x, $j)));
            }
        }
        return array_values(array_filter(array_map('trim', explode(',', $v))));
    }
}
