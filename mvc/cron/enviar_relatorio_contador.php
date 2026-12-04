<?php
/**
 * Cron: envia relatório NFC-e para o contador.
 * Execução: diária. Ele mesmo decide se é hora de enviar (semanal/mensal).
 * Nunca envia duas vezes o mesmo período.
 *
 * Uso: php /var/www/html/mvc/cron/enviar_relatorio_contador.php
 */

date_default_timezone_set('America/Sao_Paulo');
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_time_limit(60); // máximo 60s para não travar o processo web

// Carregar dependências
$base = __DIR__ . '/../../';
require_once $base . 'vendor/autoload.php';
require_once $base . 'system/Config.php';
require_once $base . 'system/Database.php';

$conn = \System\Database::getInstance()->getConnection();

// Busca todos os tenants/filiais com e-mail de contador configurado
// Prioriza filiais quando a config está salva lá; fallback para tenants
$stmt = $conn->query(
    "SELECT COALESCE(f.tenant_id, t.id) AS id,
            COALESCE(f.asaas_fiscal_info, t.asaas_fiscal_info)->'sefaz'->>'contador_email'      AS contador_email,
            COALESCE(f.asaas_fiscal_info, t.asaas_fiscal_info)->'sefaz'->>'contador_frequencia' AS frequencia,
            COALESCE(f.asaas_fiscal_info, t.asaas_fiscal_info)->'sefaz'->>'smtp_host'           AS smtp_host,
            COALESCE(f.asaas_fiscal_info, t.asaas_fiscal_info)->'sefaz'->>'smtp_port'           AS smtp_port,
            COALESCE(f.asaas_fiscal_info, t.asaas_fiscal_info)->'sefaz'->>'smtp_user'           AS smtp_user,
            COALESCE(f.asaas_fiscal_info, t.asaas_fiscal_info)->'sefaz'->>'smtp_pass'           AS smtp_pass,
            COALESCE(f.asaas_fiscal_info, t.asaas_fiscal_info)->'sefaz'->>'smtp_from'           AS smtp_from,
            COALESCE(f.asaas_fiscal_info, t.asaas_fiscal_info)->'sefaz'->>'smtp_from_name'      AS smtp_from_name
     FROM tenants t
     LEFT JOIN filiais f ON f.tenant_id = t.id
       AND f.asaas_fiscal_info->'sefaz'->>'contador_email' IS NOT NULL
       AND f.asaas_fiscal_info->'sefaz'->>'contador_email' != ''
     WHERE (
       (f.asaas_fiscal_info->'sefaz'->>'contador_email' IS NOT NULL AND f.asaas_fiscal_info->'sefaz'->>'contador_email' != '')
       OR
       (t.asaas_fiscal_info->'sefaz'->>'contador_email' IS NOT NULL AND t.asaas_fiscal_info->'sefaz'->>'contador_email' != '')
     )"
);

$tenants = $stmt->fetchAll(\PDO::FETCH_ASSOC);

if (!$tenants) {
    echo "[INFO] Nenhum tenant com e-mail de contador configurado.\n";
    return; // não usa exit() para não matar o processo quando chamado via require
}

$hoje         = new DateTime('now', new DateTimeZone('America/Sao_Paulo'));
$diaSemana    = (int)$hoje->format('N'); // 1=segunda ... 7=domingo
$diaMes       = (int)$hoje->format('j');
$modoManual   = !empty($_GET['modo_manual']);
$tenantFilter = isset($_GET['tenant_id_override']) ? (int)$_GET['tenant_id_override'] : null;

// Período livre (usado pelo botão "Enviar para contador" na tela, com uma seleção
// de datas arbitrária). Quando presente, ignora a lógica de frequência semanal/mensal
// e a checagem de "já enviado", pois é um envio explícito pedido pelo usuário agora.
$dataInicioOverride = $_GET['data_inicio'] ?? null;
$dataFimOverride    = $_GET['data_fim']    ?? null;
$periodoLivre       = $dataInicioOverride && $dataFimOverride
    && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataInicioOverride)
    && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataFimOverride);

