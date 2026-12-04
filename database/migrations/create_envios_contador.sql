-- Create envios_contador table
-- Migration: create_envios_contador
-- Fix for: relation "envios_contador" does not exist
-- Used by mvc/cron/enviar_relatorio_contador.php to track which periods
-- have already been e-mailed to the accountant, avoiding duplicate sends.

CREATE TABLE IF NOT EXISTS envios_contador (
    id SERIAL PRIMARY KEY,
    tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    periodo VARCHAR(50) NOT NULL,
    email_destino VARCHAR(255) NOT NULL,
    qtd_notas INTEGER NOT NULL DEFAULT 0,
    valor_total DECIMAL(10,2) NOT NULL DEFAULT 0,
    enviado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, periodo)
);

CREATE INDEX IF NOT EXISTS idx_envios_contador_tenant ON envios_contador(tenant_id);
