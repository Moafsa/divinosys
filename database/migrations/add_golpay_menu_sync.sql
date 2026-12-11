-- Controle da sincronização do cardápio com o marketplace do GolPay:
-- guarda quais produtos já foram enviados, para remover do GolPay o que foi excluído aqui.
CREATE TABLE IF NOT EXISTS golpay_menu_sync (
    tenant_id   INTEGER NOT NULL,
    filial_id   INTEGER NOT NULL,
    produto_id  INTEGER NOT NULL,
    external_id VARCHAR(40) NOT NULL,
    synced_at   TIMESTAMP NOT NULL DEFAULT NOW(),
    PRIMARY KEY (tenant_id, filial_id, produto_id)
);
ALTER TABLE golpay_config ADD COLUMN IF NOT EXISTS menu_sync_at TIMESTAMP NULL;
ALTER TABLE golpay_config ADD COLUMN IF NOT EXISTS menu_sync_resumo VARCHAR(200) NULL;
