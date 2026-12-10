-- Cashback GolPay por categoria de produto (percentual em %, ex.: 7.50). Idempotente.
CREATE TABLE IF NOT EXISTS golpay_cashback_categoria (
    id SERIAL PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    filial_id INTEGER NOT NULL,
    categoria_id INTEGER NOT NULL,
    percentual NUMERIC(5,2) NOT NULL CHECK (percentual >= 0 AND percentual <= 30),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
    UNIQUE (tenant_id, filial_id, categoria_id)
);
