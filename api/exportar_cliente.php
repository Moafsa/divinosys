<?php
/**
 * Histórico completo de um cliente, com o que foi pedido e as formas de pagamento.
 *
 *   api/exportar_cliente.php?cliente=f-12|345&formato=pdf|csv[&data_inicio=AAAA-MM-DD&data_fim=AAAA-MM-DD&abertos=1]
 *
 *   pdf     = documento com a logo do estabelecimento (para enviar ao cliente)
 *   csv     = planilha (uma linha por item e uma lista de pagamentos), abre no Excel
 */
require_once __DIR__ . '/_contexto.php'; // login + $pdo, $tenantId e $filialId vindos da sessão
require_once __DIR__ . '/../system/HistoricoClienteService.php';

function falhar(int $http, string $msg): void
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

$ref = (string)($_GET['cliente'] ?? '');
$formato = ($_GET['formato'] ?? 'pdf') === 'csv' ? 'csv' : 'pdf';
$ini = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['data_inicio'] ?? '')) ? $_GET['data_inicio'] : null;
$fim = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['data_fim'] ?? '')) ? $_GET['data_fim'] : null;
$abertos = !empty($_GET['abertos']);

try {
    $db = \System\Database::getInstance();
    $h = (new \System\HistoricoClienteService($db, $tenantId, $filialId))->montar($ref, $ini, $fim, $abertos);
} catch (\Throwable $e) {
    error_log('api/exportar_cliente.php: ' . $e->getMessage());
    falhar(500, 'Não foi possível gerar o histórico.');
}
if ($h === null) {
    falhar(404, 'Cliente não encontrado neste estabelecimento.');
}

$din = fn($v) => number_format((float)$v, 2, ',', '.');
$dinCsv = fn($v) => number_format((float)$v, 2, ',', '');
$dat = fn($v) => $v ? date('d/m/Y', strtotime((string)$v)) : '';
$dth = fn($v) => $v ? date('d/m/Y H:i', strtotime((string)$v)) : '';
$cli = $h['cliente'];
$res = $h['resumo'];
$periodo = ($ini || $fim) ? (($ini ? $dat($ini) : 'início') . ' a ' . ($fim ? $dat($fim) : 'hoje')) : 'Todo o histórico';
if ($abertos) {
    $periodo .= ' (somente o que está em aberto)';
}
$arquivo = 'historico_' . trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $cli['nome']) ?: 'cliente')), '_') . '_' . date('Y-m-d');

