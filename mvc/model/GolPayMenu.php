<?php
require_once __DIR__ . '/GolPayClient.php';

/**
 * Vitrine de delivery do GolPay = o cardápio online do Divinosys, sem ação manual.
 *
 * Regra (a mesma de cardapio_online.php): só aparece o que o cardápio online mostra, ou seja, filial com o cardápio
 * online ligado e produto ativo e com "exibir no cardápio online" marcado. O que deixa de aparecer lá (desativado,
 * oculto, excluído, cardápio desligado) é removido do GolPay. Seção = categoria; preço = promocional vigente, se houver.
 *
 * Como funciona: um gatilho do banco coloca em golpay_menu_fila todo produto gravado (só filiais conectadas ao GolPay)
 * e um processo em segundo plano (cron_golpay_menu.php) envia a fila sem fazer ninguém esperar. A API do GolPay aceita
 * 100 requisições por minuto, então o envio é cadenciado (LIMITE_POR_MINUTO) e retoma sozinho se o limite estourar.
 */
class GolPayMenu
{
    /** Margem abaixo das 100 requisições/minuto da API do GolPay. */
    const LIMITE_POR_MINUTO = 85;
    /** Chave do lock que garante um único processo enviando por vez. */
    const LOCK = 74200111;

    private static $janelaInicio = 0;
    private static $janelaContagem = 0;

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

    /** O cardápio online desta filial está ligado? (mesma condição de cardapio_online.php) */
    private static function cardapioLigado($db, int $tenantId, int $filialId): bool
    {
        return (bool) $db->fetch("SELECT 1 FROM filiais WHERE id = ? AND tenant_id = ? AND cardapio_online_ativo = true AND status = 'ativo'", [$filialId, $tenantId]);
    }

    /** Corpo do produto para o GolPay, ou null se ele não aparece no cardápio online (ou não tem preço). */
    private static function montar(array $p, bool $temExibir): ?array
    {
        $visivel = !empty($p['ativo']) && (!$temExibir || $p['exibir_cardapio_online'] === null || !empty($p['exibir_cardapio_online']));
        if (!$visivel) return null;
        $preco = (float) ($p['preco_normal'] ?? 0);
        $promo = isset($p['preco_promocional']) ? (float) $p['preco_promocional'] : 0.0;
        if (!empty($p['em_promocao']) && $promo > 0 && $promo < $preco) $preco = $promo;
        if ($preco <= 0) return null; // o GolPay não aceita item sem preço
        $body = [
            'externalId' => self::externalId((int) $p['id']),
            'name' => mb_substr(trim((string) $p['nome']), 0, 150),
            'price' => round($preco, 2),
            'isAvailable' => true,
            'section' => trim((string) ($p['categoria_nome'] ?? '')) ?: 'Outros',
        ];
        if (trim((string) ($p['descricao'] ?? '')) !== '') $body['description'] = mb_substr(trim((string) $p['descricao']), 0, 500);
        if ($img = self::urlAbsoluta($p['imagem'] ?? null)) $body['imageUrl'] = $img;
        return $body;
    }

    /** Conta a requisição e, no processo em segundo plano, espera a próxima janela de 1 minuto quando o limite é atingido. */
    private static function respeitarLimite(bool $esperar): void
    {
        $agora = time();
        if ($agora - self::$janelaInicio >= 60) { self::$janelaInicio = $agora; self::$janelaContagem = 0; }
        if (self::$janelaContagem >= self::LIMITE_POR_MINUTO) {
            if (!$esperar) throw new \Exception('Limite de requisições do GolPay atingido, o resto segue em segundo plano');
            sleep(max(1, 61 - ($agora - self::$janelaInicio)));
            self::$janelaInicio = time(); self::$janelaContagem = 0;
        }
        self::$janelaContagem++;
    }

    private static function limiteEstourado(\Throwable $e): bool { return (bool) preg_match('/rate limit|HTTP 429/i', $e->getMessage()); }

    /** Chama o GolPay uma vez (com cadência); se o GolPay disser que estourou o limite, espera 1 minuto e repete uma vez. */
    private static function chamar(callable $fn, bool $esperar)
    {
        self::respeitarLimite($esperar);
        try { return $fn(); }
        catch (\Throwable $e) {
            if (!$esperar || !self::limiteEstourado($e)) throw $e;
            sleep(61); self::$janelaInicio = time(); self::$janelaContagem = 1;
            return $fn();
        }
    }

