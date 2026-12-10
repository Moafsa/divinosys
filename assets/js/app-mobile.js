/* Divino Delivery — camada "app" para o celular (PWA)
 * Monta a barra de cima, as abas de baixo e a folha "Mais" a partir do menu lateral da própria tela,
 * transforma tabelas em cartões e dá o "jeito de app" às telas internas. Só aparece em telas de até 768px (ver app-mobile.css).
 * Carregado por system/Tema.php nas telas logadas.
 */
(function () {
    'use strict';
    if (window.__amIniciado || window.top !== window) return;
    window.__amIniciado = true;

    var params = new URLSearchParams(location.search);
    var view = params.get('view') || 'dashboard';
    if (view === 'gerar_pedido') return; // tem interface própria de celular
    if (view === 'Dashboard1') view = 'dashboard';

    var TITULOS = {
        dashboard: 'Início', pedidos: 'Pedidos', delivery: 'Delivery', historico_pedidos: 'Histórico de pedidos',
        gerenciar_produtos: 'Produtos', produtos: 'Produtos', estoque: 'Estoque', cardapio_impresso: 'Cardápio impresso',
        financeiro: 'Financeiro', gerenciar_faturas: 'Assinatura', relatorios: 'Relatórios', gestao_clientes_fiado: 'Fiados',
        clientes: 'Clientes', automacoes_ia: 'Automações de IA', impressoras: 'Impressoras', configuracoes: 'Configurações',
        perfil: 'Meu perfil', lancamentos: 'Lançamentos', novo_lancamento: 'Novo lançamento', gestao_mesas_pedidos: 'Mesas',
        FecharPedido: 'Fechar pedido', fechar_pedido: 'Fechar pedido', notas_fiscais: 'Notas fiscais', delivery_mapa: 'Entregas'
    };
    var ABAS = [
        { v: 'dashboard', t: 'Início', i: 'ph-squares-four' },
        { v: 'pedidos', t: 'Pedidos', i: 'ph-receipt' },
        { v: 'delivery', t: 'Delivery', i: 'ph-moped' },
        { v: 'financeiro', t: 'Caixa', i: 'ph-coins', filhas: ['novo_lancamento', 'lancamentos'] }
    ];

    function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
    function guardar(k, v) { try { sessionStorage.setItem(k, v); } catch (e) { } }
    function ler(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }
    function vibrar(ms) { try { if (navigator.vibrate) navigator.vibrate(ms || 8); } catch (e) { } }
    function viewDe(href) { try { return new URL(href, location.href).searchParams.get('view'); } catch (e) { return null; } }

    // ---------- fontes de dados: o menu lateral desta tela (ou a cópia guardada de outra tela) ----------
    var nav = document.querySelector('#sidebar .ds-nav');
    var foot = document.querySelector('#sidebar .sidebar-foot');
    var marca = document.querySelector('#sidebar .sidebar-brand');
    var dados = { nav: null, user: null, out: null, nome: '', sub: '', logo: '' };
    if (nav) {
        dados.nav = nav.innerHTML;
        var u = foot && foot.querySelector('.foot-user'), o = foot && foot.querySelector('.foot-out');
        dados.user = u ? u.outerHTML : ''; dados.out = o ? o.outerHTML : '';
        dados.nome = marca ? (marca.querySelector('.brand-text b') || {}).textContent || '' : '';
        var img = marca && marca.querySelector('.brand-icon img');
        dados.logo = img ? img.getAttribute('src') : '';
        guardar('am_menu', JSON.stringify(dados));
    } else {
        try { var c = JSON.parse(ler('am_menu') || 'null'); if (c) dados = c; } catch (e) { }
    }
    var temMenu = !!dados.nav;

    var raiz = el('div'); raiz.innerHTML = dados.nav || '';
    function disponivel(v) { return !!raiz.querySelector('a[href*="view=' + v + '"]'); }
    function badgeDe(v) { var b = raiz.querySelector('a[href*="view=' + v + '"] .nav-badge'); return b ? b.textContent.trim() : ''; }

    // ---------- título ----------
    function tituloDaTela() {
        if (TITULOS[view]) return TITULOS[view];
        var h = document.querySelector('.main-content .header h1, .main-content .header h2, .main-content h1, .main-content h2');
        var t = h ? h.textContent.replace(/\s+/g, ' ').trim() : '';
        if (!t) t = (document.title || '').split(/ [-|·–] /)[0].trim();
        return t || 'Divino Delivery';
    }

    // ---------- é uma tela "raiz" (do menu) ou uma tela de dentro? ----------
    var viewsDoMenu = {};
    [].forEach.call(raiz.querySelectorAll('a[href*="view="]'), function (a) { var v = viewDe(a.getAttribute('href')); if (v) viewsDoMenu[v] = 1; });
    viewsDoMenu.dashboard = 1;
    var ehRaiz = !!viewsDoMenu[view] || !temMenu && ABAS.some(function (a) { return a.v === view; });

    // ---------- barra de cima ----------
    var barra = el('header', 'am-bar'); barra.setAttribute('role', 'banner');
    var esquerda;
    if (ehRaiz) {
        esquerda = el('span', 'am-logo', dados.logo ? '<img src="' + dados.logo.replace(/"/g, '&quot;') + '" alt="" onerror="this.remove()"><i class="ph-bold ph-fork-knife"></i>' : '<i class="ph-bold ph-fork-knife"></i>');
        if (dados.logo) esquerda.querySelector('i').style.cssText = 'position:absolute;z-index:-1';
        esquerda.style.position = 'relative';
    } else {
        esquerda = el('button', 'am-icon', '<i class="ph-bold ph-caret-left"></i>'); esquerda.type = 'button'; esquerda.setAttribute('aria-label', 'Voltar');
        esquerda.addEventListener('click', function () {
            vibrar();
            if (history.length > 1 && document.referrer && document.referrer.indexOf(location.host) !== -1) history.back();
            else location.href = 'index.php?view=dashboard';
        });
    }
    var titulo = el('div', 'am-bar-title'); titulo.setAttribute('role', 'heading'); titulo.setAttribute('aria-level', '1');
    var atualizar = el('button', 'am-icon', '<i class="ph-bold ph-arrows-clockwise"></i>'); atualizar.type = 'button'; atualizar.setAttribute('aria-label', 'Atualizar');
    atualizar.addEventListener('click', function () { vibrar(); atualizar.classList.add('am-spin'); setTimeout(function () { location.reload(); }, 120); });
    barra.appendChild(esquerda); barra.appendChild(titulo); barra.appendChild(atualizar);

    // ---------- abas de baixo ----------
    var tabs = el('nav', 'am-tabs'); tabs.setAttribute('aria-label', 'Navegação principal');
    function aba(def) {
        var ativo = view === def.v || (def.filhas && def.filhas.indexOf(view) !== -1) || (def.v === 'dashboard' && view === 'Dashboard1');
        var a = el('a', 'am-tab' + (ativo ? ' ativo' : ''));
        a.href = 'index.php?view=' + def.v; if (ativo) a.setAttribute('aria-current', 'page');
        a.innerHTML = '<i class="ph-' + (ativo ? 'fill' : 'duotone') + ' ' + def.i + '"></i><span>' + def.t + '</span>';
        var b = badgeDe(def.v); if (b) a.insertAdjacentHTML('beforeend', '<em class="am-badge">' + b + '</em>');
        a.addEventListener('click', function () { vibrar(); });
        return a;
    }
    var escolhidas = ABAS.filter(function (a) { return temMenu ? disponivel(a.v) : true; }).slice(0, 3);
    var novo = raiz.querySelector('a.nav-cta, a[href*="view=gerar_pedido"]');
    var fab = null;
    if (novo || !temMenu) {
        fab = el('a', 'am-tab am-tab-novo'); fab.href = novo ? novo.getAttribute('href') : 'index.php?view=gerar_pedido';
        fab.innerHTML = '<span class="am-fab"><i class="ph-bold ph-plus"></i></span><small>Novo</small>';
        fab.setAttribute('aria-label', 'Novo pedido'); fab.addEventListener('click', function () { vibrar(12); });
    }
    var ordem = [];
    escolhidas.slice(0, 2).forEach(function (d) { ordem.push(aba(d)); });
    while (ordem.length < 2) ordem.push(el('span'));
    ordem.push(fab || el('span'));
    ordem.push(escolhidas[2] ? aba(escolhidas[2]) : el('span'));
    var tabsView = escolhidas.map(function (d) { return d.v; });
    var emMais = !(tabsView.indexOf(view) !== -1 || escolhidas.some(function (d) { return d.filhas && d.filhas.indexOf(view) !== -1; }));
    var mais = el('button', 'am-tab' + (emMais ? ' ativo' : ''), '<i class="ph-' + (emMais ? 'fill' : 'duotone') + ' ph-dots-nine"></i><span>Mais</span>');
    mais.type = 'button'; mais.setAttribute('aria-haspopup', 'dialog'); mais.setAttribute('aria-expanded', 'false');
    ordem.push(mais);
    ordem.forEach(function (n) { tabs.appendChild(n); });

    // ---------- folha "Mais" ----------
    var fundo = el('div', 'am-backdrop');
    var folha = el('section', 'am-sheet'); folha.setAttribute('role', 'dialog'); folha.setAttribute('aria-modal', 'true'); folha.setAttribute('aria-label', 'Menu');
    var alca = el('div', 'am-handle');
    var corpo = el('div', 'am-sheet-corpo');
    var perfil = el('div', 'am-perfil');
    perfil.innerHTML = '<span class="am-logo" style="position:relative">' + (dados.logo ? '<img src="' + dados.logo.replace(/"/g, '&quot;') + '" alt="" onerror="this.remove()">' : '<i class="ph-bold ph-fork-knife"></i>') + '</span><div><b></b><small>Gestão do restaurante</small></div>';
    perfil.querySelector('b').textContent = dados.nome || 'Divino Delivery';
    corpo.appendChild(perfil);
    if (temMenu) {
        var menu = el('nav', 'ds-nav'); menu.innerHTML = dados.nav;
        [].forEach.call(menu.querySelectorAll('[id]'), function (n) { n.removeAttribute('id'); });
        [].forEach.call(menu.querySelectorAll('.nav-group'), function (g) {
            var grade = el('div', 'am-grade');
            [].slice.call(g.querySelectorAll('.nav-link')).forEach(function (l) { grade.appendChild(l); });
            g.appendChild(grade);
        });
        [].forEach.call(menu.querySelectorAll('a'), function (a) { a.addEventListener('click', function () { vibrar(); }); });
        corpo.appendChild(menu);
        if (dados.user || dados.out) {
            var rod = el('div', 'nav-group'); rod.innerHTML = '<p class="nav-group-title"><span>Conta</span></p>';
            var grade2 = el('div', 'am-grade');
            var tmp = el('div'); tmp.innerHTML = dados.user + dados.out;
            var us = tmp.querySelector('.foot-user'), sair = tmp.querySelector('.foot-out');
            if (us) { var nome = (us.querySelector('.foot-name b') || {}).textContent || 'Minha conta'; var l1 = el('a', 'nav-link'); l1.href = us.getAttribute('href') || '#'; l1.innerHTML = '<i class="ph-duotone ph-user-circle"></i><span></span>'; l1.querySelector('span').textContent = nome; grade2.appendChild(l1); }
            if (sair) { var l2 = el('a', 'nav-link'); l2.href = sair.getAttribute('href'); l2.innerHTML = '<i class="ph-duotone ph-sign-out"></i><span>Sair</span>'; grade2.appendChild(l2); }
            rod.appendChild(grade2); corpo.appendChild(rod);
        }
    }
    folha.appendChild(alca); folha.appendChild(corpo);

    var abertaFolha = false, empilhou = false;
    function abrirFolha() {
        if (abertaFolha) return; abertaFolha = true; vibrar();
        fundo.classList.add('aberto'); folha.classList.add('aberto'); mais.setAttribute('aria-expanded', 'true');
        try { history.pushState({ am: 'folha' }, ''); empilhou = true; } catch (e) { }
    }
    function fecharFolha(doBotaoVoltar) {
        if (!abertaFolha) return; abertaFolha = false;
        fundo.classList.remove('aberto'); folha.classList.remove('aberto'); folha.style.transform = ''; mais.setAttribute('aria-expanded', 'false');
        if (empilhou && !doBotaoVoltar) { empilhou = false; try { history.back(); } catch (e) { } } else empilhou = false;
    }
    mais.addEventListener('click', function () { abertaFolha ? fecharFolha() : abrirFolha(); });
    fundo.addEventListener('click', function () { fecharFolha(); });
    window.addEventListener('popstate', function () { if (abertaFolha) fecharFolha(true); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') fecharFolha(); });

    // arrastar a folha para baixo fecha
    (function () {
        var y0 = null, dy = 0;
        alca.addEventListener('touchstart', function (e) { y0 = e.touches[0].clientY; dy = 0; folha.classList.add('arrastando'); }, { passive: true });
        alca.addEventListener('touchmove', function (e) { if (y0 == null) return; dy = Math.max(0, e.touches[0].clientY - y0); folha.style.transform = 'translateY(' + dy + 'px)'; }, { passive: true });
        alca.addEventListener('touchend', function () { folha.classList.remove('arrastando'); if (y0 != null && dy > 90) fecharFolha(); else folha.style.transform = ''; y0 = null; });
    })();

    // ---------- tabelas -> cartões ----------
    function rotular(tabela) {
        if (tabela.classList.contains('am-manter')) return;
        var cab = tabela.querySelectorAll('thead tr:last-child th');
        var nomes = [].map.call(cab, function (th) { return th.textContent.replace(/\s+/g, ' ').trim(); });
        if (nomes.length < 3) return;
        tabela.classList.add('am-cards');
        [].forEach.call(tabela.querySelectorAll('tbody tr'), function (tr) {
            var i = 0;
            [].forEach.call(tr.children, function (td) {
                if (td.tagName !== 'TD' && td.tagName !== 'TH') return;
                var span = parseInt(td.getAttribute('colspan') || '1', 10) || 1;
                if (td.getAttribute('data-label') == null) td.setAttribute('data-label', span > 1 ? '' : (nomes[i] || ''));
                if (i === 0 && span === 1 && !td.classList.contains('am-titulo')) td.classList.add('am-titulo');
                i += span;
            });
        });
    }
    function todasTabelas(rootNode) { [].forEach.call((rootNode || document).querySelectorAll('table'), rotular); }
    var agenda = null;
    var obs = new MutationObserver(function () { clearTimeout(agenda); agenda = setTimeout(function () { todasTabelas(); }, 80); });

    // ---------- iniciar ----------
    function iniciar() {
        titulo.textContent = tituloDaTela();
        document.body.appendChild(barra); document.body.appendChild(tabs); document.body.appendChild(fundo); document.body.appendChild(folha);
        document.body.classList.add('am-pronto');
        todasTabelas();
        obs.observe(document.body, { childList: true, subtree: true });
        // permite que a tela troque o título (ex.: AM.titulo('Mesa 5'))
        window.AM = { titulo: function (t) { titulo.textContent = t; }, fecharMenu: fecharFolha };
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar); else iniciar();
})();
