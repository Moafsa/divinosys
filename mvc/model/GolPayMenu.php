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

    private static function temExibir($db): bool
    {
        return (bool) $db->fetch("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'produtos' AND column_name = 'exibir_cardapio_online' LIMIT 1");
    }

    /** Informa ao GolPay a logo e o endereço do cardápio online da filial (a vitrine manda o cliente pedir aqui). */
    public static function enviarLoja($db, GolPayClient $client, int $tenantId, int $filialId): void
    {
        $f = $db->fetch("SELECT logo_url, dominio_cardapio_online FROM filiais WHERE id = ? AND tenant_id = ?", [$filialId, $tenantId]);
        $logo = self::urlAbsoluta($f['logo_url'] ?? null);
        if (!$logo) {
            $t = $db->fetch("SELECT logo_url FROM tenants WHERE id = ?", [$tenantId]);
            $logo = self::urlAbsoluta($t['logo_url'] ?? null);
        }
        $base = rtrim((string) getenv('APP_PUBLIC_URL'), '/');
        $dominio = trim((string) ($f['dominio_cardapio_online'] ?? ''));
        $menu = $dominio !== '' ? (preg_match('~^https?://~i', $dominio) ? $dominio : 'https://' . $dominio)
              : ($base !== '' ? $base . '/index.php?view=cardapio_online&tenant=' . $tenantId . '&filial=' . $filialId : null);
        $d = [];
        if ($logo) $d['logoUrl'] = $logo;
        if ($menu) $d['menuUrl'] = $menu;
        if ($d) $client->updateStore($d);
    }

    /** Posição de cada categoria no cardápio online (mesma regra dele: ordem definida pelo dono, depois Z–A). */
    private static function ordemSecoes($db, int $tenantId, int $filialId): array
    {
        static $cache = [];
        $k = $tenantId . ':' . $filialId;
        if (isset($cache[$k])) return $cache[$k];
        require_once __DIR__ . '/../../system/CategoriaHelper.php';
        $nomes = array_column($db->fetchAll(
            "SELECT DISTINCT nome FROM categorias WHERE tenant_id = ? AND (filial_id = ? OR filial_id IS NULL)",
            [$tenantId, $filialId]
        ), 'nome');
        $ordenados = \System\CategoriaHelper::ordenarNomes($nomes, \System\CategoriaHelper::ordensDoCardapio($db, $tenantId, $filialId));
        return $cache[$k] = array_flip($ordenados);
    }

    /** Monta o corpo do produto para o GolPay, ou null se não puder ser enviado (sem preço). */
    private static function montar(array $p, bool $temExibir): ?array
    {
        $preco = (float) ($p['preco_normal'] ?? 0);
        $promo = isset($p['preco_promocional']) ? (float) $p['preco_promocional'] : 0.0;
        if (!empty($p['em_promocao']) && $promo > 0 && $promo < $preco) $preco = $promo;
        if ($preco <= 0) return null; // o GolPay não aceita item sem preço
        $visivel = !empty($p['ativo']) && (!$temExibir || $p['exibir_cardapio_online'] === null || !empty($p['exibir_cardapio_online']));
        $body = [
            'externalId' => self::externalId((int) $p['id']),
            'name' => mb_substr(trim((string) $p['nome']), 0, 150),
            'price' => round($preco, 2),
            'isAvailable' => $visivel,
            'section' => trim((string) ($p['categoria_nome'] ?? '')) ?: 'Outros',
        ];
        if (trim((string) ($p['descricao'] ?? '')) !== '') $body['description'] = mb_substr(trim((string) $p['descricao']), 0, 500);
        if ($img = self::urlAbsoluta($p['imagem'] ?? null)) $body['imageUrl'] = $img;
        return $body;
    }

    /** Envia um produto e registra o controle. @return string 'ok'|'indisp'|'pulado' (lança exceção se o GolPay recusar) */
    private static function enviar($db, GolPayClient $client, int $tenantId, int $filialId, array $p, bool $temExibir): string
    {
        $body = self::montar($p, $temExibir);
        if (!$body) return 'pulado';
        try {
            $ordem = self::ordemSecoes($db, $tenantId, $filialId);
            $body['sectionOrder'] = $ordem[trim((string) ($p['categoria_nome'] ?? ''))] ?? 9999;
        } catch (\Throwable $e) { /* sem ordem: a vitrine usa ordem alfabética */ }
        $client->upsertProduct($body);
        $db->query(
            "INSERT INTO golpay_menu_sync (tenant_id, filial_id, produto_id, external_id, synced_at) VALUES (?, ?, ?, ?, NOW())
             ON CONFLICT (tenant_id, filial_id, produto_id) DO UPDATE SET synced_at = NOW()",
            [$tenantId, $filialId, (int) $p['id'], $body['externalId']]
        );
        return $body['isAvailable'] ? 'ok' : 'indisp';
    }

    /** @return array ['enviados'=>int,'indisponiveis'=>int,'removidos'=>int,'erros'=>string[]] */
    public static function sincronizar($db, int $tenantId, int $filialId, ?GolPayClient $client = null): array
    {
        $client = $client ?: GolPayClient::forTenant($db, $tenantId, $filialId);
        if (!$client) throw new \Exception('GolPay não configurado para esta filial');

        $temExibir = self::temExibir($db);
        try { self::enviarLoja($db, $client, $tenantId, $filialId); } catch (\Throwable $e) { error_log('GolPay loja: ' . $e->getMessage()); }
        $rows = $db->fetchAll(
            "SELECT p.*, c.nome AS categoria_nome FROM produtos p LEFT JOIN categorias c ON p.categoria_id = c.id
              WHERE p.tenant_id = ? AND p.filial_id = ? ORDER BY c.nome, p.nome",
            [$tenantId, $filialId]
        );
        $res = ['enviados' => 0, 'indisponiveis' => 0, 'removidos' => 0, 'erros' => []];
        $presentes = [];
        foreach ($rows as $p) {
            $presentes[(int) $p['id']] = true;
            try {
                $r = self::enviar($db, $client, $tenantId, $filialId, $p, $temExibir);
                if ($r === 'ok') $res['enviados']++; elseif ($r === 'indisp') $res['indisponiveis']++;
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

    /**
     * Envia só o que mudou (fila preenchida pelo gatilho do banco em qualquer gravação de produtos).
     * Roda no fim da requisição; o que falhar fica na fila para a próxima tentativa.
     * @return int quantidade de produtos processados
     */
    public static function processarFila($db): int
    {
        $fila = $db->fetchAll("SELECT tenant_id, filial_id, produto_id, op, em FROM golpay_menu_fila ORDER BY em LIMIT 300");
        if (!$fila) return 0;
        $porFilial = [];
        foreach ($fila as $f) $porFilial[$f['tenant_id'] . ':' . $f['filial_id']][] = $f;
        $temExibir = self::temExibir($db);
        $feitos = 0;
        foreach ($porFilial as $itens) {
            $t = (int) $itens[0]['tenant_id']; $fi = (int) $itens[0]['filial_id'];
            $client = GolPayClient::forTenant($db, $t, $fi);
            if (!$client) { // GolPay desconectado: nada a enviar, limpa a fila desta filial
                $db->query("DELETE FROM golpay_menu_fila WHERE tenant_id = ? AND filial_id = ?", [$t, $fi]);
                continue;
            }
            foreach ($itens as $it) {
                $id = (int) $it['produto_id'];
                try {
                    if ($it['op'] === 'D') {
                        try { $client->removeProduct(self::externalId($id)); } catch (\Throwable $e) { /* já não existe lá */ }
                        $db->query("DELETE FROM golpay_menu_sync WHERE tenant_id = ? AND filial_id = ? AND produto_id = ?", [$t, $fi, $id]);
                    } else {
                        $p = $db->fetch("SELECT p.*, c.nome AS categoria_nome FROM produtos p LEFT JOIN categorias c ON p.categoria_id = c.id WHERE p.id = ? AND p.tenant_id = ? AND p.filial_id = ?", [$id, $t, $fi]);
                        if ($p) self::enviar($db, $client, $t, $fi, $p, $temExibir);
                    }
                    // Só tira da fila se não houve nova alteração enquanto enviava.
                    $db->query("DELETE FROM golpay_menu_fila WHERE tenant_id = ? AND filial_id = ? AND produto_id = ? AND em = ?", [$t, $fi, $id, $it['em']]);
                    $feitos++;
                } catch (\Throwable $e) {
                    error_log("GolPay menu (produto $id): " . $e->getMessage()); // fica na fila; o cron de segurança reenvia
                }
            }
        }
        return $feitos;
    }
}