foreach ($tenants as $tenant) {
    if ($tenantFilter && (int)$tenant['id'] !== $tenantFilter) continue;
    $tenantId   = (int)$tenant['id'];
    $email      = trim($tenant['contador_email']);
    $frequencia = $tenant['frequencia'] ?? 'mensal';

    if ($periodoLivre) {
        $inicioDt = new DateTime($dataInicioOverride, new DateTimeZone('America/Sao_Paulo'));
        $fimDt    = new DateTime($dataFimOverride, new DateTimeZone('America/Sao_Paulo'));
        // Coluna periodo é VARCHAR(20): formato compacto "m<YYMMDD>_<YYMMDD>" (14 chars)
        $periodo  = 'm' . $inicioDt->format('ymd') . '_' . $fimDt->format('ymd');
        $labelPeriodo = $inicioDt->format('d/m/Y') . ' a ' . $fimDt->format('d/m/Y');
        $sqlWhere  = "data_emissao >= ? AND data_emissao <= ?";
        $sqlParams = [$inicioDt->format('Y-m-d 00:00:00'), $fimDt->format('Y-m-d 23:59:59')];
    } elseif ($frequencia === 'semanal') {
        if (!$modoManual && $diaSemana !== 1) continue; // só envia na segunda-feira
        // Período = semana anterior (segunda a domingo)
        $inicio = (clone $hoje)->modify('-7 days')->modify('Monday this week');
        $fim    = (clone $inicio)->modify('+6 days');
        $periodo = 'semana_' . $inicio->format('Y-W'); // ex: semana_2026-W32
        $labelPeriodo = 'Semana ' . $inicio->format('W/Y') .
                        ' (' . $inicio->format('d/m') . ' a ' . $fim->format('d/m/Y') . ')';
        $sqlWhere = "data_emissao >= ? AND data_emissao < ?";
        $sqlParams = [$inicio->format('Y-m-d 00:00:00'), $hoje->format('Y-m-d 00:00:00')];
    } else {
        // Mensal: cron normal = mês anterior (dia 1); modo manual = mês atual (para teste)
        if (!$modoManual && $diaMes !== 1) continue;
        $mesRef  = $modoManual ? $hoje : (clone $hoje)->modify('-1 month');
        $periodo = 'mes_' . $mesRef->format('Y-m'); // ex: mes_2026-08
        $labelPeriodo = $mesRef->format('F/Y'); // ex: agosto/2026
        $inicioMes = $mesRef->format('Y-m-01 00:00:00');
        // modo manual = até agora (mês corrente); cron normal = até início do mês atual
        $fimMes    = $modoManual ? $hoje->format('Y-m-d 23:59:59') : $hoje->format('Y-m-01 00:00:00');
        $sqlWhere  = "data_emissao >= ? AND data_emissao <= ?";
        $sqlParams = [$inicioMes, $fimMes];
    }

    // Verifica se já foi enviado este período (não se aplica a envios manuais de período livre)
    if (!$periodoLivre) {
        $chk = $conn->prepare(
            "SELECT id FROM envios_contador WHERE tenant_id = ? AND periodo = ?"
        );
        $chk->execute([$tenantId, $periodo]);
        if ($chk->fetch()) {
            echo "[INFO] Tenant {$tenantId}: período {$periodo} já enviado. Pulando.\n";
            continue;
        }
    }

    // Busca notas do período
    $stmtN = $conn->prepare(
        "SELECT numero_nota, serie_nota, pedido_id, documento_destinatario,
                valor_total, status, data_emissao, chave_acesso, xml_content
         FROM notas_fiscais
         WHERE tenant_id = ? AND {$sqlWhere}
         ORDER BY data_emissao ASC"
    );
    $stmtN->execute(array_merge([$tenantId], $sqlParams));
    $notas = $stmtN->fetchAll(\PDO::FETCH_ASSOC);

    if (!$notas) {
        echo "[INFO] Tenant {$tenantId}: sem notas no período {$periodo}. Pulando.\n";
        continue;
    }

    // Calcula totais
    $autorizadas = array_filter($notas, fn($n) => $n['status'] === 'issued');
    $canceladas  = array_filter($notas, fn($n) => $n['status'] === 'cancelled');
    $totalAuth   = array_sum(array_column(iterator_to_array($autorizadas), 'valor_total'));
    $totalCanc   = array_sum(array_column(iterator_to_array($canceladas),  'valor_total'));

    // Gera CSV
    $csvLines = ['"Nº Nota";"Série";"Pedido";"Doc. Destinatário";"Valor (R$)";"Status";"Data Emissão";"Chave de Acesso"'];
    foreach ($notas as $n) {
        $statusLabel = $n['status'] === 'issued' ? 'Autorizada' : ($n['status'] === 'cancelled' ? 'Cancelada' : $n['status']);
        $valor = number_format((float)$n['valor_total'], 2, ',', '.');
        $data  = $n['data_emissao'] ? date('d/m/Y H:i', strtotime($n['data_emissao'])) : '';
        $csvLines[] = implode(';', array_map(
            fn($v) => '"' . str_replace('"', '""', (string)$v) . '"',
            [$n['numero_nota']??'', $n['serie_nota']??'1', $n['pedido_id']??'',
             $n['documento_destinatario']??'', $valor, $statusLabel, $data, $n['chave_acesso']??'']
        ));
    }
    $csvContent = "\xEF\xBB\xBF" . implode("\r\n", $csvLines);

    // Gera ZIP com XMLs
    $tmpZip = tempnam(sys_get_temp_dir(), 'nfce_') . '.zip';
    $zip = new ZipArchive();
    $zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($notas as $n) {
        if (empty($n['xml_content'])) continue;
        $num   = str_pad($n['numero_nota'] ?? '0', 9, '0', STR_PAD_LEFT);
        $serie = str_pad($n['serie_nota'] ?? '1', 3, '0', STR_PAD_LEFT);
        $zip->addFromString("nfce_serie{$serie}_num{$num}_{$n['chave_acesso']}.xml", $n['xml_content']);
    }
    $zip->close();

    // Busca info da empresa
    $stmtEmp = $conn->prepare(
        "SELECT razao_social, nome_fantasia, cnpj
         FROM informacoes_fiscais WHERE tenant_id = ? AND active = true
         ORDER BY created_at DESC LIMIT 1"
    );
    $stmtEmp->execute([$tenantId]);
    $empresa = $stmtEmp->fetch(\PDO::FETCH_ASSOC) ?? [];
    $nomeEmpresa = $empresa['nome_fantasia'] ?? $empresa['razao_social'] ?? "Tenant {$tenantId}";
    $cnpjEmpresa = $empresa['cnpj'] ?? '';

    // Monta e-mail HTML
    $dataEnvio = $hoje->format('d/m/Y H:i');
    $html = gerarHtmlEmail($nomeEmpresa, $cnpjEmpresa, $labelPeriodo, $autorizadas, $canceladas, $totalAuth, $totalCanc, $dataEnvio);

    // Envia via PHPMailer
    $smtpHost     = $tenant['smtp_host']      ?? getenv('MAIL_HOST');
    $smtpPort     = (int)($tenant['smtp_port'] ?? getenv('MAIL_PORT') ?? 587);
    $smtpUser     = $tenant['smtp_user']      ?? getenv('MAIL_USERNAME');
    $smtpPass     = $tenant['smtp_pass']      ?? getenv('MAIL_PASSWORD');
    $smtpFrom     = $tenant['smtp_from']      ?? getenv('MAIL_FROM_ADDRESS');
    $smtpFromName = $tenant['smtp_from_name'] ?? getenv('MAIL_FROM_NAME') ?? $nomeEmpresa;
    $nomeArqZip   = "nfce_xmls_{$periodo}_" . date('Ymd') . '.zip';
    $nomeArqCsv   = "relatorio_nfce_{$periodo}_" . date('Ymd') . '.csv';

    try {
        if (empty($smtpHost)) {
            throw new \Exception("Servidor SMTP não configurado. Preencha o campo 'Servidor SMTP' nas configurações.");
        }

        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host        = $smtpHost;
        $mail->Port        = $smtpPort;
        $mail->SMTPAuth    = !empty($smtpUser);
        $mail->Username    = $smtpUser;
        $mail->Password    = $smtpPass;
        $mail->SMTPSecure  = $smtpPort == 465 ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Timeout     = 15; // 15s para não travar a requisição
        $mail->CharSet     = 'UTF-8';
        $mail->setFrom($smtpFrom, $smtpFromName);
        $mail->addAddress($email);
        $mail->Subject  = "NFC-e {$labelPeriodo} – {$nomeEmpresa}";
        $mail->isHTML(true);
        $mail->Body     = $html;
        $mail->AltBody  = "Olá! Segue em anexo o relatório de NFC-e do período {$labelPeriodo} de {$nomeEmpresa}.";
        $mail->addStringAttachment($csvContent, $nomeArqCsv, PHPMailer\PHPMailer\PHPMailer::ENCODING_BASE64, 'text/csv');
        $mail->addAttachment($tmpZip, $nomeArqZip);
        $mail->send();

        // Registra envio (ON CONFLICT: um mesmo período livre pode ser reenviado manualmente)
        $ins = $conn->prepare(
            "INSERT INTO envios_contador (tenant_id, periodo, email_destino, qtd_notas, valor_total)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (tenant_id, periodo) DO UPDATE SET
                email_destino = EXCLUDED.email_destino,
                qtd_notas     = EXCLUDED.qtd_notas,
                valor_total   = EXCLUDED.valor_total,
                enviado_em    = CURRENT_TIMESTAMP"
        );
        $ins->execute([$tenantId, $periodo, $email, count($notas), $totalAuth]);

        echo "[OK] Tenant {$tenantId}: relatório {$periodo} enviado para {$email}.\n";

    } catch (\Exception $e) {
        echo "[ERRO] Tenant {$tenantId}: falha ao enviar e-mail – " . $e->getMessage() . "\n";
    } finally {
        @unlink($tmpZip);
    }
}

