<?php

namespace System\WhatsApp;

class ProductSearchHelper
{
    public static function search($db, int $tenantId, int $filialId, string $query, int $limit = 10, bool $ignoreStock = false): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['success' => false, 'message' => 'Termo de busca vazio'];
        }

        $categoryKey = self::detectCategory($query);
        if ($categoryKey !== null) {
            return self::searchByCategory($db, $tenantId, $filialId, $categoryKey, max($limit, 15), $ignoreStock);
        }

        $query = self::expandQuery($query);

        $produtos = self::searchByName($db, $tenantId, $filialId, $query, $limit);

        if (empty($produtos)) {
            return ['success' => true, 'message' => 'Nenhum produto encontrado com esse nome.', 'produtos' => []];
        }

        return self::formatResults($produtos, $ignoreStock);
    }

    public static function listPromotions($db, int $tenantId, int $filialId, int $limit = 30): array
    {
        $produtos = $db->fetchAll(
            "SELECT id, nome, preco_normal, preco_promocional, em_promocao, estoque_atual, ativo
             FROM produtos
             WHERE tenant_id = ? AND filial_id = ?
               AND em_promocao = true
               AND COALESCE(preco_promocional, 0) > 0
               AND COALESCE(ativo, true) = true
             ORDER BY nome ASC
             LIMIT ?",
            [$tenantId, $filialId, $limit]
        );

        if (empty($produtos)) {
            return [
                'success' => true,
                'message' => 'Nenhum produto em promoção no momento.',
                'total' => 0,
                'produtos' => [],
            ];
        }

        $formatted = [];
        $lines = ['*Produtos em promoção (' . count($produtos) . '):*'];
        $index = 1;
        foreach ($produtos as $p) {
            $precoPromo = (float) ($p['preco_promocional'] ?? 0);
            $precoNormal = (float) ($p['preco_normal'] ?? 0);
            $formatted[] = [
                'index' => $index,
                'id' => (int) $p['id'],
                'nome' => $p['nome'],
                'preco_normal' => $precoNormal,
                'preco_promocional' => $precoPromo,
                'em_promocao' => true,
                'preco_efetivo' => $precoPromo,
                'disponivel' => true,
            ];
            $lines[] = sprintf(
                '%d. %s — De R$ %s por R$ %s (produto_id: %d)',
                $index,
                $p['nome'],
                number_format($precoNormal, 2, ',', '.'),
                number_format($precoPromo, 2, ',', '.'),
                $p['id']
            );
            $index++;
        }

        return [
            'success' => true,
            'message' => implode("\n", $lines) . "\n\nResponda com o *número* ou o *produto_id* do item desejado.",
            'total' => count($formatted),
            'produtos' => $formatted,
            'menu_tipo' => 'promocoes',
        ];
    }

    private static function searchByName($db, int $tenantId, int $filialId, string $query, int $limit): array
    {
        $sql = "SELECT id, nome, preco_normal, preco_promocional, em_promocao, estoque_atual, ativo
                FROM produtos
                WHERE tenant_id = ? AND filial_id = ? AND COALESCE(ativo, true) = true
                  AND nome ILIKE ?
                ORDER BY
                    CASE WHEN nome ILIKE ? THEN 0 ELSE 1 END,
                    LENGTH(nome) ASC
                LIMIT ?";

        $produtos = $db->fetchAll($sql, [
            $tenantId,
            $filialId,
            '%' . $query . '%',
            $query,
            $limit,
        ]);

        if (empty($produtos)) {
            $words = preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($words as $word) {
                if (strlen($word) < 3) {
                    continue;
                }
                $produtos = $db->fetchAll($sql, [
                    $tenantId,
                    $filialId,
                    '%' . $word . '%',
                    $word,
                    $limit,
                ]);
                if (!empty($produtos)) {
                    break;
                }
            }
        }

        return $produtos;
    }

    private static function searchByCategory($db, int $tenantId, int $filialId, string $categoryKey, int $limit, bool $ignoreStock): array
    {
        $categoryPattern = self::categorySqlPattern($categoryKey);
        $nameFilter = self::categoryNameFilter($categoryKey);

        $params = [$tenantId, $filialId, $categoryPattern];
        $nameSql = '';
        if ($nameFilter !== '') {
            $nameSql = ' OR (' . $nameFilter . ')';
        }

        $sql = "SELECT p.id, p.nome, p.preco_normal, p.preco_promocional, p.em_promocao, p.estoque_atual, p.ativo
                FROM produtos p
                LEFT JOIN categorias c ON p.categoria_id = c.id AND c.tenant_id = p.tenant_id
                WHERE p.tenant_id = ? AND p.filial_id = ? AND COALESCE(p.ativo, true) = true
                  AND (c.nome ILIKE ? {$nameSql})
                ORDER BY p.nome ASC
                LIMIT ?";

        $params[] = $limit;
        $produtos = $db->fetchAll($sql, $params);

        if (empty($produtos)) {
            return ['success' => true, 'message' => 'Nenhum produto encontrado nesta categoria.', 'produtos' => []];
        }

        $result = self::formatResults($produtos, $ignoreStock);
        $result['categoria'] = $categoryKey;
        $result['message'] = sprintf('Encontrei %d produto(s) em *%s*:', count($result['produtos']), self::categoryLabel($categoryKey));

        return $result;
    }

    private static function formatResults(array $produtos, bool $ignoreStock): array
    {
        $formatted = [];
        foreach ($produtos as $p) {
            $emPromo = !empty($p['em_promocao']) && (float) ($p['preco_promocional'] ?? 0) > 0;
            $precoEfetivo = $emPromo ? (float) $p['preco_promocional'] : (float) $p['preco_normal'];
            $formatted[] = [
                'id' => (int) $p['id'],
                'nome' => $p['nome'],
                'preco_normal' => (float) $p['preco_normal'],
                'preco_promocional' => (float) ($p['preco_promocional'] ?? 0),
                'em_promocao' => $emPromo,
                'preco_efetivo' => $precoEfetivo,
                'disponivel' => $ignoreStock ? true : ((float) ($p['estoque_atual'] ?? 0) > 0),
            ];
        }

        if ($ignoreStock) {
            return [
                'success' => true,
                'produtos' => $formatted,
                'ignore_stock' => true,
                'message' => 'Estoque desativado para este atendimento — todos os produtos podem ser vendidos.',
            ];
        }

        return ['success' => true, 'produtos' => $formatted];
    }

    private static function detectCategory(string $query): ?string
    {
        $q = mb_strtolower(trim($query));
        $maps = [
            'bebida' => ['bebida', 'bebidas', 'drink', 'drinks', 'o que tem para beber', 'cardapio de bebidas', 'cardápio de bebidas'],
            'refrigerante' => ['refrigerante', 'refrigerantes', 'refri', 'soda', 'soft drink'],
            'cerveja' => ['cerveja', 'cervejas', 'chopp', 'chope', 'chop'],
            'suco' => ['suco', 'sucos'],
            'agua' => ['água', 'agua', 'aguas', 'águas'],
            'energetico' => ['energético', 'energetico', 'energy', 'red bull', 'monster', 'energ'],
            'vinho' => ['vinho', 'vinhos'],
            'promocao' => ['promoção', 'promocao', 'promoções', 'promocoes', 'oferta', 'ofertas', 'desconto', 'descontos'],
        ];

        foreach ($maps as $key => $terms) {
            foreach ($terms as $term) {
                if ($q === $term || str_contains($q, $term)) {
                    return $key === 'promocao' ? null : $key;
                }
            }
        }

        return null;
    }

    private static function categorySqlPattern(string $categoryKey): string
    {
        return match ($categoryKey) {
            'bebida' => '%bebida%',
            'refrigerante' => '%bebida%',
            'cerveja' => '%bebida%',
            'suco' => '%bebida%',
            'agua' => '%bebida%',
            'energetico' => '%bebida%',
            'vinho' => '%bebida%',
            default => '%' . $categoryKey . '%',
        };
    }

    private static function categoryNameFilter(string $categoryKey): string
    {
        return match ($categoryKey) {
            'refrigerante' => "(p.nome ILIKE '%coca%' OR p.nome ILIKE '%guaran%' OR p.nome ILIKE '%sprite%' OR p.nome ILIKE '%fanta%' OR p.nome ILIKE '%pepsi%' OR p.nome ILIKE '%schweppes%' OR p.nome ILIKE '%frukito%' OR p.nome ILIKE '%soda%')",
            'cerveja' => "(p.nome ILIKE '%cervej%' OR p.nome ILIKE '%brahma%' OR p.nome ILIKE '%heinek%' OR p.nome ILIKE '%amstel%' OR p.nome ILIKE '%antarct%')",
            'suco' => "(p.nome ILIKE '%suco%' OR p.nome ILIKE '%frukito%')",
            'agua' => "(p.nome ILIKE '%agua%' OR p.nome ILIKE '%água%')",
            'energetico' => "(p.nome ILIKE '%energ%' OR p.nome ILIKE '%monster%' OR p.nome ILIKE '%red bull%')",
            'vinho' => "(p.nome ILIKE '%vinho%' OR p.nome ILIKE '%merlot%' OR p.nome ILIKE '%moscat%')",
            default => '',
        };
    }

    private static function categoryLabel(string $categoryKey): string
    {
        return match ($categoryKey) {
            'bebida' => 'Bebidas',
            'refrigerante' => 'Refrigerantes',
            'cerveja' => 'Cervejas',
            'suco' => 'Sucos',
            'agua' => 'Água',
            'energetico' => 'Energéticos',
            'vinho' => 'Vinhos',
            default => ucfirst($categoryKey),
        };
    }

    private static function expandQuery(string $query): string
    {
        $q = mb_strtolower(trim($query));
        $shortcuts = [
            'lat' => 'coca lata',
            'lata' => 'coca lata',
            'ks' => 'coca ks',
            '600' => 'coca 600',
            '2l' => 'coca 2l',
            '2 l' => 'coca 2l',
            'zero' => 'coca zero',
        ];

        if (isset($shortcuts[$q])) {
            return $shortcuts[$q];
        }

        if (strlen($q) <= 4 && !str_contains($q, ' ')) {
            return 'coca ' . $q;
        }

        return $query;
    }
}
