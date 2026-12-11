<?php
/**
 * REDE DE SEGURANÇA: reenvia o cardápio completo das filiais conectadas ao GolPay. O envio normal é instantâneo
 * (qualquer gravação em produtos avisa o GolPay no fim da requisição); isto só recupera falhas.
 * Opcional, ex. de hora em hora:  0 * * * * php /var/www/html/cron_golpay_menu.php
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/system/Config.php';
require_once __DIR__ . '/system/Database.php';
require_once __DIR__ . '/mvc/model/GolPayMenu.php';
$db = \System\Database::getInstance();
GolPayMenu::processarFila($db);
foreach ($db->fetchAll("SELECT tenant_id, filial_id FROM golpay_config WHERE ativo = TRUE") as $c) {
    try {
        $r = GolPayMenu::sincronizar($db, (int) $c['tenant_id'], (int) $c['filial_id']);
        echo date('c') . " t{$c['tenant_id']} f{$c['filial_id']}: {$r['enviados']} ok, {$r['indisponiveis']} indisp., {$r['removidos']} rem.\n";
    } catch (\Throwable $e) {
        echo date('c') . " t{$c['tenant_id']} f{$c['filial_id']}: ERRO " . $e->getMessage() . "\n";
    }
}