if ($formato === 'csv') {
    $txt = function ($v): string {
        $v = trim((string)$v);
        return ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
    };
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $arquivo . '.csv"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $linha = fn(array $l) => fputcsv($out, $l, ';');

    $linha(['Cliente', $txt($cli['nome'])]);
    $linha(['Telefone', $txt($cli['telefone'])]);
    $linha(['Período', $periodo]);
    $linha(['Pedidos', $res['pedidos']]);
    $linha(['Total dos pedidos (R$)', $dinCsv($res['total'])]);
    $linha(['Descontos (R$)', $dinCsv($res['descontos'])]);
    $linha(['Pago (R$)', $dinCsv($res['pago'])]);
    $linha(['Em aberto (R$)', $dinCsv($res['em_aberto'])]);
    if ($h['excluidos_outro_nome'] > 0) {
        $linha(['Aviso', $h['excluidos_outro_nome'] . ' pedido(s) com o mesmo telefone, mas em nome de outra pessoa, não foram incluídos.']);
    }
    $linha([]);
    $linha(['ITENS PEDIDOS']);
    $linha(['Pedido', 'Data', 'Hora', 'Origem', 'Nome no pedido', 'Item', 'Tamanho', 'Qtd', 'Valor unitário (R$)', 'Valor do item (R$)', 'Adicionais', 'Retirar', 'Observação do item',
        'Total do pedido (R$)', 'Desconto (R$)', 'Formas de pagamento', 'Pago (R$)', 'Em aberto (R$)', 'Situação']);
    foreach ($h['pedidos'] as $p) {
        $formas = [];
        foreach ($p['pagamentos'] as $pg) {
            $formas[$pg['forma']] = ($formas[$pg['forma']] ?? 0) + $pg['valor'];
        }
        $textoFormas = implode(' + ', array_map(fn($f, $v) => $f . ' R$ ' . $din($v), array_keys($formas), $formas));
        if ($p['em_aberto'] > 0.01 && $p['fiado'] > 0) {
            $textoFormas = trim($textoFormas . ($textoFormas ? ' + ' : '') . 'Fiado (a receber)');
        }
        $itens = $p['itens'] ?: [null];
        foreach ($itens as $n => $i) {
            $primeira = $n === 0; // os valores do pedido saem só na 1ª linha, para a soma da planilha não duplicar
            $linha([
                $p['id'] ?? '', $dat($p['data']), $p['hora'], $txt($p['origem']), $txt($p['nome_no_pedido']),
                $i ? $txt($i['nome']) : '(sem itens registrados)', $i ? $txt($i['tamanho']) : '', $i['qtd'] ?? '', $i ? $dinCsv($i['unitario']) : '', $i ? $dinCsv($i['total']) : '',
                $i ? $txt(implode(', ', $i['com'])) : '', $i ? $txt(implode(', ', $i['sem'])) : '', $i ? $txt($i['obs']) : '',
                $primeira ? $dinCsv($p['total']) : '', $primeira ? $dinCsv($p['desconto']) : '', $primeira ? $txt($textoFormas) : '',
                $primeira ? $dinCsv($p['pago']) : '', $primeira ? $dinCsv($p['em_aberto']) : '', $primeira ? $p['situacao'] . ($p['dividido'] ? ' (conta dividida)' : '') : '',
            ]);
        }
    }
    $linha([]);
    $linha(['PAGAMENTOS']);
    $linha(['Pedido', 'Data do pagamento', 'Forma de pagamento', 'Valor (R$)', 'Tipo']);
    foreach ($h['pedidos'] as $p) {
        foreach ($p['pagamentos'] as $pg) {
            $linha([$p['id'] ?? '', $dth($pg['data']), $txt($pg['forma']), $dinCsv($pg['valor']), $pg['tipo']]);
        }
    }
    fclose($out);
    exit;
}

// ------------------------------------------------------------------ PDF com a logo do estabelecimento
require_once __DIR__ . '/../system/HistoricoClientePdf.php';
try {
    $filial = $db->fetch("SELECT * FROM filiais WHERE id = ? AND tenant_id = ?", [$filialId, $tenantId]) ?: [];
    $tenant = $db->fetch("SELECT nome, logo_url FROM tenants WHERE id = ?", [$tenantId]) ?: [];
    $logoUrl = trim((string)($filial['logo_url'] ?? '')) ?: trim((string)($tenant['logo_url'] ?? ''));
    $hosts = [
        (string)parse_url((string)getenv('MINIO_PUBLIC_URL'), PHP_URL_HOST),
        (string)parse_url((string)getenv('APP_URL'), PHP_URL_HOST),
        (string)parse_url((string)\System\Config::getInstance()->get('app.url'), PHP_URL_HOST),
    ];
    $empresa = [
        'nome' => (string)($filial['nome'] ?? $tenant['nome'] ?? 'Estabelecimento'),
        'endereco' => (string)($filial['endereco'] ?? ''),
        'telefone' => (string)($filial['telefone'] ?? ''),
        'logo' => \System\HistoricoClientePdf::carregarLogo($logoUrl, $hosts, dirname(__DIR__)),
        'cor' => \System\Tema::marca(),
    ];
    $pdf = (new \System\HistoricoClientePdf())->gerar($h, $empresa, $periodo);
} catch (\Throwable $e) {
    error_log('api/exportar_cliente.php (pdf): ' . $e->getMessage());
    falhar(500, 'Não foi possível gerar o PDF.');
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $arquivo . '.pdf"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo $pdf;
