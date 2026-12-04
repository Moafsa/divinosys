-- Integração GolPay (PIX + FGOL com cashback automático). Idempotente.
CREATE TABLE IF NOT EXISTS golpay_config (
    id SERIAL PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    filial_id INTEGER NOT NULL,
    api_key_enc TEXT NOT NULL,            -- X-GolPay-Key criptografada (AES-256-GCM)
    webhook_secret_enc TEXT,              -- secret HMAC devolvido pelo GolPay
    base_url VARCHAR(255) NOT NULL DEFAULT 'https://api.golpay.app',
    establishment_name VARCHAR(255),
    ativo BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
    UNIQUE (tenant_id, filial_id)
);

CREATE TABLE IF NOT EXISTS golpay_cobrancas (
    id SERIAL PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    filial_id INTEGER NOT NULL,
    pedido_id INTEGER NOT NULL,
    external_order_id VARCHAR(80) NOT NULL UNIQUE,
    golpay_charge_id VARCHAR(80),
    valor NUMERIC(10,2) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'AWAITING_SCAN',
    paid_at TIMESTAMP,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_golpay_cobrancas_pedido ON golpay_cobrancas (tenant_id, filial_id, pedido_id);
