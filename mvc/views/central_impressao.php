<?php
// Central de Impressão: janela que fica aberta no computador da impressora.
// Autenticada só pelo token da impressora (não depende de login), então sobrevive a trocas de sessão.
$db = \System\Database::getInstance();
$token = $_GET['token'] ?? '';
$impressora = \System\ImpressaoHelper::impressoraPorToken($db, $token);
$nomeImpressora = $impressora['nome'] ?? '';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Central de Impressão<?php echo $nomeImpressora ? ' - ' . htmlspecialchars($nomeImpressora) : ''; ?></title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<?php if ($impressora): ?>
    <link rel="manifest" href="manifest_central.php?token=<?php echo htmlspecialchars($token); ?>">
    <meta name="theme-color" content="#0e1118">
<?php endif; ?>
    <style>
        :root { --bg: #0e1118; --card: #171b26; --line: #262c3b; --text: #eef0f6; --muted: #8b93a7; --ok: #22c55e; --warn: #f59e0b; --bad: #ef4444; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: var(--bg); color: var(--text); font-family: 'Segoe UI', system-ui, sans-serif; display: flex; flex-direction: column; align-items: center; padding: 28px 16px; }
        .wrap { width: 100%; max-width: 640px; }
        h1 { margin: 0 0 4px; font-size: 1.25rem; font-weight: 800; letter-spacing: -.01em; }
        .sub { color: var(--muted); font-size: .9rem; margin-bottom: 22px; }
        .status { display: flex; align-items: center; gap: 16px; padding: 22px; border-radius: 20px; background: var(--card); border: 1px solid var(--line); }
        .dot { flex: none; width: 54px; height: 54px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; background: color-mix(in srgb, var(--ok) 18%, transparent); color: var(--ok); box-shadow: 0 0 0 6px color-mix(in srgb, var(--ok) 10%, transparent); }
        .dot.off { background: color-mix(in srgb, var(--warn) 18%, transparent); color: var(--warn); box-shadow: 0 0 0 6px color-mix(in srgb, var(--warn) 10%, transparent); }
        .dot.bad { background: color-mix(in srgb, var(--bad) 18%, transparent); color: var(--bad); box-shadow: 0 0 0 6px color-mix(in srgb, var(--bad) 10%, transparent); }
        .dot.busy i { animation: giro 1s linear infinite; }
        @keyframes giro { to { transform: rotate(360deg); } }
        .status strong { display: block; font-size: 1.1rem; }
        .status small { color: var(--muted); }
        .metricas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin: 14px 0; }
        .metrica { padding: 14px; border-radius: 16px; background: var(--card); border: 1px solid var(--line); text-align: center; }
        .metrica b { display: block; font-size: 1.5rem; }
        .metrica span { font-size: .75rem; color: var(--muted); }
        .card { padding: 16px 18px; border-radius: 18px; background: var(--card); border: 1px solid var(--line); margin-bottom: 14px; }
        .card h2 { margin: 0 0 10px; font-size: .95rem; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .05em; }
        .log { list-style: none; margin: 0; padding: 0; max-height: 260px; overflow-y: auto; }
        .log li { display: flex; align-items: center; gap: 10px; padding: 9px 0; border-bottom: 1px solid var(--line); font-size: .9rem; }
        .log li:last-child { border-bottom: 0; }
        .log .hora { color: var(--muted); font-variant-numeric: tabular-nums; }
        .log .ok { color: var(--ok); } .log .erro { color: var(--bad); }
        .vazio { color: var(--muted); font-size: .9rem; padding: 6px 0; }
        .acoes { display: flex; gap: 10px; flex-wrap: wrap; }
        button { font-family: inherit; cursor: pointer; border: 1px solid var(--line); background: #1f2433; color: var(--text); padding: 11px 16px; border-radius: 12px; font-weight: 600; font-size: .9rem; }
        button:hover { background: #262c3d; }
        button.on { background: color-mix(in srgb, var(--ok) 20%, #1f2433); border-color: var(--ok); }
        details { color: var(--muted); font-size: .88rem; line-height: 1.5; }
        details summary { cursor: pointer; color: var(--text); font-weight: 600; }
        code { display: block; margin: 8px 0; padding: 10px; border-radius: 10px; background: #0b0e15; color: #cbd5e1; word-break: break-all; font-size: .78rem; user-select: all; }
        .invalido { text-align: center; padding: 60px 20px; }
        .invalido i { font-size: 3rem; color: var(--bad); margin-bottom: 14px; }
        iframe#cupom { position: fixed; left: -9999px; top: 0; width: 400px; height: 600px; border: 0; }
    </style>
</head>
<body>
<?php if (!$impressora): ?>
    <div class="wrap invalido">
        <i class="fas fa-link-slash"></i>
        <h1>Link da impressora inválido</h1>
        <p class="sub">Este link foi desativado ou trocado. Abra Impressoras no sistema e copie o link novamente.</p>
    </div>
<?php else: ?>
    <div class="wrap">
        <h1><i class="fas fa-print"></i> <?php echo htmlspecialchars($nomeImpressora); ?></h1>
        <div class="sub">Central de Impressão &middot; deixe esta janela aberta neste computador</div>

        <div class="status">
            <div class="dot off busy" id="dot"><i class="fas fa-circle-notch"></i></div>
            <div>
                <strong id="statusTitulo">Conectando...</strong>
                <small id="statusSub">Procurando pedidos para imprimir</small>
            </div>
        </div>

        <div class="metricas">
            <div class="metrica"><b id="mImpressos">0</b><span>Impressos nesta sessão</span></div>
            <div class="metrica"><b id="mFila">0</b><span>Na fila agora</span></div>
            <div class="metrica"><b id="mUltimo">--:--</b><span>Último contato</span></div>
        </div>

        <div class="card">
            <h2>Últimas impressões</h2>
            <ul class="log" id="log"></ul>
            <div class="vazio" id="logVazio">Nada impresso ainda. Os pedidos aparecem aqui assim que chegarem.</div>
        </div>

        <div class="card">
            <div class="acoes">
                <button type="button" id="btnTeste"><i class="fas fa-vial"></i> Imprimir teste</button>
                <button type="button" id="btnSom" class="on"><i class="fas fa-volume-high"></i> Som: ligado</button>
                <button type="button" id="btnInstalar" style="display:none"><i class="fas fa-download"></i> Instalar como aplicativo</button>
            </div>
        </div>

        <div class="card">
            <details>
                <summary>Imprimir sem abrir a janela de confirmação</summary>
                <p>Crie um atalho do Chrome neste computador com este destino (troque o caminho se o Chrome estiver em outro lugar). A impressão usa a <b>impressora padrão do Windows</b>:</p>
                <code id="atalho"></code>
                <p>O parâmetro <b>--kiosk-printing</b> vale só para o perfil desta janela (<b>--user-data-dir</b>), então o resto do sistema, aberto no Chrome normal, não é afetado.</p>
            </details>
        </div>
    </div>
    <iframe id="cupom" title="cupom"></iframe>

    <script src="assets/js/cupom-pedido.js"></script>
    <script>
    (function () {
        const TOKEN = <?php echo json_encode($token); ?>;
        const URL_API = 'mvc/ajax/impressao.php';
        const $ = (id) => document.getElementById(id);
        const esc = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const dinheiro = (v) => 'R$ ' + Number(v || 0).toFixed(2).replace('.', ',');

        let impressos = 0, imprimindo = false, somLigado = true, ultimoOk = 0, audioCtx = null;
        const fila = [];

        $('atalho').textContent = '"C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe" --app="' + location.href + '" --kiosk-printing --user-data-dir="C:\\ChromeImpressao"';

        function definirStatus(tipo, titulo, sub) {
            const dot = $('dot');
            dot.className = 'dot' + ({ ok: '', off: ' off', bad: ' bad', busy: ' off busy' }[tipo] || ' off');
            dot.innerHTML = '<i class="fas ' + (tipo === 'ok' ? 'fa-check' : (tipo === 'bad' ? 'fa-plug-circle-xmark' : 'fa-circle-notch')) + '"></i>';
            $('statusTitulo').textContent = titulo;
            $('statusSub').textContent = sub;
        }

        function registrar(texto, ok) {
            $('logVazio').style.display = 'none';
            const li = document.createElement('li');
            const agora = new Date().toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
            li.innerHTML = '<span class="hora">' + agora + '</span><i class="fas ' + (ok ? 'fa-check ok' : 'fa-triangle-exclamation erro') + '"></i><span>' + esc(texto) + '</span>';
            $('log').prepend(li);
            while ($('log').children.length > 30) $('log').lastChild.remove();
        }

        function bip() {
            if (!somLigado) return;
            try {
                audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
                if (audioCtx.state === 'suspended') audioCtx.resume();
                const o = audioCtx.createOscillator(), g = audioCtx.createGain();
                o.type = 'sine'; o.frequency.value = 880; g.gain.value = 0.12;
                o.connect(g); g.connect(audioCtx.destination); o.start(); o.stop(audioCtx.currentTime + 0.18);
            } catch (e) {}
        }

        /* ---------- cupom ---------- */
        function cupomHtml(job) {
            const imp = job.payload.impressora || {};
            const ped = job.payload.pedido || {};
            const est = job.payload.estabelecimento || {};
            const cli = ped.cliente || {};
            const cozinha = imp.modelo === 'cozinha';
            const dataFmt = ped.data ? String(ped.data).split('-').reverse().join('/') : '';
            // mesmo layout do cupom da pipeline de pedidos (assets/js/cupom-pedido.js)
            return CupomPedido.html({
                est: { nome: est.nome, endereco: est.endereco, telefone: est.telefone },
                numero: ped.numero, data: dataFmt, hora: ped.hora,
                tipoTexto: (ped.mesa || '') + (ped.canal ? ' - ' + ped.canal : ''),
                cliente: cli.nome, telefone: cli.telefone, endereco: cli.endereco,
                atendente: cozinha ? '' : ped.atendente,
                rotuloVia: cozinha ? (imp.nome || '') : '',
                itens: (job.payload.itens || []).map(i => ({ qtd: i.qtd, nome: i.nome, unit: i.qtd ? (i.preco_total / i.qtd) : 0, tamanho: i.tamanho, com: i.com, sem: i.sem, obs: i.obs })),
                total: ped.total, observacao: ped.observacao,
                largura: imp.largura_mm === 58 ? 58 : 80, vias: Math.max(1, imp.vias || 1),
                semPrecos: cozinha, reimpressao: job.tipo === 'reimpressao'
            });
        }

        function imprimirHtml(html) {
            return new Promise((resolve, reject) => {
                const frame = $('cupom');
                const limite = setTimeout(() => resolve(), 9000);
                frame.onload = () => {
                    try {
                        const w = frame.contentWindow;
                        w.onafterprint = () => { clearTimeout(limite); setTimeout(resolve, 300); };
                        w.focus();
                        w.print();
                    } catch (e) { clearTimeout(limite); reject(e); }
                };
                frame.srcdoc = html;
            });
        }

        /* ---------- fila e servidor ---------- */
        async function confirmar(id, ok, msg) {
            const fd = new URLSearchParams({ action: 'estacao_confirmar', token: TOKEN, job_id: id, resultado: ok ? 'ok' : 'erro', mensagem: msg || '' });
            try { await fetch(URL_API, { method: 'POST', body: fd }); } catch (e) {}
        }

        async function processarFila() {
            if (imprimindo) return;
            imprimindo = true;
            while (fila.length) {
                const job = fila.shift();
                $('mFila').textContent = fila.length;
                const rotulo = '#' + (job.payload.pedido.numero || 'teste') + ' - ' + (job.payload.pedido.mesa || '') + (job.tipo === 'reimpressao' ? ' (reimpressão)' : '');
                try {
                    await imprimirHtml(cupomHtml(job));
                    impressos++; $('mImpressos').textContent = impressos;
                    registrar('Impresso ' + rotulo, true);
                    await confirmar(job.id, true);
                } catch (e) {
                    registrar('Falha ao imprimir ' + rotulo + ': ' + (e.message || e), false);
                    await confirmar(job.id, false, String(e.message || e));
                }
                await new Promise(r => setTimeout(r, 600));
            }
            imprimindo = false;
        }

        async function buscar() {
            try {
                const r = await fetch(URL_API + '?action=estacao_buscar&token=' + encodeURIComponent(TOKEN), { cache: 'no-store' });
                if (r.status === 403) { definirStatus('bad', 'Impressora desativada ou link trocado', 'Copie o link novamente no sistema (Impressoras).'); return; }
                const d = await r.json();
                if (!d.success) throw new Error(d.message || 'Erro');
                ultimoOk = Date.now();
                $('mUltimo').textContent = new Date().toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
                if (d.jobs && d.jobs.length) {
                    bip();
                    d.jobs.forEach(j => fila.push(j));
                    $('mFila').textContent = fila.length;
                    processarFila();
                }
                definirStatus('ok', 'Conectada e aguardando pedidos', imprimindo ? 'Imprimindo...' : 'Os pedidos serão impressos automaticamente');
            } catch (e) {
                if (Date.now() - ultimoOk > 10000) definirStatus('off', 'Sem conexão com o servidor', 'Tentando de novo...');
            }
        }

        $('btnTeste').addEventListener('click', () => {
            const job = { id: 0, tipo: 'teste', payload: {
                pedido: { numero: 0, mesa: 'TESTE LOCAL', canal: 'Teste', data: new Date().toISOString().slice(0, 10), hora: new Date().toTimeString().slice(0, 5), total: 0, cliente: {}, observacao: null },
                itens: [{ qtd: 1, nome: 'Impressão de teste', com: ['Se você leu isto, está funcionando'], sem: [], obs: null, preco_total: 0 }],
                estabelecimento: { nome: <?php echo json_encode($nomeImpressora); ?> }, impressora: { nome: <?php echo json_encode($nomeImpressora); ?>, largura_mm: 80, vias: 1, modelo: 'completo' } } };
            imprimirHtml(cupomHtml(job)).then(() => registrar('Teste enviado à impressora', true)).catch(e => registrar('Falha no teste: ' + e.message, false));
        });
        $('btnSom').addEventListener('click', function () {
            somLigado = !somLigado;
            this.classList.toggle('on', somLigado);
            this.innerHTML = '<i class="fas fa-volume-' + (somLigado ? 'high' : 'xmark') + '"></i> Som: ' + (somLigado ? 'ligado' : 'desligado');
            if (somLigado) bip();
        });

        /* Instalar como aplicativo: o atalho criado já abre esta impressora (o link com a chave fica dentro dele) */
        let promptInstalar = null;
        window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); promptInstalar = e; $('btnInstalar').style.display = ''; });
        $('btnInstalar').addEventListener('click', async () => {
            if (!promptInstalar) return;
            promptInstalar.prompt();
            await promptInstalar.userChoice;
            promptInstalar = null; $('btnInstalar').style.display = 'none';
        });
        window.addEventListener('appinstalled', () => registrar('Aplicativo instalado neste computador', true));
        if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});

        document.addEventListener('visibilitychange', () => { if (!document.hidden) buscar(); });
        if ('wakeLock' in navigator) {
            const manter = () => navigator.wakeLock.request('screen').catch(() => {});
            manter();
            document.addEventListener('visibilitychange', () => { if (!document.hidden) manter(); });
        }

        buscar();
        setInterval(buscar, 3000);
    })();
    </script>
<?php endif; ?>
</body>
</html>
