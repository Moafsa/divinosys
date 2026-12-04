<?php

namespace System;

/**
 * Impressão automática: cadastro de impressoras por estabelecimento e fila de trabalhos.
 * Cada impressora tem uma Central de Impressão (janela do navegador ou programa no PC) que busca os trabalhos pelo token.
 */
class ImpressaoHelper
{
    private static $tabelasOk = false;

    public static function garantirTabelas($db): void
    {
        if (self::$tabelasOk) {
            return;
        }
        $r = $db->fetch("SELECT to_regclass('public.impressoras') AS i, to_regclass('public.fila_impressao') AS f");
        if (empty($r['i']) || empty($r['f'])) {
            $db->query("CREATE TABLE IF NOT EXISTS impressoras (
                id SERIAL PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                filial_id INTEGER,
                nome VARCHAR(80) NOT NULL,
                token VARCHAR(64) NOT NULL UNIQUE,
                largura_mm INTEGER NOT NULL DEFAULT 80,
                vias INTEGER NOT NULL DEFAULT 1,
                modelo VARCHAR(20) NOT NULL DEFAULT 'completo',
                categorias JSONB,
                tipos JSONB,
                ativa BOOLEAN NOT NULL DEFAULT true,
                ultimo_contato TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT NOW()
            )");
            $db->query("CREATE TABLE IF NOT EXISTS fila_impressao (
                id BIGSERIAL PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                filial_id INTEGER,
                impressora_id INTEGER NOT NULL REFERENCES impressoras(id) ON DELETE CASCADE,
                pedido_id INTEGER,
                tipo VARCHAR(20) NOT NULL DEFAULT 'novo',
                status VARCHAR(12) NOT NULL DEFAULT 'pendente',
                tentativas INTEGER NOT NULL DEFAULT 0,
                erro TEXT,
                payload JSONB NOT NULL,
                bloqueado_ate TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT NOW(),
                impresso_em TIMESTAMP
            )");
            $db->query("CREATE INDEX IF NOT EXISTS idx_fila_impressao_estacao ON fila_impressao (impressora_id, status)");
        }
        self::$tabelasOk = true;
    }

    public static function gerarToken(): string
    {
        return bin2hex(random_bytes(20));
    }

