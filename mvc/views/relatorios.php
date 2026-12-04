<?php
// Relatórios: a tela só monta a estrutura; os números vêm de mvc/ajax/relatorios.php (um endpoint por relatório).
$session = \System\Session::getInstance();
$tenant = $session->getTenant();
$filial = $session->getFilial();
if (!$tenant || !$filial) {
    header('Location: index.php?view=login');
    exit;
}

$hoje = date('Y-m-d');
$dataInicio = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['data_inicio'] ?? '')) ? $_GET['data_inicio'] : date('Y-m-01');
$dataFim = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['data_fim'] ?? '')) ? $_GET['data_fim'] : $hoje;
$abaInicial = in_array($_GET['aba'] ?? '', ['geral', 'vendas', 'produtos', 'clientes', 'caixa', 'fiado'], true) ? $_GET['aba'] : 'geral';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Relatórios - Divino Delivery</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="assets/css/sidebar.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <style>
        .main-content { margin-left: 60px; transition: margin-left .3s ease; min-height: 100vh; overflow-x: auto; }
        .sidebar.expanded + .main-content { margin-left: 250px; }
        @media (max-width: 768px) { .main-content, .sidebar.expanded + .main-content { margin-left: 0; } }

        .rp { --rp-brand: var(--ds-brand, #d9480f); --rp-line: var(--ds-line, #ece5dc); --rp-muted: var(--ds-muted, #7a6f66); --rp-ink: var(--ds-ink, #1c1612);
              --rp-ok: #1f8a5b; --rp-bad: #c2410c; --rp-surface: var(--ds-surface, #fff); }
        .rp h1 { font-family: var(--ds-font-display, Georgia, serif); font-size: 1.7rem; margin: 0; }
        .rp-sub { color: var(--rp-muted); margin: 0; }
        .rp-bar { display: flex; flex-wrap: wrap; gap: .5rem; align-items: end; background: var(--rp-surface); border: 1px solid var(--rp-line); border-radius: 14px; padding: .8rem 1rem; }
        .rp-chip { border: 1px solid var(--rp-line); background: transparent; border-radius: 999px; padding: .28rem .8rem; font-size: .82rem; color: var(--rp-ink); cursor: pointer; }
        .rp-chip:hover, .rp-chip.on { background: var(--rp-brand); border-color: var(--rp-brand); color: #fff; }
        .rp-tabs { display: flex; gap: .25rem; overflow-x: auto; border-bottom: 1px solid var(--rp-line); margin: 1.2rem 0 1rem; }
        .rp-tab { border: 0; background: none; padding: .7rem 1rem; font-weight: 600; color: var(--rp-muted); border-bottom: 3px solid transparent; white-space: nowrap; cursor: pointer; }
        .rp-tab.on { color: var(--rp-brand); border-bottom-color: var(--rp-brand); }
        .rp-grid { display: grid; gap: .9rem; align-items: stretch; }
        .rp-kpis { grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); }
        .rp-cols { grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); margin-top: .9rem; }
        .rp-card { background: var(--rp-surface); border: 1px solid var(--rp-line); border-radius: 14px; padding: 1rem 1.1rem; min-width: 0; }
        .rp-card h3 { font-size: .95rem; font-weight: 700; margin: 0 0 .15rem; }
        .rp-card .rp-hint { font-size: .78rem; color: var(--rp-muted); margin-bottom: .6rem; }
        .rp-kpi { border-left: 4px solid var(--rp-brand); }
        .rp-kpi.ok { border-left-color: var(--rp-ok); } .rp-kpi.bad { border-left-color: var(--rp-bad); } .rp-kpi.neutral { border-left-color: #8a8178; }
        .rp-kpi .rp-label { font-size: .78rem; color: var(--rp-muted); text-transform: uppercase; letter-spacing: .04em; }
        .rp-kpi .rp-num { white-space: nowrap; font-family: var(--ds-font-display, Georgia, serif); font-size: 1.5rem; font-weight: 700; line-height: 1.2; color: var(--rp-ink); }
        .rp-kpi .rp-var { font-size: .78rem; font-weight: 600; }
        .rp-var.up { color: var(--rp-ok); } .rp-var.down { color: var(--rp-bad); } .rp-var.flat { color: var(--rp-muted); }
        .rp-kpi .rp-note { font-size: .76rem; color: var(--rp-muted); }
        .rp-chart { position: relative; height: 270px; }
        .rp-chart.sm { height: 190px; }
        .rp-tbl { width: 100%; font-size: .88rem; border-collapse: collapse; }
        .rp-tbl th { text-align: left; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rp-muted); border-bottom: 1px solid var(--rp-line); padding: .4rem .5rem; white-space: nowrap; }
        .rp-tbl td { padding: .42rem .5rem; border-bottom: 1px solid var(--rp-line); }
        .rp-tbl .n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .rp-scroll { max-height: 420px; overflow: auto; }
        .rp-insight { background: rgba(var(--ds-brand-rgb, 217,72,15), .07); border: 1px solid rgba(var(--ds-brand-rgb, 217,72,15), .25); border-radius: 12px; padding: .65rem .9rem; font-size: .9rem; margin-bottom: .6rem; }
        .rp-badge { display: inline-block; border-radius: 6px; padding: .05rem .45rem; font-size: .72rem; font-weight: 700; }
        .rp-A { background: #d9f2e6; color: #14663f; } .rp-B { background: #fdf0c4; color: #7a5a00; } .rp-C { background: #ece7e1; color: #5e564e; }
        .rp-empty { text-align: center; color: var(--rp-muted); padding: 2.2rem 1rem; }
        .rp-skel { height: 90px; border-radius: 14px; background: linear-gradient(90deg, #eee6dc 25%, #f6f0e8 37%, #eee6dc 63%); background-size: 400% 100%; animation: rp-sh 1.3s infinite; }
        @keyframes rp-sh { 0% { background-position: 100% 50%; } 100% { background-position: 0 50%; } }
        .rp-pane { display: none; } .rp-pane.on { display: block; }
        @media print {
            .sidebar, .rp-bar, .rp-tabs, .rp-noprint, #mobileMenu, .mobile-menu { display: none !important; }
            .main-content { margin: 0 !important; } .rp-pane { display: none !important; } .rp-pane.on { display: block !important; }
            .rp-card { break-inside: avoid; }
        }
    </style>
</head>
<body class="bg-light">
<div class="container-fluid">
    <div class="row">
        <?php include __DIR__ . '/components/sidebar.php'; ?>

        <div class="main-content" id="mainContent">
            <div class="p-4 rp">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <h1>Relatórios</h1>
                        <p class="rp-sub">Vendas, produtos, clientes, caixa e fiado de <?= htmlspecialchars($filial['nome'] ?? $tenant['nome'] ?? '') ?></p>
                    </div>
                    <div class="d-flex gap-2 rp-noprint">
                        <button class="btn btn-outline-secondary" onclick="window.print()"><i class="fas fa-print me-1"></i> Imprimir / PDF</button>
                        <button class="btn btn-success" onclick="exportarAba()"><i class="fas fa-file-csv me-1"></i> Exportar CSV</button>
                    </div>
                </div>

                <div class="rp-bar">
                    <div>
                        <label class="form-label mb-0 small text-muted">De</label>
                        <input type="date" class="form-control form-control-sm" id="dtIni" value="<?= $dataInicio ?>" max="<?= $hoje ?>">
                    </div>
                    <div>
                        <label class="form-label mb-0 small text-muted">Até</label>
                        <input type="date" class="form-control form-control-sm" id="dtFim" value="<?= $dataFim ?>" max="<?= $hoje ?>">
                    </div>
                    <button class="btn btn-sm btn-primary" onclick="aplicarPeriodo()"><i class="fas fa-check me-1"></i> Aplicar</button>
                    <div class="d-flex flex-wrap gap-1 ms-md-2" id="chips">
                        <button class="rp-chip" data-p="hoje">Hoje</button>
                        <button class="rp-chip" data-p="ontem">Ontem</button>
                        <button class="rp-chip" data-p="7d">7 dias</button>
                        <button class="rp-chip" data-p="mes">Este mês</button>
                        <button class="rp-chip" data-p="mespassado">Mês passado</button>
                        <button class="rp-chip" data-p="30d">30 dias</button>
                        <button class="rp-chip" data-p="ano">Este ano</button>
                    </div>
                </div>

                <div class="rp-tabs" id="abas" role="tablist">
                    <button class="rp-tab" data-a="geral"><i class="fas fa-gauge-high me-1"></i> Visão geral</button>
                    <button class="rp-tab" data-a="vendas"><i class="fas fa-receipt me-1"></i> Vendas</button>
                    <button class="rp-tab" data-a="produtos"><i class="fas fa-burger me-1"></i> Produtos</button>
                    <button class="rp-tab" data-a="clientes"><i class="fas fa-users me-1"></i> Clientes</button>
                    <button class="rp-tab" data-a="caixa"><i class="fas fa-coins me-1"></i> Caixa e despesas</button>
                    <button class="rp-tab" data-a="fiado"><i class="fas fa-handshake me-1"></i> Fiado</button>
                </div>

                <div id="p-geral" class="rp-pane"></div>
                <div id="p-vendas" class="rp-pane"></div>
                <div id="p-produtos" class="rp-pane"></div>
                <div id="p-clientes" class="rp-pane"></div>
                <div id="p-caixa" class="rp-pane"></div>
                <div id="p-fiado" class="rp-pane"></div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="assets/js/sidebar.js"></script>
<?php include __DIR__ . '/components/mobile_menu.php'; ?>
<script>
(function () {
    'use strict';
    const ENDPOINT = 'mvc/ajax/relatorios.php';
    const ABA_ENDPOINT = { geral: 'geral', vendas: 'vendas', produtos: 'produtos', clientes: 'clientes', caixa: 'financeiro', fiado: 'fiado' };
    const COR = ['#d9480f', '#1f8a5b', '#2563eb', '#c9a227', '#7c3aed', '#0891b2', '#be185d', '#65a30d', '#8a8178'];
    const DIAS = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
    const cache = {};          // "aba|ini|fim" -> dados
    const graficos = {};       // aba -> [Chart]
    const exportacao = {};     // aba -> [{titulo, cab, linhas}]
    let aba = <?= json_encode($abaInicial) ?>;

    const $ = (id) => document.getElementById(id);
    const esc = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const rs = (v) => 'R$ ' + (Number(v) || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const int = (v) => (Number(v) || 0).toLocaleString('pt-BR');
    const dBr = (iso) => { const p = String(iso || '').slice(0, 10).split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : ''; };
    const csvNum = (v) => (Number(v) || 0).toFixed(2).replace('.', ',');
    const iso = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');

    // ------------------------------------------------------------------ período
    function periodoRapido(p) {
        const h = new Date(); const d = (n) => { const x = new Date(h); x.setDate(x.getDate() + n); return x; };
        switch (p) {
            case 'hoje': return [iso(h), iso(h)];
            case 'ontem': return [iso(d(-1)), iso(d(-1))];
            case '7d': return [iso(d(-6)), iso(h)];
            case '30d': return [iso(d(-29)), iso(h)];
            case 'mes': return [iso(new Date(h.getFullYear(), h.getMonth(), 1)), iso(h)];
            case 'mespassado': return [iso(new Date(h.getFullYear(), h.getMonth() - 1, 1)), iso(new Date(h.getFullYear(), h.getMonth(), 0))];
            case 'ano': return [iso(new Date(h.getFullYear(), 0, 1)), iso(h)];
        }
        return null;
    }
    function marcarChip() {
        document.querySelectorAll('#chips .rp-chip').forEach((b) => {
            const r = periodoRapido(b.dataset.p);
            b.classList.toggle('on', !!r && r[0] === $('dtIni').value && r[1] === $('dtFim').value);
        });
    }
    function aplicarPeriodo() {
        if (!$('dtIni').value || !$('dtFim').value || $('dtIni').value > $('dtFim').value) {
            Swal.fire('Período inválido', 'A data inicial precisa ser anterior à final.', 'warning');
            return;
        }
        marcarChip();
        history.replaceState(null, '', '?view=relatorios&aba=' + aba + '&data_inicio=' + $('dtIni').value + '&data_fim=' + $('dtFim').value);
        carregar(aba);
    }
    window.aplicarPeriodo = aplicarPeriodo;
    document.querySelectorAll('#chips .rp-chip').forEach((b) => b.addEventListener('click', () => {
        const r = periodoRapido(b.dataset.p); $('dtIni').value = r[0]; $('dtFim').value = r[1]; aplicarPeriodo();
    }));

    // ------------------------------------------------------------------ abas
    document.querySelectorAll('#abas .rp-tab').forEach((b) => b.addEventListener('click', () => { aba = b.dataset.a; history.replaceState(null, '', '?view=relatorios&aba=' + aba + '&data_inicio=' + $('dtIni').value + '&data_fim=' + $('dtFim').value); mostrar(); }));
    function mostrar() {
        document.querySelectorAll('#abas .rp-tab').forEach((b) => b.classList.toggle('on', b.dataset.a === aba));
        document.querySelectorAll('.rp-pane').forEach((p) => p.classList.toggle('on', p.id === 'p-' + aba));
        carregar(aba);
    }

    async function carregar(a) {
        const ini = $('dtIni').value, fim = $('dtFim').value, chave = a + '|' + ini + '|' + fim;
        const painel = $('p-' + a);
        if (cache[chave]) { desenhar(a, cache[chave], painel); return; }
        painel.innerHTML = '<div class="rp-grid rp-kpis"><div class="rp-skel"></div><div class="rp-skel"></div><div class="rp-skel"></div><div class="rp-skel"></div></div><div class="rp-skel mt-3" style="height:260px"></div>';
        try {
            const r = await fetch(ENDPOINT + '?action=' + ABA_ENDPOINT[a] + '&data_inicio=' + ini + '&data_fim=' + fim, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            const d = await r.json();
            if (!d.success) throw new Error(d.message || 'Erro ao gerar o relatório');
            cache[chave] = d;
            if (a === aba && ini === $('dtIni').value && fim === $('dtFim').value) desenhar(a, d, painel);
        } catch (e) {
            painel.innerHTML = '<div class="rp-card rp-empty"><i class="fas fa-triangle-exclamation fa-2x mb-2"></i><div>' + esc(e.message) + '</div><button class="btn btn-sm btn-outline-secondary mt-3" onclick="aplicarPeriodo()">Tentar de novo</button></div>';
        }
    }

    // ------------------------------------------------------------------ blocos reutilizáveis
    function kpi(rotulo, valor, o) {
        o = o || {};
        let v = '';
        if (o.antes != null) {
            const dif = o.antes === 0 ? (valor === 0 ? 0 : 100) : ((valor - o.antes) / Math.abs(o.antes)) * 100;
            const cls = Math.abs(dif) < 0.5 ? 'flat' : ((dif > 0) === !o.inverso ? 'up' : 'down');
            v = '<div class="rp-var ' + cls + '">' + (dif > 0.5 ? '▲' : dif < -0.5 ? '▼' : '●') + ' ' + Math.abs(dif).toFixed(1).replace('.', ',') + '% <span style="font-weight:400" class="text-muted">vs anterior</span></div>';
        }
        return '<div class="rp-card rp-kpi ' + (o.cor || '') + '"><div class="rp-label">' + esc(rotulo) + '</div><div class="rp-num">' + (o.fmt ? o.fmt(valor) : rs(valor)) + '</div>' + v + (o.nota ? '<div class="rp-note">' + o.nota + '</div>' : '') + '</div>';
    }
    function cartao(titulo, hint, corpo) { return '<div class="rp-card"><h3>' + esc(titulo) + '</h3>' + (hint ? '<div class="rp-hint">' + hint + '</div>' : '') + corpo + '</div>'; }
    function canvas(id) { return '<div class="rp-chart"><canvas id="' + id + '"></canvas></div>'; }
    function tabela(cab, linhas, o) {
        o = o || {};
        if (!linhas.length) return '<div class="rp-empty">Sem dados no período.</div>';
        return '<div class="' + (o.scroll === false ? '' : 'rp-scroll') + '"><table class="rp-tbl"><thead><tr>' + cab.map((c, i) => '<th class="' + ((o.num || []).includes(i) ? 'n' : '') + '">' + esc(c) + '</th>').join('') + '</tr></thead><tbody>' +
            linhas.map((l) => '<tr>' + l.map((c, i) => '<td class="' + ((o.num || []).includes(i) ? 'n' : '') + '">' + c + '</td>').join('') + '</tr>').join('') + '</tbody></table></div>';
    }
    function insight(t) { return '<div class="rp-insight"><i class="fas fa-lightbulb me-2" style="color:var(--rp-brand)"></i>' + t + '</div>'; }
    function vazio(t) { return '<div class="rp-card rp-empty"><i class="fas fa-inbox fa-2x mb-2"></i><div>' + t + '</div></div>'; }

    function limpar(a) { (graficos[a] || []).forEach((g) => g.destroy()); graficos[a] = []; }
    function grafico(a, id, cfg) {
        const el = $(id); if (!el || typeof Chart === 'undefined') return;
        cfg.options = Object.assign({ responsive: true, maintainAspectRatio: false, plugins: { legend: { display: cfg.type === 'doughnut', position: 'bottom' } } }, cfg.options || {});
        graficos[a].push(new Chart(el, cfg));
    }
    const moedaEixo = { ticks: { callback: (v) => 'R$ ' + Number(v).toLocaleString('pt-BR') } };
    const tipMoeda = { callbacks: { label: (c) => ' ' + (c.dataset.label ? c.dataset.label + ': ' : '') + rs(c.parsed.y != null && c.chart.config.type !== 'doughnut' ? (c.chart.options.indexAxis === 'y' ? c.parsed.x : c.parsed.y) : c.parsed) } };

    // ------------------------------------------------------------------ desenho de cada aba
    function desenhar(a, d, painel) {
        limpar(a);
        exportacao[a] = [];
        ({ geral: geral, vendas: vendas, produtos: produtos, clientes: clientes, caixa: caixa, fiado: fiado })[a](d, painel);
    }

    function geral(d, p) {
        const at = d.atual, an = d.anterior_kpis;
        const aPrazo = (d.formas.find((f) => /fiado/i.test(f.forma)) || { valor: 0 }).valor;
        const pctPrazo = at.faturamento > 0 ? (100 * aPrazo / at.faturamento) : 0;
        let ins = '';
        if (at.pedidos > 0) {
            const melhor = d.por_dia.reduce((m, x) => (x.valor > (m ? m.valor : -1) ? x : m), null);
            ins += insight('Melhor dia do período: <b>' + dBr(melhor.dia) + '</b>, com ' + rs(melhor.valor) + ' em ' + int(melhor.pedidos) + ' pedidos.');
            if (pctPrazo >= 10) ins += insight('<b>' + pctPrazo.toFixed(1).replace('.', ',') + '%</b> do que foi vendido no período ficou no fiado (' + rs(aPrazo) + '). No total, ' + rs(d.fiado_aberto) + ' ainda estão a receber. Veja a aba <b>Fiado</b>.');
            if (d.despesas > at.faturamento) ins += insight('As despesas lançadas no período (' + rs(d.despesas) + ') superam o faturamento.');
        }
        p.innerHTML =
            '<div class="rp-grid rp-kpis">' +
            kpi('Faturamento', at.faturamento, { antes: an.faturamento, nota: 'Pedidos quitados, descontos já abatidos' }) +
            kpi('Pedidos', at.pedidos, { antes: an.pedidos, fmt: int }) +
            kpi('Ticket médio', at.ticket, { antes: an.ticket }) +
            kpi('Delivery', at.delivery_pct, { antes: an.delivery_pct, fmt: (v) => v.toFixed(1).replace('.', ',') + '%', cor: 'neutral', nota: 'dos pedidos' }) +
            kpi('Descontos dados', at.descontos, { antes: an.descontos, inverso: true, cor: 'neutral' }) +
            kpi('Fiado a receber', d.fiado_aberto, { cor: 'bad', nota: int(d.fiado_clientes) + ' clientes devendo', fmt: rs }) +
            '</div><div class="mt-3">' + ins + '</div>' +
            '<div class="rp-grid rp-cols">' +
            cartao('Vendas por dia', 'Faturamento diário e quantidade de pedidos', canvas('g-dia')) +
            cartao('Como o cliente pagou', 'Participação de cada forma de pagamento', canvas('g-formas')) +
            '</div><div class="rp-grid rp-cols">' +
            cartao('Origem dos pedidos', 'Mesas, delivery e balcão', '<div class="rp-chart sm"><canvas id="g-origem"></canvas></div>') +
            cartao('Formas de pagamento', '', tabela(['Forma', 'Pedidos', 'Valor'], d.formas.map((f) => [esc(f.forma), int(f.pedidos), rs(f.valor)]), { num: [1, 2], scroll: false })) +
            '</div>';
        if (!d.por_dia.length) { p.innerHTML = '<div class="rp-grid rp-kpis">' + p.querySelector('.rp-grid').innerHTML + '</div>' + vazio('Nenhuma venda quitada neste período.'); return; }
        grafico('geral', 'g-dia', { type: 'bar', data: { labels: d.por_dia.map((x) => dBr(x.dia).slice(0, 5)), datasets: [
            { type: 'bar', label: 'Faturamento', data: d.por_dia.map((x) => x.valor), backgroundColor: 'rgba(217,72,15,.75)', borderRadius: 4, yAxisID: 'y' },
            { type: 'line', label: 'Pedidos', data: d.por_dia.map((x) => x.pedidos), borderColor: '#1f8a5b', backgroundColor: '#1f8a5b', tension: .3, pointRadius: 2, yAxisID: 'y1' }] },
            options: { plugins: { legend: { display: true, position: 'bottom' } }, scales: { y: moedaEixo, y1: { position: 'right', grid: { drawOnChartArea: false }, beginAtZero: true } } } });
        grafico('geral', 'g-formas', { type: 'doughnut', data: { labels: d.formas.map((f) => f.forma), datasets: [{ data: d.formas.map((f) => f.valor), backgroundColor: COR }] }, options: { plugins: { tooltip: { callbacks: { label: (c) => ' ' + c.label + ': ' + rs(c.parsed) } } } } });
        grafico('geral', 'g-origem', { type: 'bar', data: { labels: d.origem.map((o) => o.origem), datasets: [{ label: 'Faturamento', data: d.origem.map((o) => o.valor), backgroundColor: COR, borderRadius: 6 }] }, options: { indexAxis: 'y', scales: { x: moedaEixo } } });
        exportacao.geral = [
            { titulo: 'Indicadores', cab: ['Indicador', 'Período', 'Período anterior'], linhas: [['Faturamento', csvNum(at.faturamento), csvNum(an.faturamento)], ['Pedidos', at.pedidos, an.pedidos], ['Ticket médio', csvNum(at.ticket), csvNum(an.ticket)], ['Delivery %', at.delivery_pct, an.delivery_pct], ['Descontos', csvNum(at.descontos), csvNum(an.descontos)]] },
            { titulo: 'Vendas por dia', cab: ['Data', 'Pedidos', 'Faturamento (R$)'], linhas: d.por_dia.map((x) => [dBr(x.dia), x.pedidos, csvNum(x.valor)]) },
            { titulo: 'Formas de pagamento', cab: ['Forma', 'Pedidos', 'Valor (R$)'], linhas: d.formas.map((f) => [f.forma, f.pedidos, csvNum(f.valor)]) },
            { titulo: 'Origem', cab: ['Origem', 'Pedidos', 'Valor (R$)'], linhas: d.origem.map((o) => [o.origem, o.pedidos, csvNum(o.valor)]) }
        ];
    }

    function vendas(d, p) {
        if (!d.dia.length) { p.innerHTML = vazio('Nenhuma venda quitada neste período.'); return; }
        const semana = [0, 1, 2, 3, 4, 5, 6].map((i) => d.semana.find((s) => s.dow === i) || { dow: i, pedidos: 0, valor: 0, media_dia: 0 });
        const melhorSem = semana.reduce((m, s) => (s.media_dia > m.media_dia ? s : m), semana[0]);
        const horaPico = d.hora.reduce((m, h) => (h.valor > (m ? m.valor : -1) ? h : m), null);
        p.innerHTML =
            (d.melhor_dia ? insight('Melhor dia: <b>' + dBr(d.melhor_dia.dia) + '</b> (' + rs(d.melhor_dia.valor) + ', ' + int(d.melhor_dia.pedidos) + ' pedidos). Em média, o dia da semana mais forte é <b>' + DIAS[melhorSem.dow] + '</b> (' + rs(melhorSem.media_dia) + '). Horário de maior faturamento: <b>' + String(horaPico.hora).padStart(2, '0') + 'h</b>.') : '') +
            '<div class="rp-grid rp-cols">' +
            cartao('Média de faturamento por dia da semana', 'Quanto cada dia da semana costuma vender', canvas('g-sem')) +
            cartao('Faturamento por horário', 'Hora em que o pedido foi feito', canvas('g-hora')) +
            '</div><div class="rp-grid rp-cols">' +
            cartao('Por atendente', 'Quem lançou os pedidos', tabela(['Atendente', 'Pedidos', 'Faturamento', 'Ticket'], d.atendente.map((a) => [esc(a.atendente), int(a.pedidos), rs(a.valor), rs(a.ticket)]), { num: [1, 2, 3] })) +
            cartao('Dia a dia', 'Do mais recente para o mais antigo', tabela(['Data', 'Pedidos', 'Faturamento', 'Ticket', 'Delivery', 'Descontos'], d.dia.map((x) => [dBr(x.dia), int(x.pedidos), rs(x.valor), rs(x.ticket), int(x.delivery), rs(x.descontos)]), { num: [1, 2, 3, 4, 5] })) +
            '</div>';
        grafico('vendas', 'g-sem', { type: 'bar', data: { labels: DIAS, datasets: [{ label: 'Média por dia', data: semana.map((s) => s.media_dia), backgroundColor: semana.map((s) => s.dow === melhorSem.dow ? '#d9480f' : 'rgba(217,72,15,.35)'), borderRadius: 6 }] }, options: { scales: { y: moedaEixo }, plugins: { tooltip: tipMoeda } } });
        const horas = Array.from({ length: 24 }, (_, h) => d.hora.find((x) => x.hora === h) || { hora: h, valor: 0, pedidos: 0 }).filter((h, i, arr) => h.valor > 0 || (i >= Math.min(...arr.filter((x) => x.valor > 0).map((x) => x.hora)) && i <= Math.max(...arr.filter((x) => x.valor > 0).map((x) => x.hora))));
        grafico('vendas', 'g-hora', { type: 'bar', data: { labels: horas.map((h) => String(h.hora).padStart(2, '0') + 'h'), datasets: [{ label: 'Faturamento', data: horas.map((h) => h.valor), backgroundColor: 'rgba(31,138,91,.75)', borderRadius: 4 }] }, options: { scales: { y: moedaEixo }, plugins: { tooltip: tipMoeda } } });
        exportacao.vendas = [
            { titulo: 'Por dia da semana', cab: ['Dia', 'Pedidos', 'Faturamento (R$)', 'Média por dia (R$)'], linhas: semana.map((s) => [DIAS[s.dow], s.pedidos, csvNum(s.valor), csvNum(s.media_dia)]) },
            { titulo: 'Por horário', cab: ['Hora', 'Pedidos', 'Faturamento (R$)'], linhas: d.hora.map((h) => [String(h.hora).padStart(2, '0') + 'h', h.pedidos, csvNum(h.valor)]) },
            { titulo: 'Por atendente', cab: ['Atendente', 'Pedidos', 'Faturamento (R$)', 'Ticket (R$)'], linhas: d.atendente.map((a) => [a.atendente, a.pedidos, csvNum(a.valor), csvNum(a.ticket)]) },
            { titulo: 'Dia a dia', cab: ['Data', 'Pedidos', 'Faturamento (R$)', 'Ticket (R$)', 'Delivery', 'Descontos (R$)'], linhas: d.dia.map((x) => [dBr(x.dia), x.pedidos, csvNum(x.valor), csvNum(x.ticket), x.delivery, csvNum(x.descontos)]) }
        ];
    }

    function produtos(d, p) {
        if (!d.itens.length) { p.innerHTML = vazio('Nenhum item vendido neste período.'); return; }
        const top = d.itens.slice(0, 10);
        const a = d.itens.filter((i) => i.curva === 'A').length;
        const semCusto = d.com_custo === 0;
        p.innerHTML =
            insight('<b>' + int(a) + '</b> produtos (curva A) respondem por 80% do faturamento de itens (' + rs(d.total) + '). Foram vendidos <b>' + int(d.qtd_produtos_vendidos) + '</b> produtos diferentes; <b>' + int(d.parados.length >= 60 ? d.ativos - d.qtd_produtos_vendidos : d.parados.length) + '</b> produtos ativos não venderam nada no período.') +
            (semCusto ? insight('Nenhum produto tem <b>custo cadastrado</b>, por isso não dá para mostrar margem e lucro por produto. Preencha o custo em Produtos para liberar essa análise.') : '') +
            '<div class="rp-grid rp-cols">' +
            cartao('Top 10 produtos por faturamento', 'Soma do valor dos itens vendidos', canvas('g-top')) +
            cartao('Categorias', 'Faturamento por categoria do cardápio', canvas('g-cat')) +
            '</div><div class="rp-card mt-3"><div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><div><h3 class="mb-0">Ranking completo</h3><div class="rp-hint mb-0">Curva A = produtos que somam 80% do faturamento; B = até 95%; C = o restante</div></div>' +
            '<input type="search" id="buscaProd" class="form-control form-control-sm rp-noprint" style="max-width:240px" placeholder="Buscar produto..."></div><div id="tbProd"></div></div>' +
            (d.parados.length ? '<div class="rp-card mt-3"><h3>Produtos ativos sem nenhuma venda no período</h3><div class="rp-hint">Candidatos a revisar preço, destaque no cardápio ou remoção' + (d.parados.length >= 60 ? ' (mostrando os 60 primeiros)' : '') + '</div>' + tabela(['Produto', 'Categoria'], d.parados.map((x) => [esc(x.nome), esc(x.categoria)])) + '</div>' : '');
        const desenhaTabela = (q) => {
            const f = d.itens.filter((i) => !q || i.nome.toLowerCase().includes(q.toLowerCase()));
            $('tbProd').innerHTML = tabela(['#', 'Produto', 'Categoria', 'Qtd', 'Faturamento', '% do total', 'Curva'], f.map((i, n) => [n + 1, esc(i.nome), esc(i.categoria), int(i.qtd), rs(i.valor), i.participacao.toFixed(1).replace('.', ',') + '%', '<span class="rp-badge rp-' + i.curva + '">' + i.curva + '</span>']), { num: [0, 3, 4, 5] });
        };
        desenhaTabela('');
        $('buscaProd').addEventListener('input', (e) => desenhaTabela(e.target.value));
        grafico('produtos', 'g-top', { type: 'bar', data: { labels: top.map((i) => i.nome.length > 26 ? i.nome.slice(0, 25) + '…' : i.nome), datasets: [{ label: 'Faturamento', data: top.map((i) => i.valor), backgroundColor: 'rgba(217,72,15,.8)', borderRadius: 4 }] }, options: { indexAxis: 'y', scales: { x: moedaEixo }, plugins: { tooltip: tipMoeda } } });
        grafico('produtos', 'g-cat', { type: 'doughnut', data: { labels: d.categorias.map((c) => c.categoria), datasets: [{ data: d.categorias.map((c) => c.valor), backgroundColor: COR }] }, options: { plugins: { tooltip: { callbacks: { label: (c) => ' ' + c.label + ': ' + rs(c.parsed) } } } } });
        exportacao.produtos = [
            { titulo: 'Ranking de produtos', cab: ['Produto', 'Categoria', 'Quantidade', 'Faturamento (R$)', '% do total', 'Curva'], linhas: d.itens.map((i) => [i.nome, i.categoria, i.qtd, csvNum(i.valor), csvNum(i.participacao), i.curva]) },
            { titulo: 'Categorias', cab: ['Categoria', 'Quantidade', 'Faturamento (R$)'], linhas: d.categorias.map((c) => [c.categoria, c.qtd, csvNum(c.valor)]) },
            { titulo: 'Produtos ativos sem vendas no período', cab: ['Produto', 'Categoria'], linhas: d.parados.map((x) => [x.nome, x.categoria]) }
        ];
    }

    function clientes(d, p) {
        const pct = d.pedidos_total > 0 ? 100 * d.pedidos_identificados / d.pedidos_total : 0;
        p.innerHTML =
            (d.pedidos_total > 0 && pct < 50 ? insight('Só <b>' + pct.toFixed(1).replace('.', ',') + '%</b> dos pedidos do período têm cliente identificado (nome ou telefone). O resto é "Cliente Mesa". Pedir o telefone no pedido libera análises de recompra e campanhas de WhatsApp.') : '') +
            '<div class="rp-grid rp-kpis">' +
            kpi('Pedidos com cliente identificado', d.pedidos_identificados, { fmt: int, cor: pct < 50 ? 'bad' : 'ok', nota: pct.toFixed(1).replace('.', ',') + '% de ' + int(d.pedidos_total) + ' pedidos' }) +
            kpi('Clientes novos', d.novos, { fmt: int, cor: 'ok', nota: 'primeira compra no período' }) +
            kpi('Clientes recorrentes', d.recorrentes, { fmt: int, cor: 'neutral', nota: 'já tinham comprado antes' }) +
            '</div>' +
            '<div class="rp-card mt-3"><h3>Melhores clientes do período</h3><div class="rp-hint">Só entram pedidos com cliente identificado</div>' +
            tabela(['Cliente', 'Telefone', 'Pedidos', 'Faturamento', 'Ticket', 'Última compra'], d.top.map((c) => [esc(c.nome), esc(c.telefone || '—'), int(c.pedidos), rs(c.valor), rs(c.ticket), dBr(c.ultima)]), { num: [2, 3, 4] }) + '</div>';
        exportacao.clientes = [
            { titulo: 'Resumo', cab: ['Indicador', 'Valor'], linhas: [['Pedidos no período', d.pedidos_total], ['Pedidos com cliente identificado', d.pedidos_identificados], ['Clientes novos', d.novos], ['Clientes recorrentes', d.recorrentes]] },
            { titulo: 'Melhores clientes', cab: ['Cliente', 'Telefone', 'Pedidos', 'Faturamento (R$)', 'Ticket (R$)', 'Última compra'], linhas: d.top.map((c) => [c.nome, c.telefone || '', c.pedidos, csvNum(c.valor), csvNum(c.ticket), dBr(c.ultima)]) }
        ];
    }

    function caixa(d, p) {
        const dif = d.faturamento - d.entradas;
        p.innerHTML =
            '<div class="rp-grid rp-kpis">' +
            kpi('Entrou no caixa', d.entradas, { cor: 'ok', nota: 'Dinheiro, cartão, PIX e fiado recebido' }) +
            kpi('Despesas', d.despesas, { cor: 'bad', nota: 'Lançamentos de despesa' }) +
            kpi('Resultado do caixa', d.resultado_caixa, { cor: d.resultado_caixa >= 0 ? 'ok' : 'bad', nota: 'Entrou − despesas' }) +
            kpi('Resultado das vendas', d.resultado_competencia, { cor: d.resultado_competencia >= 0 ? 'ok' : 'bad', nota: 'Faturamento (' + rs(d.faturamento) + ') − despesas' }) +
            '</div>' +
            '<div class="mt-3">' + insight('<b>Caixa</b> é o dinheiro que realmente entrou no período. <b>Vendas</b> inclui o que foi para o fiado (' + rs(Math.max(dif, 0)) + ' a mais que o caixa neste período) e ainda não foi recebido. Recebido de fiado no período: <b>' + rs(d.recebido_fiado) + '</b>.') + '</div>' +
            '<div class="rp-grid rp-cols">' +
            cartao('Fluxo de caixa', 'Entradas, saídas e saldo acumulado dia a dia', canvas('g-fluxo')) +
            cartao('Despesas por categoria', 'Para onde foi o dinheiro', canvas('g-desp')) +
            '</div><div class="rp-grid rp-cols">' +
            cartao('Despesas por categoria (tabela)', '', tabela(['Categoria', 'Lançamentos', 'Valor', '%'], d.despesas_categoria.map((c) => [esc(c.categoria), int(c.qtd), rs(c.valor), c.pct.toFixed(1).replace('.', ',') + '%']), { num: [1, 2, 3] })) +
            cartao('Maiores despesas do período', '', tabela(['Data', 'Descrição', 'Categoria', 'Valor'], d.maiores_despesas.map((m) => [dBr(m.dia), esc(m.descricao), esc(m.categoria), rs(m.valor)]), { num: [3] })) +
            '</div><div class="rp-grid rp-cols">' +
            cartao('Por onde entrou o dinheiro', '', tabela(['Forma', 'Valor'], d.formas.map((f) => [esc(f.forma), rs(f.valor)]), { num: [1], scroll: false })) +
            '</div>';
        if (d.serie.length) {
            grafico('caixa', 'g-fluxo', { type: 'bar', data: { labels: d.serie.map((s) => dBr(s.dia).slice(0, 5)), datasets: [
                { type: 'bar', label: 'Entradas', data: d.serie.map((s) => s.entradas), backgroundColor: 'rgba(31,138,91,.75)', borderRadius: 3 },
                { type: 'bar', label: 'Saídas', data: d.serie.map((s) => -s.saidas), backgroundColor: 'rgba(194,65,12,.75)', borderRadius: 3 },
                { type: 'line', label: 'Saldo acumulado', data: d.serie.map((s) => s.acumulado), borderColor: '#1c1612', backgroundColor: '#1c1612', tension: .25, pointRadius: 1.5 }] },
                options: { plugins: { legend: { display: true, position: 'bottom' } }, scales: { y: moedaEixo } } });
        }
        if (d.despesas_categoria.length) grafico('caixa', 'g-desp', { type: 'doughnut', data: { labels: d.despesas_categoria.map((c) => c.categoria), datasets: [{ data: d.despesas_categoria.map((c) => c.valor), backgroundColor: COR }] }, options: { plugins: { tooltip: { callbacks: { label: (c) => ' ' + c.label + ': ' + rs(c.parsed) } } } } });
        exportacao.caixa = [
            { titulo: 'Resumo', cab: ['Indicador', 'Valor (R$)'], linhas: [['Entrou no caixa', csvNum(d.entradas)], ['Despesas', csvNum(d.despesas)], ['Resultado do caixa', csvNum(d.resultado_caixa)], ['Faturamento (vendas)', csvNum(d.faturamento)], ['Resultado das vendas', csvNum(d.resultado_competencia)], ['Recebido de fiado', csvNum(d.recebido_fiado)]] },
            { titulo: 'Fluxo de caixa por dia', cab: ['Data', 'Entradas (R$)', 'Saídas (R$)', 'Saldo do dia (R$)', 'Acumulado (R$)'], linhas: d.serie.map((s) => [dBr(s.dia), csvNum(s.entradas), csvNum(s.saidas), csvNum(s.saldo_dia), csvNum(s.acumulado)]) },
            { titulo: 'Despesas por categoria', cab: ['Categoria', 'Lançamentos', 'Valor (R$)', '%'], linhas: d.despesas_categoria.map((c) => [c.categoria, c.qtd, csvNum(c.valor), csvNum(c.pct)]) },
            { titulo: 'Maiores despesas', cab: ['Data', 'Descrição', 'Categoria', 'Valor (R$)'], linhas: d.maiores_despesas.map((m) => [dBr(m.dia), m.descricao, m.categoria, csvNum(m.valor)]) },
            { titulo: 'Entradas por forma', cab: ['Forma', 'Valor (R$)'], linhas: d.formas.map((f) => [f.forma, csvNum(f.valor)]) }
        ];
    }

    function fiado(d, p) {
        const velho = (d.faixas.find((f) => f.faixa === 'Mais de 90 dias') || { valor: 0, pedidos: 0 });
        const pctVelho = d.total_aberto > 0 ? 100 * velho.valor / d.total_aberto : 0;
        p.innerHTML =
            (pctVelho >= 30 ? insight('<b>' + pctVelho.toFixed(1).replace('.', ',') + '%</b> do fiado em aberto (' + rs(velho.valor) + ') tem mais de 90 dias. Quanto mais antigo, menor a chance de receber: priorize os maiores devedores abaixo.') : '') +
            '<div class="rp-grid rp-kpis">' +
            kpi('Total a receber', d.total_aberto, { cor: 'bad', nota: int(d.pedidos) + ' pedidos de ' + int(d.clientes) + ' clientes' }) +
            kpi('Recebido no período', d.recebido_periodo, { cor: 'ok', nota: 'Recebimentos de fiado' }) +
            kpi('Vendido a prazo no período', d.vendido_a_prazo_periodo, { cor: 'neutral', nota: d.vendido_a_prazo_periodo > d.recebido_periodo ? 'A carteira está crescendo' : 'A carteira está diminuindo' }) +
            '</div><div class="rp-grid rp-cols">' +
            cartao('Idade da dívida', 'Quanto tempo faz que o pedido foi feito', canvas('g-faixas')) +
            cartao('Faixas', '', tabela(['Faixa', 'Pedidos', 'Valor', '%'], d.faixas.map((f) => [f.faixa, int(f.pedidos), rs(f.valor), (d.total_aberto > 0 ? 100 * f.valor / d.total_aberto : 0).toFixed(1).replace('.', ',') + '%']), { num: [1, 2, 3], scroll: false })) +
            '</div><div class="rp-grid rp-cols">' +
            cartao('Maiores devedores', 'Até 20 clientes, do maior saldo para o menor', tabela(['Cliente', 'Telefone', 'Pedidos', 'Mais antigo', 'Saldo'], d.top.map((c) => [esc(c.nome), esc(c.telefone || '—'), int(c.pedidos), dBr(c.mais_antigo), rs(c.saldo)]), { num: [2, 4] })) +
            cartao('Recebimentos no período', '', tabela(['Data', 'Forma', 'Valor'], d.recebimentos.map((r) => [dBr(r.dia), esc(r.forma), rs(r.valor)]), { num: [2] })) +
            '</div>';
        grafico('fiado', 'g-faixas', { type: 'bar', data: { labels: d.faixas.map((f) => f.faixa), datasets: [{ label: 'A receber', data: d.faixas.map((f) => f.valor), backgroundColor: ['#1f8a5b', '#c9a227', '#d9480f', '#9a2f0a'], borderRadius: 6 }] }, options: { scales: { y: moedaEixo }, plugins: { tooltip: tipMoeda } } });
        exportacao.fiado = [
            { titulo: 'Resumo', cab: ['Indicador', 'Valor'], linhas: [['Total a receber (R$)', csvNum(d.total_aberto)], ['Pedidos em aberto', d.pedidos], ['Clientes devendo', d.clientes], ['Recebido no período (R$)', csvNum(d.recebido_periodo)], ['Vendido a prazo no período (R$)', csvNum(d.vendido_a_prazo_periodo)]] },
            { titulo: 'Idade da dívida', cab: ['Faixa', 'Pedidos', 'Valor (R$)'], linhas: d.faixas.map((f) => [f.faixa, f.pedidos, csvNum(f.valor)]) },
            { titulo: 'Maiores devedores', cab: ['Cliente', 'Telefone', 'Pedidos', 'Pedido mais antigo', 'Saldo (R$)'], linhas: d.top.map((c) => [c.nome, c.telefone || '', c.pedidos, dBr(c.mais_antigo), csvNum(c.saldo)]) },
            { titulo: 'Recebimentos no período', cab: ['Data', 'Forma', 'Valor (R$)'], linhas: d.recebimentos.map((r) => [dBr(r.dia), r.forma, csvNum(r.valor)]) }
        ];
    }

    // ------------------------------------------------------------------ exportação (CSV com as tabelas da aba atual)
    window.exportarAba = function () {
        const blocos = exportacao[aba];
        if (!blocos || !blocos.length || !blocos.some((b) => b.linhas.length)) { Swal.fire('Sem dados', 'Não há dados nesta aba para exportar.', 'info'); return; }
        const cel = (v) => { v = v == null ? '' : String(v); if (/^[=+\-@\t\r]/.test(v) && !/^-?\d+([.,]\d+)?$/.test(v)) v = "'" + v; return /[";\r\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
        const linhas = ['Relatório: ' + (document.querySelector('#abas .rp-tab.on') || {}).textContent.trim() + ';Período: ' + dBr($('dtIni').value) + ' a ' + dBr($('dtFim').value)];
        blocos.forEach((b) => { linhas.push(''); linhas.push(cel(b.titulo)); linhas.push(b.cab.map(cel).join(';')); b.linhas.forEach((l) => linhas.push(l.map(cel).join(';'))); });
        const blob = new Blob(['﻿' + linhas.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'relatorio_' + aba + '_' + $('dtIni').value + '_a_' + $('dtFim').value + '.csv';
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 2000);
    };

    marcarChip();
    mostrar();
})();
</script>
</body>
</html>
