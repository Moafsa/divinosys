<?php
require_once __DIR__ . '/GolPayClient.php';

/**
 * Envia o cardápio da filial para o marketplace do GolPay (vitrine de delivery), com a seção = categoria.
 * O Divinosys é a fonte do cardápio: o que está inativo/oculto aqui vai como indisponível, e o que foi
 * excluído é removido do GolPay. Preço = preço normal (promocional vigente, quando houver).
 */
class GolPayMenu
{
    /** Identificador do produto no GolPay (único por estabelecimento, que é uma filial). */
    public static function externalId(int $produtoId): string { return 'p' . $produtoId; }

    private static function urlAbsoluta(?string $u): ?string
    {
        $u = trim((string) $u);
        if ($u === '') return null;
        if (preg_match('~^https?://~i', $u)) return $u;
        $base = rtrim((string) getenv('APP_PUBLIC_URL'), '/');
        return $base !== '' ? $base . '/' . ltrim($u, '/') : null;
    }

    /** @return array ['enviados'=>int,'indisponiveis'=>int,'removidos'=>int,'erros'=>string[]] */
    public static function sincronizar($db, int $tenantId, int $filialId, ?GolPayClient $client = null): array
    {
        $client = $client ?: GolPayClient::forTenant($db, $tenantId, $filialId);
        if (!$client) throw new \Exception('GolPay não configurado para esta filial');

        $temExibir = (bool) $db->fetch("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'produtos' AND column_name = 'exibir_cardapio_online' LIMIT 1");
        $rows = $db->fetchAll(
            "SELECT p.*, c.nome AS categoria_nome FROM produtos p LEFT JOIN categorias c ON p.categoria_id = c.id
              WHERE p.tenant_id = ? AND p.filial_id = ? ORDER BY c.nome, p.nome",
            [$tenantId, $filialId]
        );
        $res = ['enviados' => 0, 'indisponiveis' => 0, 'removidos' => 0, 'erros' => []];
        $presentes = [];
        foreach ($rows as $p) {
            $id = (int) $p['id'];
            $presentes[$id] = true;
            $preco = (float) ($p['preco_normal'] ?? 0);
            $promo = isset($p['preco_promocional']) ? (float) $p['preco_promocional'] : 0.0;
            if (!empty($p['em_promocao']) && $promo > 0 && $promo < $preco) $preco = $promo;
            if ($preco <= 0) continue; // o GolPay não aceita item sem preço
            $visivel = !empty($p['ativo']) && (!$temExibir || $p['exibir_cardapio_online'] === null || !empty($p['exibir_cardapio_online']));
            $body = [
                'externalId' => self::externalId($id),
                'name' => mb_substr(trim((string) $p['nome']), 0, 150),
                'price' => round($preco, 2),
                'isAvailable' => $visivel,
                'section' => trim((string) ($p['categoria_nome'] ?? '')) ?: 'Outros',
            ];
            if (trim((string) ($p['descricao'] ?? '')) !== '') $body['description'] = mb_substr(trim((string) $p['descricao']), 0, 500);
            if ($img = self::urlAbsoluta($p['imagem'] ?? null)) $body['imageUrl'] = $img;
            try {
                $client->upsertProduct($body);
                $visivel ? $res['enviados']++ : $res['indisponiveis']++;
                $db->query(
                    "INSERT INTO golpay_menu_sync (tenant_id, filial_id, produto_id, external_id, synced_at) VALUES (?, ?, ?, ?, NOW())
                     ON CONFLICT (tenant_id, filial_id, produto_id) DO UPDATE SET synced_at = NOW()",
                    [$tenantId, $filialId, $id, $body['externalId']]
                );
            } catch (\Throwable $e) {
                if (count($res['erros']) < 5) $res['erros'][] = $p['nome'] . ': ' . $e->getMessage();
            }
        }
        // Produtos que foram enviados antes e não existem mais aqui: remove do GolPay.
        foreach ($db->fetchAll("SELECT produto_id, external_id FROM golpay_menu_sync WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId]) as $s) {
            if (isset($presentes[(int) $s['produto_id']])) continue;
            try { $client->removeProduct($s['external_id']); } catch (\Throwable $e) { /* já não existe lá */ }
            $db->query("DELETE FROM golpay_menu_sync WHERE tenant_id = ? AND filial_id = ? AND produto_id = ?", [$tenantId, $filialId, $s['produto_id']]);
            $res['removidos']++;
        }
        $resumo = sprintf('%d no ar, %d indisponíveis, %d removidos%s', $res['enviados'], $res['indisponiveis'], $res['removidos'], $res['erros'] ? ', ' . count($res['erros']) . ' com erro' : '');
        $db->query("UPDATE golpay_config SET menu_sync_at = NOW(), menu_sync_resumo = ? WHERE tenant_id = ? AND filial_id = ?", [$resumo, $tenantId, $filialId]);
        return $res;
    }
}
