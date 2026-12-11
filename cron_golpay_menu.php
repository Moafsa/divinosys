<?php
/**
 * Envia ao GolPay a fila do cardápio (produtos que mudaram). Roda em segundo plano, disparado sempre que um produto é
 * gravado ou o GolPay é conectado, e também de 5 em 5 minutos pelo cron como rede de segurança. Só um processo roda por vez.
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
set_time_limit(0);
require_once __DIR__ . '/system/Config.php';
require_once __DIR__ . '/system/Database.php';
require_once __DIR__ . '/mvc/model/GolPayMenu.php';
$feitos = GolPayMenu::rodarProcesso(\System\Database::getInstance());
if ($feitos > 0) echo date('c') . " GolPay cardápio: $feitos produto(s) processado(s)\n";