    public static function impressoraPorToken($db, $token)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }
        self::garantirTabelas($db);
        $imp = $db->fetch("SELECT * FROM impressoras WHERE token = ? AND ativa = true", [$token]);
        return $imp ?: null;
    }

    /** mesa | delivery | retirada, a partir do código da mesa do pedido (999 = delivery, 998 = retirada). */
    public static function tipoDoPedido($idmesa): string
    {
        $m = (string)$idmesa;
        if ($m === '999') {
            return 'delivery';
        }
        if ($m === '998') {
            return 'retirada';
        }
        return 'mesa';
    }

    private static function lista($texto): array
    {
        if ($texto === null || trim((string)$texto) === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', (string)$texto)), function ($x) {
            return $x !== '' && $x !== 'Array';
        }));
    }

    /** Foto do pedido no momento da criação (o cupom não muda se o pedido for editado depois). */
    public static function montarPayload($db, $tenantId, $filialId, $pedidoId, string $canal = 'garcom')
    {
        $p = $db->fetch("SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ?", [$pedidoId, $tenantId]);
        if (!$p) {
            return null;
        }

        $itensDb = $db->fetchAll(
            "SELECT pi.*, pr.nome AS produto_nome, c.nome AS categoria_nome
             FROM pedido_itens pi
             LEFT JOIN produtos pr ON pr.id = pi.produto_id
             LEFT JOIN categorias c ON c.id = pr.categoria_id
             WHERE pi.pedido_id = ? ORDER BY pi.id",
            [$pedidoId]
        );

        $tipo = self::tipoDoPedido($p['idmesa']);
        $mesaRotulo = 'Mesa ' . $p['idmesa'];
        if ($tipo === 'delivery') {
            $mesaRotulo = 'Delivery';
        } elseif ($tipo === 'retirada') {
            $mesaRotulo = 'Retirada no balcão';
        } else {
            try {
                $m = $db->fetch("SELECT tipo_atendimento FROM mesas WHERE id_mesa = ? AND tenant_id = ? AND filial_id = ?", [(string)$p['idmesa'], $tenantId, $filialId]);
                if ($m && ($m['tipo_atendimento'] ?? '') === 'comanda') {
                    $mesaRotulo = 'Comanda ' . $p['idmesa'];
                }
            } catch (\Throwable $e) {
            }
        }

        $cliente = ['nome' => null, 'telefone' => $p['telefone_cliente'] ?? null, 'endereco' => null];
        $nomePedido = trim((string)($p['cliente'] ?? ''));
        if ($nomePedido !== '' && !in_array($nomePedido, ['Cliente Mesa', 'Cliente Cadastrado'], true)) {
            $cliente['nome'] = $nomePedido;
        }
        if (!empty($p['usuario_global_id'])) {
            try {
                $u = $db->fetch("SELECT nome, telefone FROM usuarios_globais WHERE id = ?", [$p['usuario_global_id']]);
                if ($u) {
                    $cliente['nome'] = $u['nome'] ?: $cliente['nome'];
                    $cliente['telefone'] = $u['telefone'] ?: $cliente['telefone'];
                }
                if ($tipo === 'delivery') {
                    $e = $db->fetch("SELECT * FROM enderecos WHERE usuario_global_id = ? ORDER BY principal DESC, id DESC LIMIT 1", [$p['usuario_global_id']]);
                    if ($e) {
                        $partes = array_filter([
                            trim(($e['logradouro'] ?? '') . (($e['numero'] ?? '') !== '' ? ', ' . $e['numero'] : '')),
                            $e['complemento'] ?? '',
                            $e['bairro'] ?? '',
                            trim(($e['cidade'] ?? '') . (($e['estado'] ?? '') !== '' ? '/' . $e['estado'] : '')),
                            ($e['referencia'] ?? '') !== '' ? 'Ref.: ' . $e['referencia'] : '',
                        ], function ($x) { return trim((string)$x) !== ''; });
                        $cliente['endereco'] = implode(' - ', $partes);
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        $atendente = null;
        if (!empty($p['usuario_id'])) {
            try {
                $a = $db->fetch("SELECT login FROM usuarios WHERE id = ?", [$p['usuario_id']]);
                $atendente = $a['login'] ?? null;
            } catch (\Throwable $e) {
            }
        }

        $est = $db->fetch("SELECT nome, telefone, endereco FROM filiais WHERE id = ? AND tenant_id = ?", [$filialId, $tenantId]) ?: [];

        $itens = [];
        foreach ($itensDb as $i) {
            $itens[] = [
                'qtd' => (int)$i['quantidade'],
                'nome' => $i['produto_nome'] ?: 'Produto',
                'categoria' => $i['categoria_nome'] ?? null,
                'tamanho' => (!empty($i['tamanho']) && $i['tamanho'] !== 'normal') ? $i['tamanho'] : null,
                'preco_unit' => (float)$i['valor_unitario'],
                'preco_total' => (float)$i['valor_total'],
                'com' => self::lista($i['ingredientes_com'] ?? null),
                'sem' => self::lista($i['ingredientes_sem'] ?? null),
                'obs' => trim((string)($i['observacao'] ?? '')) ?: null,
            ];
        }

        return [
            'pedido' => [
                'numero' => (int)$p['idpedido'],
                'tipo' => $tipo,
                'mesa' => $mesaRotulo,
                'canal' => $canal === 'online' ? 'Cardápio online' : 'Garçom',
                'data' => $p['data'] ?? null,
                'hora' => isset($p['hora_pedido']) ? substr((string)$p['hora_pedido'], 0, 5) : null,
                'observacao' => trim((string)($p['observacao'] ?? '')) ?: null,
                'total' => (float)$p['valor_total'],
                'pagamento' => $p['forma_pagamento_detalhada'] ?? ($p['forma_pagamento'] ?? null),
                'cliente' => $cliente,
                'atendente' => $atendente,
            ],
            'itens' => $itens,
            'estabelecimento' => [
                'nome' => $est['nome'] ?? '',
                'telefone' => $est['telefone'] ?? '',
                'endereco' => $est['endereco'] ?? '',
            ],
        ];
    }

    private static function jsonLista($valor): ?array
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $l = is_array($valor) ? $valor : json_decode((string)$valor, true);
        return is_array($l) ? $l : null;
    }

    public static function aceitaTipo(array $imp, string $tipo): bool
    {
        $tipos = self::jsonLista($imp['tipos'] ?? null);
        return $tipos === null || in_array($tipo, $tipos, true);
    }

    public static function filtrarItens(array $imp, array $itens): array
    {
        $cats = self::jsonLista($imp['categorias'] ?? null);
        if ($cats === null) {
            return $itens;
        }
        $cats = array_map('mb_strtolower', array_map('strval', $cats));
        return array_values(array_filter($itens, function ($i) use ($cats) {
            return in_array(mb_strtolower((string)($i['categoria'] ?? '')), $cats, true);
        }));
    }

    private static function inserirTrabalho($db, array $imp, ?int $pedidoId, string $tipo, array $payload): void
    {
        $payload['impressora'] = [
            'nome' => $imp['nome'],
            'largura_mm' => (int)$imp['largura_mm'],
            'vias' => (int)$imp['vias'],
            'modelo' => $imp['modelo'],
        ];
        $db->query(
            "INSERT INTO fila_impressao (tenant_id, filial_id, impressora_id, pedido_id, tipo, payload) VALUES (?, ?, ?, ?, ?, ?::jsonb)",
            [$imp['tenant_id'], $imp['filial_id'], $imp['id'], $pedidoId, $tipo, json_encode($payload, JSON_UNESCAPED_UNICODE)]
        );
    }

    /** Cria um trabalho para cada impressora ativa que aceita este pedido. Nunca interrompe a criação do pedido. */
    public static function enfileirarPedido($db, $tenantId, $filialId, $pedidoId, string $canal = 'garcom', string $tipoTrabalho = 'novo'): int
    {
        try {
            self::garantirTabelas($db);
            $impressoras = $db->fetchAll(
                "SELECT * FROM impressoras WHERE tenant_id = ? AND (filial_id = ? OR filial_id IS NULL) AND ativa = true ORDER BY id",
                [$tenantId, $filialId]
            );
            if (!$impressoras) {
                return 0;
            }
            $base = self::montarPayload($db, $tenantId, $filialId, $pedidoId, $canal);
            if (!$base) {
                return 0;
            }
            $n = 0;
            foreach ($impressoras as $imp) {
                if (!self::aceitaTipo($imp, $base['pedido']['tipo'])) {
                    continue;
                }
                $itens = self::filtrarItens($imp, $base['itens']);
                if (!$itens) {
                    continue;
                }
                $payload = $base;
                $payload['itens'] = $itens;
                self::inserirTrabalho($db, $imp, (int)$pedidoId, $tipoTrabalho, $payload);
                $n++;
            }
            return $n;
        } catch (\Throwable $e) {
            error_log('ImpressaoHelper::enfileirarPedido - ' . $e->getMessage());
            return 0;
        }
    }

    public static function enfileirarTeste($db, array $imp): void
    {
        $payload = [
            'pedido' => [
                'numero' => 0, 'tipo' => 'mesa', 'mesa' => 'TESTE', 'canal' => 'Teste',
                'data' => date('Y-m-d'), 'hora' => date('H:i'), 'observacao' => 'Cupom de teste da impressora',
                'total' => 0.0, 'pagamento' => null, 'cliente' => ['nome' => null, 'telefone' => null, 'endereco' => null], 'atendente' => null,
            ],
            'itens' => [[
                'qtd' => 1, 'nome' => 'Impressão de teste', 'categoria' => null, 'tamanho' => null,
                'preco_unit' => 0.0, 'preco_total' => 0.0, 'com' => ['Se você leu isto, está funcionando'], 'sem' => [], 'obs' => null,
            ]],
            'estabelecimento' => ['nome' => $imp['nome'], 'telefone' => '', 'endereco' => ''],
        ];
        self::inserirTrabalho($db, $imp, null, 'teste', $payload);
    }

    /** Entrega à Central os trabalhos pendentes (ou travados há mais de 60s), sem entregar o mesmo a duas centrais. */
    public static function reservarTrabalhos($db, int $impressoraId, int $limite = 5): array
    {
        $db->query(
            "UPDATE fila_impressao SET status = 'erro', erro = 'Número máximo de tentativas'
             WHERE impressora_id = ? AND status = 'imprimindo' AND tentativas >= 5 AND bloqueado_ate < NOW()",
            [$impressoraId]
        );
        $linhas = $db->fetchAll(
            "UPDATE fila_impressao
             SET status = 'imprimindo', tentativas = tentativas + 1, bloqueado_ate = NOW() + INTERVAL '60 seconds'
             WHERE id IN (
                 SELECT id FROM fila_impressao
                 WHERE impressora_id = ? AND tentativas < 5
                   AND (status = 'pendente' OR (status = 'imprimindo' AND bloqueado_ate < NOW()))
                 ORDER BY id LIMIT ? FOR UPDATE SKIP LOCKED
             )
             RETURNING id, tipo, payload, tentativas",
            [$impressoraId, $limite]
        );
        foreach ($linhas as &$l) {
            $l['payload'] = json_decode($l['payload'], true);
        }
        unset($l);
        usort($linhas, function ($a, $b) { return $a['id'] <=> $b['id']; });
        return $linhas;
    }
}