echo "[DONE] " . date('Y-m-d H:i:s') . "\n";

// ─── Template HTML ────────────────────────────────────────────────────────────

function gerarHtmlEmail($nomeEmpresa, $cnpj, $labelPeriodo, $autorizadas, $canceladas, $totalAuth, $totalCanc, $dataEnvio): string {
    $qtdAuth = count($autorizadas);
    $qtdCanc = count($canceladas);
    $fmtR = fn(float $v) => 'R$ ' . number_format($v, 2, ',', '.');

    $linhasAuth = '';
    foreach ($autorizadas as $n) {
        $valor = $fmtR((float)$n['valor_total']);
        $data  = $n['data_emissao'] ? date('d/m/Y H:i', strtotime($n['data_emissao'])) : '–';
        $dest  = $n['documento_destinatario'] ? '<br><small style="color:#888">' . htmlspecialchars($n['documento_destinatario']) . '</small>' : '';
        $linhasAuth .= "<tr>
            <td style='padding:6px 10px;border-bottom:1px solid #f0f0f0'><strong>{$n['numero_nota']}</strong>{$dest}</td>
            <td style='padding:6px 10px;border-bottom:1px solid #f0f0f0;color:#555'>{$data}</td>
            <td style='padding:6px 10px;border-bottom:1px solid #f0f0f0;text-align:right;color:#166534;font-weight:600'>{$valor}</td>
        </tr>";
    }

    $secCanceladas = '';
    if ($qtdCanc > 0) {
        $linhasCanc = '';
        foreach ($canceladas as $n) {
            $data = $n['data_emissao'] ? date('d/m/Y H:i', strtotime($n['data_emissao'])) : '–';
            $fmtV = $fmtR((float)$n['valor_total']);
            $linhasCanc .= "<tr>
                <td style='padding:6px 10px;border-bottom:1px solid #f0f0f0;color:#aaa'>{$n['numero_nota']}</td>
                <td style='padding:6px 10px;border-bottom:1px solid #f0f0f0;color:#aaa'>{$data}</td>
                <td style='padding:6px 10px;border-bottom:1px solid #f0f0f0;text-align:right;color:#dc2626;text-decoration:line-through'>{$fmtV}</td>
            </tr>";
        }
        $secCanceladas = "
        <h3 style='color:#dc2626;font-size:14px;margin:24px 0 8px'>Notas Canceladas ({$qtdCanc})</h3>
        <table width='100%' cellpadding='0' cellspacing='0' style='border-collapse:collapse;font-size:13px'>
            <thead><tr style='background:#fef2f2'>
                <th style='padding:8px 10px;text-align:left;color:#991b1b'>Nº Nota</th>
                <th style='padding:8px 10px;text-align:left;color:#991b1b'>Data</th>
                <th style='padding:8px 10px;text-align:right;color:#991b1b'>Valor</th>
            </tr></thead>
            <tbody>{$linhasCanc}</tbody>
        </table>";
    }

    return <<<HTML
<!DOCTYPE html>
<html lang="pt-BR">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f5;padding:32px 16px">
  <tr><td align="center">
    <table width="600" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.08)">

      <!-- Cabeçalho -->
      <tr><td style="background:linear-gradient(135deg,#15803d 0%,#166534 100%);padding:32px 40px;color:#fff">
        <div style="font-size:13px;opacity:.8;margin-bottom:4px;text-transform:uppercase;letter-spacing:1px">Relatório Fiscal</div>
        <div style="font-size:24px;font-weight:700;margin-bottom:6px">{$nomeEmpresa}</div>
        <div style="font-size:13px;opacity:.85">CNPJ: {$cnpj}</div>
        <div style="margin-top:16px;background:rgba(255,255,255,.15);border-radius:8px;padding:10px 16px;display:inline-block;font-size:15px;font-weight:600">
          📄 NFC-e • {$labelPeriodo}
        </div>
      </td></tr>

      <!-- Resumo -->
      <tr><td style="padding:32px 40px">
        <table width="100%" cellpadding="0" cellspacing="0">
          <tr>
            <td width="48%" style="background:#f0fdf4;border-radius:10px;padding:20px;text-align:center">
              <div style="font-size:32px;font-weight:700;color:#15803d">{$qtdAuth}</div>
              <div style="font-size:12px;color:#166534;text-transform:uppercase;letter-spacing:.5px">Autorizadas</div>
              <div style="font-size:18px;font-weight:600;color:#15803d;margin-top:4px">{$fmtR($totalAuth)}</div>
            </td>
            <td width="4%"></td>
            <td width="48%" style="background:#fef2f2;border-radius:10px;padding:20px;text-align:center">
              <div style="font-size:32px;font-weight:700;color:#dc2626">{$qtdCanc}</div>
              <div style="font-size:12px;color:#991b1b;text-transform:uppercase;letter-spacing:.5px">Canceladas</div>
              <div style="font-size:18px;font-weight:600;color:#dc2626;margin-top:4px">{$fmtR($totalCanc)}</div>
            </td>
          </tr>
        </table>

        <!-- Tabela autorizadas -->
        <h3 style="color:#15803d;font-size:14px;margin:28px 0 8px">Notas Autorizadas</h3>
        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13px">
          <thead><tr style="background:#f0fdf4">
            <th style="padding:8px 10px;text-align:left;color:#166534">Nº Nota</th>
            <th style="padding:8px 10px;text-align:left;color:#166534">Data</th>
            <th style="padding:8px 10px;text-align:right;color:#166534">Valor</th>
          </tr></thead>
          <tbody>{$linhasAuth}</tbody>
        </table>

        {$secCanceladas}

        <!-- Anexos -->
        <div style="margin-top:28px;background:#f8fafc;border-radius:10px;padding:20px;border:1px solid #e2e8f0">
          <div style="font-weight:700;color:#334155;margin-bottom:10px">📎 Arquivos em Anexo</div>
          <div style="display:flex;gap:12px;flex-wrap:wrap">
            <div style="background:#fff;border:1px solid #d1fae5;border-radius:8px;padding:10px 16px;font-size:13px">
              🗜️ <strong>XMLs NFC-e</strong><br><span style="color:#666;font-size:11px">Arquivo ZIP com todos os XMLs autorizados</span>
            </div>
            <div style="background:#fff;border:1px solid #dbeafe;border-radius:8px;padding:10px 16px;font-size:13px">
              📊 <strong>Relatório CSV</strong><br><span style="color:#666;font-size:11px">Planilha com todas as notas do período</span>
            </div>
          </div>
        </div>
      </td></tr>

      <!-- Rodapé -->
      <tr><td style="background:#f8fafc;padding:20px 40px;text-align:center;border-top:1px solid #f0f0f0">
        <div style="font-size:12px;color:#94a3b8">Enviado automaticamente pelo sistema Divinosys em {$dataEnvio}</div>
        <div style="font-size:11px;color:#cbd5e1;margin-top:4px">Este é um e-mail automático, não responda a esta mensagem.</div>
      </td></tr>

    </table>
  </td></tr>
</table>
</body>
</html>
HTML;
}
