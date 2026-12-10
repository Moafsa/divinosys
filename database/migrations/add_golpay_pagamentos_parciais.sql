-- GolPay como forma de pagamento parcial (pedido ou mesa) e cashback sobre o valor pago. Idempotente.
-- Uma cobrança agora tem valor parcial, alvo (pedido OU mesa), modo e controle de lançamento do pagamento.
ALTER TABLE golpay_cobrancas ALTER COLUMN pedido_id DROP NOT NULL;
ALTER TABLE golpay_cobrancas ADD COLUMN IF NOT EXISTS mesa_id VARCHAR(20);
-- 'pix' = recebido pelo GolPay | 'cashback' = pago em dinheiro/maquininha, só dá cashback
ALTER TABLE golpay_cobrancas ADD COLUMN IF NOT EXISTS modo VARCHAR(10) NOT NULL DEFAULT 'pix';
-- fração 0-1 enviada ao GolPay
ALTER TABLE golpay_cobrancas ADD COLUMN IF NOT EXISTS cashback_percent NUMERIC(7,4);
ALTER TABLE golpay_cobrancas ADD COLUMN IF NOT EXISTS nome_cliente VARCHAR(120);
ALTER TABLE golpay_cobrancas ADD COLUMN IF NOT EXISTS telefone_cliente VARCHAR(30);
-- quando o pagamento foi lançado em pagamentos_pedido
ALTER TABLE golpay_cobrancas ADD COLUMN IF NOT EXISTS pagamento_registrado_em TIMESTAMP;
-- motivo, se pago no GolPay mas não conseguiu lançar
ALTER TABLE golpay_cobrancas ADD COLUMN IF NOT EXISTS erro_registro TEXT;
CREATE INDEX IF NOT EXISTS idx_golpay_cobrancas_mesa ON golpay_cobrancas (tenant_id, filial_id, mesa_id);
