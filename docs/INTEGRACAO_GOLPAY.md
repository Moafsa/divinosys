# Integração GolPay

Permite receber no fechamento do pedido por PIX/FGOL (QR Code), com cashback automático ao cliente.

## Ativar
1. Rode as migrations `add_golpay_integration.sql` e `add_golpay_cashback_categoria.sql` (idempotentes).
2. Defina no ambiente `GOLPAY_ENCRYPTION_KEY` (32+ caracteres aleatórios; `openssl rand -hex 32`) e `APP_PUBLIC_URL` (https). Opcional: `GOLPAY_API_URL`.
3. No Divinosys: Configurações > GolPay > "Conectar com GolPay". O dono entra na conta GolPay e autoriza; o servidor troca um código de uso único pela chave (nunca passa pelo navegador). Variáveis opcionais: `GOLPAY_WEB_URL`, `GOLPAY_API_URL`.
4. Ao fechar um pedido aparece "Cobrar com GolPay". O pedido é finalizado sozinho (forma de pagamento `GolPay`) via webhook assinado (`/webhook/golpay.php`) ou consulta a cada 3 s.

## Segurança
- A chave fica criptografada (AES-256-GCM). O valor cobrado vem sempre do banco, nunca do navegador.
- O webhook valida HMAC-SHA256 + timestamp (5 min) e só aceita cobranças do próprio tenant/filial.
