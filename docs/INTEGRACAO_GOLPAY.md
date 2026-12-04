# Integração GolPay

Permite receber no fechamento do pedido por PIX/FGOL (QR Code), com cashback automático ao cliente.

## Ativar
1. Rode a migration `database/migrations/add_golpay_integration.sql` (idempotente).
2. Defina no ambiente `GOLPAY_ENCRYPTION_KEY` (32+ caracteres aleatórios; `openssl rand -hex 32`) e `APP_PUBLIC_URL` (https). Opcional: `GOLPAY_API_URL`.
3. No GolPay (painel do parceiro) gere a chave de integração. No Divinosys: Configurações > GolPay > cole a chave > Conectar.
4. Ao fechar um pedido aparece "Cobrar com GolPay". O pedido é finalizado sozinho (forma de pagamento `GolPay`) via webhook assinado (`/webhook/golpay.php`) ou consulta a cada 3 s.

## Segurança
- A chave fica criptografada (AES-256-GCM). O valor cobrado vem sempre do banco, nunca do navegador.
- O webhook valida HMAC-SHA256 + timestamp (5 min) e só aceita cobranças do próprio tenant/filial.