    /** Sincroniza um produto: envia se aparece no cardápio online, senão remove do GolPay (se tinha sido enviado). */
    private static function enviar($db, GolPayClient $client, int $tenantId, int $filialId, array $p, bool $temExibir, bool $ligado, bool $esperar): string
    {
        $body = $ligado ? self::montar($p, $temExibir) : null;
        if (!$body) {
            self::remover($db, $client, $tenantId, $filialId, (int) $p['id'], $esperar);
            return 'removido';
        }
        try {
            $ordem = self::ordemSecoes($db, $tenantId, $filialId);
            $body['sectionOrder'] = $ordem[trim((string) ($p['categoria_nome'] ?? ''))] ?? 9999;
        } catch (\Throwable $e) { /* sem ordem: a vitrine usa ordem alfabética */ }
        self::chamar(function () use ($client, $body) { return $client->upsertProduct($body); }, $esperar);
        $db->query(
            "INSERT INTO golpay_menu_sync (tenant_id, filial_id, produto_id, external_id, synced_at) VALUES (?, ?, ?, ?, NOW())
             ON CONFLICT (tenant_id, filial_id, produto_id) DO UPDATE SET synced_at = NOW()",
            [$tenantId, $filialId, (int) $p['id'], $body['externalId']]
        );
        return 'ok';
    }

    /** Remove do GolPay só o que foi enviado antes (não gasta requisição com o que nunca esteve lá). */
    private static function remover($db, GolPayClient $client, int $tenantId, int $filialId, int $produtoId, bool $esperar): void
    {
        $s = $db->fetch("SELECT external_id FROM golpay_menu_sync WHERE tenant_id = ? AND filial_id = ? AND produto_id = ?", [$tenantId, $filialId, $produtoId]);
        if (!$s) return;
        try {
            self::chamar(function () use ($client, $s) { return $client->removeProduct($s['external_id']); }, $esperar);
        } catch (\Throwable $e) {
            if (self::limiteEstourado($e)) throw $e; // outros erros (ex.: já não existe lá) não impedem a limpeza
        }
        $db->query("DELETE FROM golpay_menu_sync WHERE tenant_id = ? AND filial_id = ? AND produto_id = ?", [$tenantId, $filialId, $produtoId]);
    }

