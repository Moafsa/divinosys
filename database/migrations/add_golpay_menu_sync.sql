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

-- Fila de avisos: qualquer gravação em produtos (cadastro, edição, estoque, IA, exclusão) entra aqui
-- (só para filiais conectadas ao GolPay) e é enviada ao GolPay logo depois da requisição.
CREATE TABLE IF NOT EXISTS golpay_menu_fila (
    tenant_id  INTEGER NOT NULL,
    filial_id  INTEGER NOT NULL,
    produto_id INTEGER NOT NULL,
    -- op: U = inserido/alterado, D = excluído
    op         CHAR(1) NOT NULL,
    em         TIMESTAMP NOT NULL DEFAULT NOW(),
    PRIMARY KEY (tenant_id, filial_id, produto_id)
);

DO $$
BEGIN
    EXECUTE $f$ CREATE OR REPLACE FUNCTION golpay_menu_enfileira()
    RETURNS TRIGGER AS $b$
    DECLARE
        r RECORD;
        o CHAR(1);
    BEGIN
        IF TG_OP = 'DELETE' THEN r := OLD; o := 'D'; ELSE r := NEW; o := 'U'; END IF;
        IF r.tenant_id IS NOT NULL AND r.filial_id IS NOT NULL
           AND EXISTS (SELECT 1 FROM golpay_config c WHERE c.tenant_id = r.tenant_id AND c.filial_id = r.filial_id AND c.ativo) THEN
            INSERT INTO golpay_menu_fila (tenant_id, filial_id, produto_id, op, em) VALUES (r.tenant_id, r.filial_id, r.id, o, NOW())
            ON CONFLICT (tenant_id, filial_id, produto_id) DO UPDATE SET op = EXCLUDED.op, em = NOW();
        END IF;
        RETURN NULL;
    END;
    $b$ LANGUAGE plpgsql $f$;
END $$;

DROP TRIGGER IF EXISTS trg_golpay_menu_produtos ON produtos;
CREATE TRIGGER trg_golpay_menu_produtos AFTER INSERT OR UPDATE OR DELETE ON produtos
    FOR EACH ROW EXECUTE FUNCTION golpay_menu_enfileira();
