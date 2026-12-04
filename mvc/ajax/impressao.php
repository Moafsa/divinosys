<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../system/Config.php';
require_once __DIR__ . '/../../system/Database.php';
require_once __DIR__ . '/../../system/Session.php';
require_once __DIR__ . '/../../system/ImpressaoHelper.php';

use System\ImpressaoHelper;

try {
    $db = \System\Database::getInstance();
    $action = $_POST['action'] ?? $_GET['action'] ?? '';
    ImpressaoHelper::garantirTabelas($db);

    // ===== Central de Impressão: autenticada só pelo token da impressora =====
    if ($action === 'estacao_buscar' || $action === 'estacao_confirmar') {
        $imp = ImpressaoHelper::impressoraPorToken($db, $_POST['token'] ?? $_GET['token'] ?? '');
        if (!$imp) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Impressora não encontrada ou desativada.']);
            return;
        }

        if ($action === 'estacao_buscar') {
            $db->query("UPDATE impressoras SET ultimo_contato = NOW() WHERE id = ?", [$imp['id']]);
            $jobs = ImpressaoHelper::reservarTrabalhos($db, (int)$imp['id'], 5);
            echo json_encode([
                'success' => true,
                'impressora' => [
                    'nome' => $imp['nome'],
                    'largura_mm' => (int)$imp['largura_mm'],
                    'vias' => (int)$imp['vias'],
                    'modelo' => $imp['modelo'],
                ],
                'jobs' => $jobs,
            ], JSON_UNESCAPED_UNICODE);
            return;
        }

        $jobId = (int)($_POST['job_id'] ?? 0);
        $ok = ($_POST['resultado'] ?? '') === 'ok';
        $msg = mb_substr((string)($_POST['mensagem'] ?? ''), 0, 300);
        if ($ok) {
            $db->query("UPDATE fila_impressao SET status = 'impresso', impresso_em = NOW(), erro = NULL WHERE id = ? AND impressora_id = ?", [$jobId, $imp['id']]);
        } else {
            // volta para a fila (tenta de novo até 5 vezes)
            $db->query("UPDATE fila_impressao SET status = 'pendente', erro = ?, bloqueado_ate = NULL WHERE id = ? AND impressora_id = ?", [$msg ?: 'Falha ao imprimir', $jobId, $imp['id']]);
        }
        echo json_encode(['success' => true]);
        return;
    }

    // ===== Administração: exige usuário logado =====
    $session = \System\Session::getInstance();
    $tenantId = $session->getTenantId();
    $filialId = $session->getFilialId();
    if (!$tenantId) {
        throw new Exception('Sessão expirada. Faça login novamente.');
    }
    if ($filialId === null) {
        $f = $db->fetch("SELECT id FROM filiais WHERE tenant_id = ? ORDER BY id LIMIT 1", [$tenantId]);
        $filialId = $f['id'] ?? null;
    }
    $tenantId = (int)$tenantId;
    $filialId = $filialId !== null ? (int)$filialId : null;

    $minha = function ($id) use ($db, $tenantId, $filialId) {
        $imp = $db->fetch("SELECT * FROM impressoras WHERE id = ? AND tenant_id = ? AND (filial_id = ? OR filial_id IS NULL)", [(int)$id, $tenantId, $filialId]);
        if (!$imp) {
            throw new Exception('Impressora não encontrada.');
        }
        return $imp;
    };

    switch ($action) {
        case 'listar':
            $rows = $db->fetchAll(
                "SELECT i.*, (i.ultimo_contato IS NOT NULL AND i.ultimo_contato > NOW() - INTERVAL '25 seconds') AS online,
                        (SELECT COUNT(*) FROM fila_impressao f WHERE f.impressora_id = i.id AND f.status IN ('pendente','imprimindo')) AS pendentes,
                        (SELECT COUNT(*) FROM fila_impressao f WHERE f.impressora_id = i.id AND f.status = 'erro') AS com_erro
                 FROM impressoras i WHERE i.tenant_id = ? AND (i.filial_id = ? OR i.filial_id IS NULL) ORDER BY i.id",
                [$tenantId, $filialId]
            );
            foreach ($rows as &$r) {
                $r['categorias'] = $r['categorias'] !== null ? json_decode($r['categorias'], true) : null;
                $r['tipos'] = $r['tipos'] !== null ? json_decode($r['tipos'], true) : null;
                $r['online'] = in_array($r['online'], [true, 't', '1', 1], true);
                $r['pendentes'] = (int)$r['pendentes'];
                $r['com_erro'] = (int)$r['com_erro'];
            }
            unset($r);
            $cats = $db->fetchAll(
                "SELECT DISTINCT nome FROM categorias WHERE tenant_id = ? AND (filial_id = ? OR filial_id IS NULL) AND COALESCE(ativo, true) = true ORDER BY nome",
                [$tenantId, $filialId]
            );
            echo json_encode(['success' => true, 'impressoras' => $rows, 'categorias' => array_column($cats, 'nome')], JSON_UNESCAPED_UNICODE);
            break;

        case 'salvar':
            $id = (int)($_POST['id'] ?? 0);
            $nome = trim((string)($_POST['nome'] ?? ''));
            if ($nome === '') {
                throw new Exception('Dê um nome para a impressora (ex.: Cozinha).');
            }
            $largura = (int)($_POST['largura_mm'] ?? 80);
            if (!in_array($largura, [58, 80], true)) {
                $largura = 80;
            }
            $vias = max(1, min(5, (int)($_POST['vias'] ?? 1)));
            $modelo = ($_POST['modelo'] ?? 'completo') === 'cozinha' ? 'cozinha' : 'completo';
            $ativa = !empty($_POST['ativa']) ? 'true' : 'false';

            $cats = json_decode($_POST['categorias'] ?? 'null', true);
            $cats = (is_array($cats) && $cats) ? array_values(array_unique(array_map('strval', $cats))) : null;
            $tipos = json_decode($_POST['tipos'] ?? 'null', true);
            $tipos = is_array($tipos) ? array_values(array_intersect(['mesa', 'delivery', 'retirada'], $tipos)) : null;
            if ($tipos !== null && (count($tipos) === 3)) {
                $tipos = null; // todos
            }
            if ($tipos !== null && count($tipos) === 0) {
                throw new Exception('Marque ao menos um tipo de pedido.');
            }
            $catsJson = $cats === null ? null : json_encode($cats, JSON_UNESCAPED_UNICODE);
            $tiposJson = $tipos === null ? null : json_encode($tipos);

            if ($id) {
                $minha($id);
                $db->query(
                    "UPDATE impressoras SET nome = ?, largura_mm = ?, vias = ?, modelo = ?, categorias = ?::jsonb, tipos = ?::jsonb, ativa = $ativa WHERE id = ?",
                    [$nome, $largura, $vias, $modelo, $catsJson, $tiposJson, $id]
                );
            } else {
                $novo = $db->fetch(
                    "INSERT INTO impressoras (tenant_id, filial_id, nome, token, largura_mm, vias, modelo, categorias, tipos, ativa)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, $ativa) RETURNING id",
                    [$tenantId, $filialId, $nome, ImpressaoHelper::gerarToken(), $largura, $vias, $modelo, $catsJson, $tiposJson]
                );
                $id = (int)$novo['id'];
            }
            echo json_encode(['success' => true, 'id' => $id, 'message' => 'Impressora salva']);
            break;

        case 'excluir':
            $minha($_POST['id'] ?? 0);
            $db->query("DELETE FROM impressoras WHERE id = ?", [(int)$_POST['id']]);
            echo json_encode(['success' => true, 'message' => 'Impressora excluída']);
            break;

        case 'novo_token':
            $minha($_POST['id'] ?? 0);
            $token = ImpressaoHelper::gerarToken();
            $db->query("UPDATE impressoras SET token = ?, ultimo_contato = NULL WHERE id = ?", [$token, (int)$_POST['id']]);
            echo json_encode(['success' => true, 'token' => $token]);
            break;

        case 'teste':
            $imp = $minha($_POST['id'] ?? 0);
            ImpressaoHelper::enfileirarTeste($db, $imp);
            echo json_encode(['success' => true, 'message' => 'Cupom de teste enviado para a fila']);
            break;

        case 'fila':
            $rows = $db->fetchAll(
                "SELECT f.id, f.pedido_id, f.tipo, f.status, f.tentativas, f.erro, f.created_at, f.impresso_em, i.nome AS impressora
                 FROM fila_impressao f JOIN impressoras i ON i.id = f.impressora_id
                 WHERE f.tenant_id = ? AND (f.filial_id = ? OR f.filial_id IS NULL)
                 ORDER BY f.id DESC LIMIT 40",
                [$tenantId, $filialId]
            );
            echo json_encode(['success' => true, 'fila' => $rows], JSON_UNESCAPED_UNICODE);
            break;

        case 'baixar_instalador':
            // Arquivo .bat que cria os atalhos desta Central (Área de Trabalho + inicialização do Windows)
            $imp = $minha($_GET['id'] ?? $_POST['id'] ?? 0);
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            $raiz = preg_replace('#mvc/ajax/impressao\.php$#', '', $_SERVER['SCRIPT_NAME'] ?? '/');
            $urlCentral = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $raiz . 'index.php?view=central_impressao&token=' . $imp['token'];
            $semAcento = @iconv('UTF-8', 'ASCII//TRANSLIT', $imp['nome']);
            $nomeSeguro = trim(preg_replace('/[^A-Za-z0-9 _-]/', '', $semAcento !== false ? $semAcento : '')) ?: 'Impressora';
            $argsExtra = '--kiosk-printing --disable-backgrounding-occluded-windows --disable-renderer-backgrounding --disable-background-timer-throttling --disable-features=CalculateNativeWinOcclusion';
            // Scripts gravados no computador da impressora (UTF-8, só ASCII). Ficam em %LocalAppData%\DivinoSysCentral\<id>\
            $psIniciar = <<<'PSEOF'
$ErrorActionPreference = 'SilentlyContinue'
# Antes de abrir a Central, deixa como padrao do Windows a impressora escolhida (o Chrome imprime direto na padrao)
$arq = Join-Path $PSScriptRoot 'impressora.txt'
if (Test-Path $arq) {
    $nome = (Get-Content -Raw -Encoding UTF8 $arq).Trim()
    if ($nome) {
        Set-ItemProperty -Path 'HKCU:\Software\Microsoft\Windows NT\CurrentVersion\Windows' -Name 'LegacyDefaultPrinterMode' -Value 1 -Type DWord
        $filtro = "Name='" + $nome.Replace('\', '\\').Replace("'", "\'") + "'"
        $p = Get-WmiObject -Class Win32_Printer -Filter $filtro
        if ($p) { [void]$p.SetDefaultPrinter() }
    }
}
$nav = $null
foreach ($c in @("$env:ProgramFiles\Google\Chrome\Application\chrome.exe", "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe", "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe", "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe", "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe")) {
    if (-not $nav -and (Test-Path $c)) { $nav = $c }
}
if (-not $nav) { exit 1 }
$argumentos = '--app="@@URL@@" @@ARGS@@ --user-data-dir="' + (Join-Path $env:LOCALAPPDATA 'DivinoSysCentral\@@ID@@') + '"'
Start-Process -FilePath $nav -ArgumentList $argumentos
PSEOF;

            $psTrocar = <<<'PSEOF'
$arq = Join-Path $PSScriptRoot 'impressora.txt'
Write-Host ''
Write-Host '  Impressora desta Central de Impressao'
Write-Host '  -------------------------------------'
$todas = @(Get-WmiObject -Class Win32_Printer)
$lista = @($todas | Select-Object -ExpandProperty Name | Sort-Object)
if ($lista.Count -eq 0) {
    Write-Host '  Nenhuma impressora instalada neste computador.'
    Write-Host '  Instale a impressora no Windows e abra este atalho de novo.'
    Read-Host '  Pressione Enter para sair'
    exit
}
$padrao = ($todas | Where-Object { $_.Default } | Select-Object -First 1).Name
$atual = ''
if (Test-Path $arq) { $atual = (Get-Content -Raw -Encoding UTF8 $arq).Trim() }
Write-Host ''
$marca0 = ''
if (-not $atual) { $marca0 = '   <- em uso' }
Write-Host ('  [0] Usar a impressora padrao do Windows' + $marca0)
for ($i = 0; $i -lt $lista.Count; $i++) {
    $marca = ''
    if ($lista[$i] -eq $atual) { $marca = '   <- em uso' }
    elseif ($lista[$i] -eq $padrao) { $marca = '   (padrao do Windows agora)' }
    Write-Host ('  [' + ($i + 1) + '] ' + $lista[$i] + $marca)
}
Write-Host ''
$r = (Read-Host '  Digite o numero da impressora (Enter = nao mudar)').Trim()
if ($r -eq '0') {
    if (Test-Path $arq) { Remove-Item $arq -Force }
    Write-Host '  Pronto! A Central vai usar a impressora padrao do Windows.'
}
elseif ($r -match '^\d+$' -and [int]$r -ge 1 -and [int]$r -le $lista.Count) {
    $nome = $lista[[int]$r - 1]
    [IO.File]::WriteAllText($arq, $nome, (New-Object System.Text.UTF8Encoding($true)))
    Set-ItemProperty -Path 'HKCU:\Software\Microsoft\Windows NT\CurrentVersion\Windows' -Name 'LegacyDefaultPrinterMode' -Value 1 -Type DWord
    $filtro = "Name='" + $nome.Replace('\', '\\').Replace("'", "\'") + "'"
    $p = Get-WmiObject -Class Win32_Printer -Filter $filtro
    if ($p) { [void]$p.SetDefaultPrinter() }
    Write-Host ('  Pronto! A Central vai imprimir em: ' + $nome)
}
elseif ($r -ne '') {
    Write-Host '  Opcao invalida. Nada foi alterado.'
}
else {
    Write-Host '  Nada foi alterado.'
}
Write-Host '  Se a Central ja estiver aberta, feche e abra de novo para valer.'
Start-Sleep -Seconds 3
PSEOF;

            $psInstalar = <<<'PSEOF'
#PS1START
$ErrorActionPreference = 'Stop'
$dir = Join-Path $env:LOCALAPPDATA 'DivinoSysCentral\@@ID@@'
New-Item -ItemType Directory -Force -Path $dir | Out-Null
$bom = New-Object System.Text.UTF8Encoding($true)
[IO.File]::WriteAllText((Join-Path $dir 'iniciar.ps1'), [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('@@INICIAR@@')), $bom)
[IO.File]::WriteAllText((Join-Path $dir 'trocar.ps1'), [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('@@TROCAR@@')), $bom)
$psExe = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
& $psExe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $dir 'trocar.ps1')
$ws = New-Object -ComObject WScript.Shell
$icone = $env:NAVEGADOR + ',0'
foreach ($pasta in @([Environment]::GetFolderPath('Desktop'), [Environment]::GetFolderPath('Startup'))) {
    $a = $ws.CreateShortcut((Join-Path $pasta 'Central de Impressao - @@NOME@@.lnk'))
    $a.TargetPath = $psExe
    $a.Arguments = '-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File "' + (Join-Path $dir 'iniciar.ps1') + '"'
    $a.WorkingDirectory = $dir
    $a.IconLocation = $icone
    $a.WindowStyle = 7
    $a.Description = 'Central de Impressao @@NOME@@'
    $a.Save()
}
$t = $ws.CreateShortcut((Join-Path ([Environment]::GetFolderPath('Desktop')) 'Trocar impressora - @@NOME@@.lnk'))
$t.TargetPath = $psExe
$t.Arguments = '-NoProfile -ExecutionPolicy Bypass -File "' + (Join-Path $dir 'trocar.ps1') + '"'
$t.WorkingDirectory = $dir
$t.IconLocation = $icone
$t.Description = 'Escolher a impressora da Central de Impressao @@NOME@@'
$t.Save()
PSEOF;

            $troca = ['@@URL@@' => $urlCentral, '@@ARGS@@' => $argsExtra, '@@ID@@' => (string)$imp['id'], '@@NOME@@' => $nomeSeguro];
            $b64Iniciar = base64_encode(strtr(str_replace("\r\n", "\n", $psIniciar), $troca));
            $b64Trocar = base64_encode(str_replace("\r\n", "\n", $psTrocar));
            $payload = strtr(str_replace("\r\n", "\n", $psInstalar), $troca + ['@@INICIAR@@' => $b64Iniciar, '@@TROCAR@@' => $b64Trocar]);

            // Parte .bat: acha o navegador e executa o script PowerShell que vem depois do marcador (#PS1START)
            $cmdPs = <<<'PSEOF'
powershell -NoProfile -ExecutionPolicy Bypass -Command "$t=[IO.File]::ReadAllText('%~f0'); $i=$t.IndexOf('#'+'PS1START'); Invoke-Expression $t.Substring($i)"
PSEOF;
            $bat = "@echo off\r\n"
                . "setlocal\r\n"
                . "title Central de Impressao - {$nomeSeguro}\r\n"
                . "echo.\r\n"
                . "echo  Instalando a Central de Impressao \"{$nomeSeguro}\"...\r\n"
                . "echo.\r\n"
                . "set \"NAVEGADOR=\"\r\n"
                . "for %%P in (\"%ProgramFiles%\\Google\\Chrome\\Application\\chrome.exe\" \"%ProgramFiles(x86)%\\Google\\Chrome\\Application\\chrome.exe\" \"%LocalAppData%\\Google\\Chrome\\Application\\chrome.exe\" \"%ProgramFiles%\\Microsoft\\Edge\\Application\\msedge.exe\" \"%ProgramFiles(x86)%\\Microsoft\\Edge\\Application\\msedge.exe\") do (\r\n"
                . "  if not defined NAVEGADOR if exist \"%%~P\" set \"NAVEGADOR=%%~P\"\r\n"
                . ")\r\n"
                . "if not defined NAVEGADOR (\r\n"
                . "  echo  Nao encontrei o Google Chrome nem o Microsoft Edge neste computador.\r\n"
                . "  echo  Instale o Chrome e rode este arquivo de novo.\r\n"
                . "  pause\r\n"
                . "  exit /b 1\r\n"
                . ")\r\n"
                . $cmdPs . "\r\n"
                . "if errorlevel 1 (\r\n"
                . "  echo.\r\n"
                . "  echo  Nao consegui concluir a instalacao.\r\n"
                . "  pause\r\n"
                . "  exit /b 1\r\n"
                . ")\r\n"
                . "echo.\r\n"
                . "echo  Pronto! Atalhos criados na Area de Trabalho e na inicializacao do Windows.\r\n"
                . "echo  A impressora escolhida e ativada sempre que a Central abre.\r\n"
                . "echo  Para trocar de impressora, use o atalho \"Trocar impressora - {$nomeSeguro}\" na Area de Trabalho.\r\n"
                . "echo  A Central vai abrir agora. Deixe a janela aberta.\r\n"
                . "powershell -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File \"%LocalAppData%\\DivinoSysCentral\\{$imp['id']}\\iniciar.ps1\"\r\n"
                . "timeout /t 8 >nul\r\n"
                . "exit /b 0\r\n"
                . str_replace("\n", "\r\n", $payload) . "\r\n";
            header_remove('Content-Type');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="Instalar Central de Impressao - ' . $nomeSeguro . '.bat"');
            echo $bat;
            return;

        case 'reimprimir':
            $job = $db->fetch("SELECT * FROM fila_impressao WHERE id = ? AND tenant_id = ?", [(int)($_POST['id'] ?? 0), $tenantId]);
            if (!$job) {
                throw new Exception('Trabalho não encontrado.');
            }
            $db->query(
                "INSERT INTO fila_impressao (tenant_id, filial_id, impressora_id, pedido_id, tipo, payload) VALUES (?, ?, ?, ?, 'reimpressao', ?::jsonb)",
                [$job['tenant_id'], $job['filial_id'], $job['impressora_id'], $job['pedido_id'], $job['payload']]
            );
            echo json_encode(['success' => true, 'message' => 'Reimpressão enviada']);
            break;

        case 'reimprimir_pedido':
            $n = ImpressaoHelper::enfileirarPedido($db, $tenantId, $filialId, (int)($_POST['pedido_id'] ?? 0), 'garcom', 'reimpressao');
            if ($n === 0) {
                throw new Exception('Nenhuma impressora ativa aceita este pedido.');
            }
            echo json_encode(['success' => true, 'message' => "Enviado para $n impressora(s)"]);
            break;

        default:
            throw new Exception('Ação inválida');
    }
} catch (\Throwable $e) {
    error_log('impressao.php - ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
