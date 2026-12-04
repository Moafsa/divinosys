<?php
// Instalador do Divino Delivery inteiro no computador (Windows): cria o atalho "Divino Delivery" na Área de Trabalho.
// Abre o sistema numa janela própria (como aplicativo), no mesmo perfil do navegador: o login e o modo sem internet continuam valendo.
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$raiz = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\') . '/';
$host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
$url = ($https ? 'https' : 'http') . '://' . $host . $raiz . 'index.php?view=dashboard';

$ps = "\$ws = New-Object -ComObject WScript.Shell\r\n"
    . "\$nav = \$env:NAVEGADOR\r\n"
    . "\$atalho = \$ws.CreateShortcut((Join-Path ([Environment]::GetFolderPath('Desktop')) 'Divino Delivery.lnk'))\r\n"
    . "\$atalho.TargetPath = \$nav\r\n"
    . "\$atalho.Arguments = '--app=\"{$url}\"'\r\n"
    . "\$atalho.WorkingDirectory = Split-Path \$nav\r\n"
    . "\$atalho.Description = 'Divino Delivery'\r\n"
    . "\$atalho.Save()\r\n";
$psB64 = base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8'));
$bat = "@echo off\r\n"
    . "setlocal\r\n"
    . "title Instalar Divino Delivery\r\n"
    . "echo.\r\n"
    . "echo  Instalando o Divino Delivery neste computador...\r\n"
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
    . "powershell -NoProfile -ExecutionPolicy Bypass -EncodedCommand {$psB64}\r\n"
    . "if errorlevel 1 (\r\n"
    . "  echo  Nao consegui criar o atalho.\r\n"
    . "  pause\r\n"
    . "  exit /b 1\r\n"
    . ")\r\n"
    . "echo  Pronto! O atalho \"Divino Delivery\" foi criado na Area de Trabalho.\r\n"
    . "echo  Entre no sistema uma vez com internet: a partir dai o Novo Pedido tambem abre sem internet.\r\n"
    . "start \"\" \"%NAVEGADOR%\" --app=\"{$url}\"\r\n"
    . "timeout /t 8 >nul\r\n";
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="Instalar Divino Delivery.bat"');
header('Cache-Control: no-store');
echo $bat;
