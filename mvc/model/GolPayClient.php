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

    public function me(): array { return $this->request('GET', '/me'); }

    public function createCharge(string $externalOrderId, float $amount): array
    {
        return $this->request('POST', '/charges', ['externalOrderId' => $externalOrderId, 'amount' => round($amount, 2), 'source' => 'DIVINOSYS']);
    }

    public function chargeStatus(string $externalOrderId): array
    {
        return $this->request('GET', '/charges/' . rawurlencode($externalOrderId) . '/status');
    }

    public function setWebhook(?string $url): array { return $this->request('PUT', '/webhook', ['url' => $url]); }

    public function upsertProduct(array $p): array { return $this->request('POST', '/products', $p); }
}
