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

## Cardápio no marketplace do GolPay e pagamento no cardápio online

### Cardápio → marketplace do GolPay (vitrine de delivery)
- O Divinosys é a fonte do cardápio. `GolPayMenu::sincronizar()` envia cada produto da filial (`POST /partner/v1/products`)
  com seção = categoria, preço (promocional vigente, se houver), foto (URL absoluta a partir de `APP_PUBLIC_URL`) e
  disponibilidade (inativo ou oculto no cardápio online vai como indisponível). Produtos excluídos são removidos.
- Atualização instantânea: um gatilho no banco enfileira qualquer gravação em `produtos` (cadastro, edição, estoque, IA,
  exclusão) e `Database::enviarMenuGolPay()` envia só o que mudou logo depois da resposta ao usuário. Também envia tudo ao
  conectar o GolPay e pelo botão **Enviar cardápio agora** (Configurações → GolPay).
- `cron_golpay_menu.php` é só uma rede de segurança opcional (reenvia o que falhou e o cardápio completo), ex.: de hora em hora.
- Migration: `database/migrations/add_golpay_menu_sync.sql`.
- O restaurante só aparece na vitrine do GolPay se tiver ao menos um item disponível.

### Pagamento pelo GolPay no cardápio online
- Se a filial está conectada ao GolPay, o checkout do cardápio online mostra **Pagar com GolPay** (PIX/FGOL com cashback).
- `pedidos_online.php` (`forma_pagamento = 'golpay'`) cria o pedido, gera a cobrança (`golpay_cobrancas`, cashback por
  categoria) e devolve o link `GOLPAY_WEB_URL/painel/pagar?token=…` e o QR. Se o GolPay recusar, o pedido é cancelado e o
  cliente escolhe outra forma de pagamento.
- O cliente paga no GolPay; o webhook (`webhook/golpay.php`) lança o pagamento no pedido, e a tela do cardápio, que
  consulta `check_payment_status`, confirma sozinha (`quitado` agora conta como pago).
