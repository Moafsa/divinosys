-- IA da plataforma (OpenRouter): uma única configuração para todos os estabelecimentos.
-- A chave fica criptografada (AES-256-GCM) e só o superadmin a cadastra.
CREATE TABLE IF NOT EXISTS ia_config (
    id               SMALLINT PRIMARY KEY DEFAULT 1,
    api_key_enc      TEXT NULL,
    modelo_principal VARCHAR(120) NULL,
    modelo_fallback1 VARCHAR(120) NULL,
    modelo_fallback2 VARCHAR(120) NULL,
    atualizado_em    TIMESTAMP NOT NULL DEFAULT NOW(),
    CONSTRAINT ia_config_unica CHECK (id = 1)
);

-- Uso de IA por estabelecimento (base para cobrança no plano).
CREATE TABLE IF NOT EXISTS ia_uso (
    id                BIGSERIAL PRIMARY KEY,
    tenant_id         INTEGER NULL,
    modelo            VARCHAR(120) NOT NULL,
    tokens_entrada    INTEGER NOT NULL DEFAULT 0,
    tokens_saida      INTEGER NOT NULL DEFAULT 0,
    custo_usd         NUMERIC(12,6) NULL,
    em                TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_ia_uso_tenant_em ON ia_uso (tenant_id, em);
