<?php
/**
 * Cliente da Partner API v1 do GolPay (https://api.golpay.app/partner/v1).
 * A chave X-GolPay-Key é gerada pelo estabelecimento no painel GolPay e
 * guardada aqui criptografada (veja GolPayClient::encrypt).
 */
class GolPayClient
{
    private string $baseUrl;
    private string $apiKey;

    public function __construct(string $apiKey, string $baseUrl = 'https://api.golpay.app')
    {
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /** Carrega o cliente da config do tenant/filial atual, ou null. */
    public static function forTenant($db, $tenantId, $filialId): ?self
    {
        $row = $db->fetch("SELECT * FROM golpay_config WHERE tenant_id = ? AND filial_id = ? AND ativo = TRUE", [$tenantId, $filialId]);
        if (!$row) return null;
        $key = self::decrypt($row['api_key_enc']);
        return $key ? new self($key, $row['base_url']) : null;
    }

    private static function secretKey(): string
    {
        $k = getenv('GOLPAY_ENCRYPTION_KEY') ?: '';
        if (strlen($k) < 16) {
            throw new \Exception('GOLPAY_ENCRYPTION_KEY não configurada no servidor (mínimo 16 caracteres).');
        }
        return hash('sha256', $k, true);
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::secretKey(), OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(?string $blob): ?string
    {
        if (!$blob) return null;
        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) < 29) return null;
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::secretKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $pt === false ? null : $pt;
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init($this->baseUrl . '/partner/v1' . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-GolPay-Key: ' . $this->apiKey],
            CURLOPT_POSTFIELDS => $body !== null ? json_encode($body) : null,
        ]);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new \Exception('Falha ao falar com o GolPay: ' . $err);
        $json = json_decode($res, true) ?: [];
        if ($code >= 400) throw new \Exception($json['error'] ?? ('GolPay respondeu HTTP ' . $code));
        return $json;
    }

    public static function webUrl(): string { return rtrim(getenv('GOLPAY_WEB_URL') ?: 'https://golpay.app', '/'); }
    public static function apiUrl(): string { return rtrim(getenv('GOLPAY_API_URL') ?: 'https://api.golpay.app', '/'); }

    /** URL de retorno da conexão (precisa ser idêntica na autorização e na troca do código). */
    public static function callbackUrl(): string
    {
        $base = rtrim(getenv('APP_PUBLIC_URL') ?: '', '/');
        if (strpos($base, 'https://') !== 0) throw new \Exception('APP_PUBLIC_URL (https) não configurada no servidor.');
        return $base . '/mvc/ajax/golpay_callback.php';
    }

    /** Troca o código de uso único (servidor→servidor) pela chave de integração. */
    public static function exchangeCode(string $code): array
    {
        $ch = curl_init(self::apiUrl() . '/partner/connect/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['code' => $code, 'clientId' => 'divinosys', 'redirectUri' => self::callbackUrl()]),
        ]);
        $res = curl_exec($ch); $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $json = json_decode((string) $res, true) ?: [];
        if ($http >= 400 || empty($json['apiKey'])) throw new \Exception($json['error'] ?? 'Não foi possível concluir a conexão com o GolPay.');
        return $json;
    }

    public function disconnect(): array { return $this->request('POST', '/disconnect'); }

    /** Baixa manual (dinheiro/maquininha): devolve [httpCode, json] sem lançar exceção (precisa de needsOtp/needsRecharge). */
    public function settleManual(string $externalOrderId, array $payer): array
    {
        $ch = curl_init($this->baseUrl . '/partner/v1/charges/' . rawurlencode($externalOrderId) . '/settle-manual');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-GolPay-Key: ' . $this->apiKey],
            CURLOPT_POSTFIELDS => json_encode($payer),
        ]);
        $res = curl_exec($ch); $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [$http, json_decode((string) $res, true) ?: []];
    }

    public function me(): array { return $this->request('GET', '/me'); }

    public function createCharge(string $externalOrderId, float $amount, ?float $cashbackFraction = null): array
    {
        $body = ['externalOrderId' => $externalOrderId, 'amount' => round($amount, 2), 'source' => 'DIVINOSYS'];
        if ($cashbackFraction !== null) $body['cashbackPercent'] = round($cashbackFraction, 4);
        return $this->request('POST', '/charges', $body);
    }

    /**
     * Cashback ponderado dos pedidos (um pedido ou todos os abertos de uma mesa) pelas categorias
     * configuradas (fração 0-1), ou null se nenhuma categoria tem percentual próprio (usa o padrão do GolPay).
     * Como não se sabe quem consumiu o quê, o percentual é a média ponderada de todos os itens e vale para
     * qualquer valor parcial pago.
     */
    public function cashbackDosPedidos($db, $tenantId, $filialId, array $pedidoIds): ?float
    {
        $pedidoIds = array_values(array_filter(array_map('intval', $pedidoIds)));
        if (!$pedidoIds) return null;
        $marcas = implode(',', array_fill(0, count($pedidoIds), '?'));
        $rows = $db->fetchAll(
            "SELECT pr.categoria_id, SUM(pi.valor_total) AS total
               FROM pedido_itens pi
               LEFT JOIN produtos pr ON pr.id = pi.produto_id AND pr.tenant_id = pi.tenant_id AND pr.filial_id = pi.filial_id
              WHERE pi.pedido_id IN ($marcas) AND pi.tenant_id = ? AND pi.filial_id = ?
              GROUP BY pr.categoria_id",
            array_merge($pedidoIds, [$tenantId, $filialId])
        );
        $custom = [];
        foreach ($db->fetchAll("SELECT categoria_id, percentual FROM golpay_cashback_categoria WHERE tenant_id = ? AND filial_id = ?", [$tenantId, $filialId]) as $c) {
            $custom[(int) $c['categoria_id']] = (float) $c['percentual'];
        }
        $temCustom = false; $soma = 0.0; $base = 0.0; $padrao = null;
        foreach ($rows as $r) {
            $valor = (float) $r['total'];
            if ($valor <= 0) continue;
            $cat = $r['categoria_id'] !== null ? (int) $r['categoria_id'] : 0;
            if (isset($custom[$cat])) { $pct = $custom[$cat] / 100.0; $temCustom = true; }
            else {
                if ($padrao === null) $padrao = (float) ($this->me()['cashbackPercent'] ?? 0);
                $pct = $padrao;
            }
            $soma += $valor * $pct; $base += $valor;
        }
        return ($temCustom && $base > 0) ? $soma / $base : null;
    }

    public function cashbackDoPedido($db, $tenantId, $filialId, int $pedidoId): ?float
    {
        return $this->cashbackDosPedidos($db, $tenantId, $filialId, [$pedidoId]);
    }

    public function chargeStatus(string $externalOrderId): array
    {
        return $this->request('GET', '/charges/' . rawurlencode($externalOrderId) . '/status');
    }

    public function setWebhook(?string $url): array { return $this->request('PUT', '/webhook', ['url' => $url]); }

    public function upsertProduct(array $p): array { return $this->request('POST', '/products', $p); }
    public function updateStore(array $d): array { return $this->request('PUT', '/store', $d); }
    public function removeProduct(string $externalId): array { return $this->request('DELETE', '/products/' . rawurlencode($externalId)); }
}
