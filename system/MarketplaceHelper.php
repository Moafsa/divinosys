<?php
namespace System;

/**
 * Lista pública de estabelecimentos com cardápio online (estilo iFood/Aiqfome).
 * Só devolve dados que o próprio cardápio público já mostra: nome, logo, endereço/cidade, horário e produtos.
 */
class MarketplaceHelper
{
    public static function restaurantes(Database $db, ?int $limite = null): array
    {
        $filiais = $db->fetchAll(
            "SELECT f.*, t.nome AS tenant_nome, t.logo_url AS tenant_logo
             FROM filiais f INNER JOIN tenants t ON t.id = f.tenant_id
             WHERE f.cardapio_online_ativo = true AND f.status = 'ativo'
             ORDER BY f.id" . ($limite ? ' LIMIT ' . (int)$limite : '')
        );
        if (!$filiais) {
            return [];
        }

        $temExibir = false;
        try {
            $col = $db->fetch("SELECT 1 AS ok FROM information_schema.columns WHERE table_name = 'produtos' AND column_name = 'exibir_cardapio_online'");
            $temExibir = !empty($col);
        } catch (\Throwable $e) {
        }
        $filtroExibir = $temExibir ? 'AND (p.exibir_cardapio_online IS NULL OR p.exibir_cardapio_online = true)' : '';

        $out = [];
        foreach ($filiais as $f) {
            $tid = (int)$f['tenant_id'];
            $fid = (int)$f['id'];

            $resumo = $db->fetch(
                "SELECT COUNT(*) AS total, COUNT(CASE WHEN p.em_promocao = true THEN 1 END) AS promos
                 FROM produtos p WHERE p.tenant_id = ? AND p.filial_id = ? AND p.ativo = true $filtroExibir",
                [$tid, $fid]
            );
            if ((int)($resumo['total'] ?? 0) === 0) {
                continue; // cardápio vazio não aparece na vitrine
            }
            $categorias = $db->fetchAll(
                "SELECT c.nome FROM produtos p INNER JOIN categorias c ON c.id = p.categoria_id
                 WHERE p.tenant_id = ? AND p.filial_id = ? AND p.ativo = true $filtroExibir
                 GROUP BY c.nome ORDER BY COUNT(*) DESC LIMIT 4",
                [$tid, $fid]
            );
            $produtos = $db->fetchAll(
                "SELECT p.nome, p.imagem, p.preco_normal, p.preco_promocional, p.em_promocao, c.nome AS categoria
                 FROM produtos p LEFT JOIN categorias c ON c.id = p.categoria_id
                 WHERE p.tenant_id = ? AND p.filial_id = ? AND p.ativo = true $filtroExibir
                 ORDER BY (p.imagem IS NULL OR p.imagem = ''), (p.em_promocao IS NOT TRUE), p.id LIMIT 6",
                [$tid, $fid]
            );

            $partes = array_map('trim', explode(',', (string)($f['endereco'] ?? '')));
            // bairro = primeiro trecho de texto depois da rua (ignora número da casa, CEP e sigla do estado)
            $bairro = '';
            foreach (array_slice($partes, 1) as $trecho) {
                if ($trecho !== '' && !preg_match('/^\d/', $trecho) && !preg_match('/^[A-Z]{2}$/', $trecho) && mb_strlen($trecho) > 3) { $bairro = $trecho; break; }
            }
            $cidade = trim((string)($f['cidade'] ?? ''));
            $estado = trim((string)($f['estado'] ?? ''));
            $local = trim(implode(' · ', array_filter([$bairro, $cidade . ($estado ? ' - ' . $estado : '')])));
            $nome = trim((string)$f['nome']);

            $out[] = [
                'tenant' => $tid,
                'filial' => $fid,
                'nome' => $nome,
                'logo' => $f['logo_url'] ?: ($f['tenant_logo'] ?: null),
                'cor' => preg_match('/^#[0-9a-fA-F]{6}$/', (string)($f['cor_primaria'] ?? '')) ? $f['cor_primaria'] : null,
                'cidade' => $cidade,
                'estado' => $estado,
                'bairro' => $bairro,
                'local' => $local,
                'endereco' => (string)($f['endereco'] ?? ''),
                'mapa' => 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(trim(($f['endereco'] ?? '') . ' ' . $cidade . ' ' . $estado)),
                'aberto' => self::estaAberto($f, $fid),
                'tempo' => (int)($f['tempo_medio_preparo'] ?? 20) + 10,
                'total' => (int)$resumo['total'],
                'promos' => (int)$resumo['promos'],
                'categorias' => array_column($categorias, 'nome'),
                'produtos' => $produtos,
                'url' => 'index.php?view=cardapio_online&tenant=' . $tid . '&filial=' . $fid,
            ];
        }
        // abertos primeiro, depois por nome
        usort($out, fn($a, $b) => [$b['aberto'], $a['nome']] <=> [$a['aberto'], $b['nome']]);
        return $out;
    }

    private static function estaAberto(array $filial, int $filialId): bool
    {
        $horarios = json_decode($filial['horario_funcionamento'] ?? '{}', true);
        try {
            $dia = TimeHelper::currentDayName($filialId);
            $agora = TimeHelper::currentHour($filialId);
        } catch (\Throwable $e) {
            return false;
        }
        if (empty($horarios)) {
            return $agora >= '08:00' && $agora <= '22:00';
        }
        $h = $horarios[$dia] ?? null;
        if (!is_array($h) || empty($h['aberto'])) {
            return false;
        }
        $periodos = $h['periodos'] ?? (isset($h['inicio'], $h['fim']) ? [['inicio' => $h['inicio'], 'fim' => $h['fim']]] : [['inicio' => '08:00', 'fim' => '22:00']]);
        foreach ($periodos as $p) {
            if ($agora >= ($p['inicio'] ?? '00:00') && $agora <= ($p['fim'] ?? '23:59')) {
                return true;
            }
        }
        return false;
    }
}