    /** Coloca na fila todos os produtos da filial (e os já enviados que não existem mais): o envio segue em segundo plano. */
    public static function enfileirarTudo($db, int $tenantId, int $filialId): int
    {
        $db->query(
            "INSERT INTO golpay_menu_fila (tenant_id, filial_id, produto_id, op, em)
             SELECT tenant_id, filial_id, id, 'U', NOW() FROM produtos WHERE tenant_id = ? AND filial_id = ?
             ON CONFLICT (tenant_id, filial_id, produto_id) DO UPDATE SET op = 'U', em = NOW()",
            [$tenantId, $filialId]
        );
        $db->query(
            "INSERT INTO golpay_menu_fila (tenant_id, filial_id, produto_id, op, em)
             SELECT s.tenant_id, s.filial_id, s.produto_id, 'D', NOW() FROM golpay_menu_sync s
              WHERE s.tenant_id = ? AND s.filial_id = ? AND NOT EXISTS (SELECT 1 FROM produtos p WHERE p.id = s.produto_id AND p.tenant_id = s.tenant_id AND p.filial_id = s.filial_id)
             ON CONFLICT (tenant_id, filial_id, produto_id) DO UPDATE SET op = 'D', em = NOW()",
            [$tenantId, $filialId]
        );
        $r = $db->fetch("SELECT COUNT(*) AS n FROM golpay_menu_fila WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId]);
        return (int) $r['n'];
    }

    /** Dispara o envio em segundo plano (ninguém espera). Vários disparos seguidos são seguros: só um processo roda. */
    public static function dispararSegundoPlano(): void
    {
        try {
            $script = realpath(__DIR__ . '/../../cron_golpay_menu.php');
            if ($script && function_exists('exec')) @exec('nohup php ' . escapeshellarg($script) . ' > /dev/null 2>&1 &');
        } catch (\Throwable $e) { error_log('GolPay menu (segundo plano): ' . $e->getMessage()); }
    }

    /** Resumo mostrado em Configurações. */
    public static function resumo($db, int $tenantId, int $filialId): array
    {
        $enviados = (int) $db->fetch("SELECT COUNT(*) AS n FROM golpay_menu_sync WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId])['n'];
        $pendentes = (int) $db->fetch("SELECT COUNT(*) AS n FROM golpay_menu_fila WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId])['n'];
        $c = $db->fetch("SELECT menu_sync_at, menu_sync_resumo FROM golpay_config WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId]);
        return ['produtos' => $enviados, 'pendentes' => $pendentes, 'atualizado_em' => $c['menu_sync_at'] ?? null, 'aviso' => $c['menu_sync_resumo'] ?? null];
    }

    /**
     * Envia a fila. Com $esperar (processo em segundo plano) respeita o limite do GolPay esperando o que for preciso;
     * sem ele, para quando o limite chega. O que falhar fica na fila.
     * @return int produtos processados
     */
    public static function processarFila($db, bool $esperar = false): int
    {
        $feitos = 0;
        $avisos = [];
        $semProgresso = 0;
        do {
            $fila = $db->fetchAll("SELECT tenant_id, filial_id, produto_id, op, em FROM golpay_menu_fila ORDER BY em LIMIT 300");
            if (!$fila) break;
            $porFilial = [];
            foreach ($fila as $f) $porFilial[$f['tenant_id'] . ':' . $f['filial_id']][] = $f;
            $temExibir = self::temExibir($db);
            $progresso = 0;
            foreach ($porFilial as $itens) {
                $t = (int) $itens[0]['tenant_id']; $fi = (int) $itens[0]['filial_id'];
                $client = GolPayClient::forTenant($db, $t, $fi);
                if (!$client) { // GolPay desconectado: nada a enviar, limpa a fila desta filial
                    $db->query("DELETE FROM golpay_menu_fila WHERE tenant_id = ? AND filial_id = ?", [$t, $fi]);
                    continue;
                }
                $ligado = self::cardapioLigado($db, $t, $fi);
                // Logo e endereço do cardápio: uma vez por processo e filial (conta no limite de requisições).
                static $lojaEnviada = [];
                if ($ligado && empty($lojaEnviada["$t:$fi"])) {
                    try { self::chamar(function () use ($db, $client, $t, $fi) { self::enviarLoja($db, $client, $t, $fi); }, $esperar); $lojaEnviada["$t:$fi"] = true; }
                    catch (\Throwable $e) { error_log('GolPay loja: ' . $e->getMessage()); }
                }
                foreach ($itens as $it) {
                    $id = (int) $it['produto_id'];
                    try {
                        if ($it['op'] === 'D') {
                            self::remover($db, $client, $t, $fi, $id, $esperar);
                        } else {
                            $p = $db->fetch("SELECT p.*, c.nome AS categoria_nome FROM produtos p LEFT JOIN categorias c ON p.categoria_id = c.id WHERE p.id = ? AND p.tenant_id = ? AND p.filial_id = ?", [$id, $t, $fi]);
                            if ($p) self::enviar($db, $client, $t, $fi, $p, $temExibir, $ligado, $esperar);
                            else self::remover($db, $client, $t, $fi, $id, $esperar);
                        }
                        // Só tira da fila se não houve nova alteração enquanto enviava.
                        $db->query("DELETE FROM golpay_menu_fila WHERE tenant_id = ? AND filial_id = ? AND produto_id = ? AND em = ?", [$t, $fi, $id, $it['em']]);
                        $feitos++; $progresso++;
                    } catch (\Throwable $e) {
                        $avisos[$t . ':' . $fi] = $e->getMessage();
                        error_log("GolPay menu (produto $id): " . $e->getMessage()); // fica na fila e é tentado de novo
                        if (self::limiteEstourado($e)) break; // sem requisições agora; o processo em segundo plano retoma
                    }
                }
                $c = self::resumo($db, $t, $fi);
                $db->query(
                    "UPDATE golpay_config SET menu_sync_at = NOW(), menu_sync_resumo = ? WHERE tenant_id = ? AND filial_id = ?",
                    [isset($avisos[$t . ':' . $fi]) ? mb_substr($avisos[$t . ':' . $fi], 0, 190) : null, $t, $fi]
                );
            }
            if (!$esperar) break;
            if ($progresso > 0) { $semProgresso = 0; }
            else { sleep(30); if (++$semProgresso >= 10) break; } // evita laço infinito com erro permanente
        } while (true);
        return $feitos;
    }

    /** Processo em segundo plano: um só por vez (lock no banco), envia até esvaziar a fila. */
    public static function rodarProcesso($db): int
    {
        $lock = $db->fetch("SELECT pg_try_advisory_lock(" . self::LOCK . ") AS ok");
        if (empty($lock['ok']) || $lock['ok'] === 'f') return 0; // já existe outro enviando
        try { return self::processarFila($db, true); }
        finally { $db->query("SELECT pg_advisory_unlock(" . self::LOCK . ")"); }
    }
}
