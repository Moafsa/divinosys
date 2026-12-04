/* Divino Delivery como aplicativo: instalação, abertura sem internet e pedidos guardados no computador (desktop). */
(function () {
    'use strict';

    const url = (p) => new URL(p, document.baseURI).href;

    /* ---------- aplicativo instalável ---------- */
    if (!document.querySelector('link[rel="manifest"]')) {
        const l = document.createElement('link');
        l.rel = 'manifest';
        l.href = url('manifest.webmanifest');
        document.head.appendChild(l);
    }
    if ('serviceWorker' in navigator) {
        const jaControlada = !!navigator.serviceWorker.controller;
        window.addEventListener('load', () => {
            navigator.serviceWorker.register(url('sw.js')).catch(() => {});
            // pede ao service worker para guardar esta tela e as bibliotecas (a página só vira "controlada" na visita seguinte)
            navigator.serviceWorker.ready.then((reg) => {
                setTimeout(() => {
                    if (!reg.active) return;
                    const urls = performance.getEntriesByType('resource').map(r => r.name).filter(u => u.indexOf('/mvc/ajax/') === -1);
                    reg.active.postMessage({ tipo: 'guardar', pagina: jaControlada ? null : location.href, urls: urls });
                }, 2500);
            }).catch(() => {});
        });
    }
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        window.__pwaInstalar = e;
        document.dispatchEvent(new CustomEvent('pwa-pode-instalar'));
    });
    /* item "Instalar aplicativo" no menu lateral */
    const emApp = () => (window.matchMedia && matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    const ehWindows = () => /Windows/i.test(navigator.userAgent);
    function itemInstalar() {
        if (emApp() || document.getElementById('pwa-instalar')) return;
        const nav = document.querySelector('#sidebar nav.nav');
        if (!nav) return;
        if (!window.__pwaInstalar && !ehWindows()) return;   // sem como instalar aqui
        const a = document.createElement('a');
        a.id = 'pwa-instalar';
        a.className = 'nav-link';
        a.href = '#';
        a.setAttribute('data-tooltip', 'Instalar aplicativo');
        a.innerHTML = '<i class="fas fa-download"></i><span>Instalar aplicativo</span>';
        a.addEventListener('click', async (e) => {
            e.preventDefault();
            if (window.__pwaInstalar) { await window.instalarApp(); a.remove(); return; }
            window.location.href = url('instalar_sistema.php');   // Windows: baixa o instalador do atalho
        });
        nav.appendChild(a);
    }
    document.addEventListener('pwa-pode-instalar', itemInstalar);
    window.addEventListener('appinstalled', () => document.getElementById('pwa-instalar')?.remove());
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', itemInstalar); else itemInstalar();

    window.instalarApp = async function () {
        if (!window.__pwaInstalar) return false;
        window.__pwaInstalar.prompt();
        const r = await window.__pwaInstalar.userChoice;
        window.__pwaInstalar = null;
        return r.outcome === 'accepted';
    };

    /* ---------- pedidos guardados sem internet ---------- */
    const DB_NOME = 'divinosys-offline';
    const LOJA = 'pedidos';

    function abrirDb() {
        return new Promise((resolve, reject) => {
            const r = indexedDB.open(DB_NOME, 1);
            r.onupgradeneeded = () => r.result.createObjectStore(LOJA, { keyPath: 'uuid' });
            r.onsuccess = () => resolve(r.result);
            r.onerror = () => reject(r.error);
        });
    }
    function pedir(modo, fn) {
        return abrirDb().then(db => new Promise((resolve, reject) => {
            const t = db.transaction(LOJA, modo);
            const req = fn(t.objectStore(LOJA));
            t.oncomplete = () => { db.close(); resolve(req && 'result' in req ? req.result : undefined); };
            t.onerror = () => { db.close(); reject(t.error); };
        }));
    }
    const listar = () => pedir('readonly', l => l.getAll()).then(r => (r || []).sort((a, b) => a.criadoEm - b.criadoEm));
    const gravar = (item) => pedir('readwrite', l => l.put(item));
    const apagar = (uuid) => pedir('readwrite', l => l.delete(uuid));

    function novoUuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        return 'p-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
    }

    const esc = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let sincronizando = false;

    async function enfileirar({ uuid, campos, rotulo, impressoLocal }) {
        await gravar({ uuid: uuid || novoUuid(), campos, rotulo, impressoLocal: !!impressoLocal, criadoEm: Date.now(), tentativas: 0, erro: null, parado: false });
        await atualizarAviso();
        setTimeout(sincronizar, 1500);
    }

    /** Envia os pedidos guardados, um por vez, na ordem em que foram feitos. */
    async function sincronizar(forcar) {
        if (sincronizando || !navigator.onLine) return { enviados: 0 };
        sincronizando = true;
        let enviados = 0;
        try {
            for (const item of await listar()) {
                if (item.parado && !forcar) continue;
                const corpo = new URLSearchParams(item.campos);
                corpo.set('client_uuid', item.uuid);
                if (item.impressoLocal) corpo.set('impresso_local', '1');

                let resp;
                try {
                    resp = await fetch(url('index.php?action=pedidos'), {
                        method: 'POST',
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: corpo
                    });
                } catch (e) { break; }   // sem rede: tenta de novo mais tarde

                let dados;
                try { dados = await resp.json(); } catch (e) {
                    item.erro = resp.status >= 500 ? 'Servidor indisponível, tentando de novo' : 'Sessão expirada: entre no sistema novamente para enviar';
                    item.tentativas++;
                    await gravar(item);
                    break;
                }
                if (dados.success) {
                    await apagar(item.uuid);
                    enviados++;
                } else {
                    item.erro = dados.message || 'O servidor recusou o pedido';
                    item.parado = true;   // erro de negócio: precisa de uma pessoa olhar
                    item.tentativas++;
                    await gravar(item);
                }
            }
        } finally {
            sincronizando = false;
        }
        await atualizarAviso();
        if (enviados) {
            mostrarAviso(enviados === 1 ? '1 pedido guardado foi enviado' : enviados + ' pedidos guardados foram enviados', 'ok');
            document.dispatchEvent(new CustomEvent('pedidos-offline-enviados', { detail: { enviados } }));
        }
        return { enviados };
    }

    /* ---------- avisos na tela ---------- */
    function estilos() {
        if (document.getElementById('pwa-estilos')) return;
        const s = document.createElement('style');
        s.id = 'pwa-estilos';
        s.textContent = `
            #pwa-fila { position: fixed; left: 16px; bottom: 16px; z-index: 99990; display: flex; align-items: center; gap: 10px; max-width: min(92vw, 460px); padding: 11px 16px; border-radius: 14px; font: 600 .85rem 'Segoe UI', system-ui, sans-serif; color: #fff; background: #b45309; box-shadow: 0 10px 28px rgba(0,0,0,.28); cursor: pointer; }
            #pwa-fila.sem-internet { background: #3f352d; }
            #pwa-fila.erro { background: #b91c1c; }
            #pwa-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); z-index: 99995; padding: 11px 18px; border-radius: 14px; font: 600 .88rem 'Segoe UI', system-ui, sans-serif; color: #fff; background: #15803d; box-shadow: 0 10px 28px rgba(0,0,0,.28); }
            #pwa-painel { position: fixed; inset: 0; z-index: 99996; background: rgba(8,10,16,.55); display: flex; align-items: center; justify-content: center; padding: 16px; font-family: 'Segoe UI', system-ui, sans-serif; }
            #pwa-painel .caixa { width: 100%; max-width: 520px; max-height: 80vh; overflow: auto; background: #fff; color: #0f1115; border-radius: 20px; padding: 22px; box-shadow: 0 24px 60px rgba(0,0,0,.35); }
            #pwa-painel h3 { margin: 0 0 4px; font-size: 1.15rem; }
            #pwa-painel p.sub { margin: 0 0 14px; color: #7a6f66; font-size: .85rem; }
            #pwa-painel .item { display: flex; align-items: center; gap: 10px; padding: 11px 0; border-top: 1px solid #eceef2; }
            #pwa-painel .item .t { flex: 1; min-width: 0; font-size: .9rem; }
            #pwa-painel .item small { display: block; color: #7a6f66; }
            #pwa-painel .item small.e { color: #b91c1c; }
            #pwa-painel button { font-weight: 600; font-size: .85rem; font-family: inherit; border: 0; border-radius: 10px; padding: 9px 14px; cursor: pointer; background: #e9ebf0; color: #0f1115; }
            #pwa-painel button.p { background: #d9480f; color: #fff; }
            #pwa-painel button.d { background: #fee2e2; color: #b91c1c; }
            #pwa-painel .rodape { display: flex; gap: 8px; justify-content: flex-end; margin-top: 14px; }
        `;
        document.head.appendChild(s);
    }

    function mostrarAviso(texto, tipo) {
        estilos();
        document.getElementById('pwa-toast')?.remove();
        const t = document.createElement('div');
        t.id = 'pwa-toast';
        t.textContent = texto;
        if (tipo === 'erro') t.style.background = '#b91c1c';
        document.body.appendChild(t);
        setTimeout(() => t.remove(), 4000);
    }

    async function atualizarAviso() {
        let itens = [];
        try { itens = await listar(); } catch (e) {}
        let el = document.getElementById('pwa-fila');
        const offline = !navigator.onLine;
        if (!itens.length && !offline) { el && el.remove(); return; }
        estilos();
        if (!el) {
            el = document.createElement('div');
            el.id = 'pwa-fila';
            el.addEventListener('click', abrirPainel);
            document.body.appendChild(el);
        }
        const comErro = itens.some(i => i.erro);
        el.className = itens.length ? (comErro ? 'erro' : '') : 'sem-internet';
        const movel = window.innerWidth <= 768;
        if (itens.length) {
            el.innerHTML = '<span>&#9201;</span><span>' + itens.length + (itens.length === 1 ? ' pedido aguardando envio' : ' pedidos aguardando envio') + (offline ? ' &middot; sem internet' : '') + '</span>';
        } else {
            el.innerHTML = '<span>&#128225;</span><span>Sem internet' + (movel ? '' : ' &middot; pedidos novos ficam guardados e são enviados sozinhos') + '</span>';
        }
    }

    async function abrirPainel() {
        const itens = await listar();
        if (!itens.length) return;
        estilos();
        document.getElementById('pwa-painel')?.remove();
        const p = document.createElement('div');
        p.id = 'pwa-painel';
        p.innerHTML = '<div class="caixa"><h3>Pedidos aguardando envio</h3><p class="sub">Eles estão salvos neste computador e serão enviados sozinhos quando houver internet e login ativo.</p>' +
            itens.map(i => '<div class="item"><div class="t"><b>' + esc(i.rotulo || 'Pedido') + '</b><small>' + new Date(i.criadoEm).toLocaleString('pt-BR') + '</small>' +
                (i.erro ? '<small class="e">' + esc(i.erro) + '</small>' : '') + '</div><button class="d" data-descartar="' + esc(i.uuid) + '">Descartar</button></div>').join('') +
            '<div class="rodape"><button data-fechar>Fechar</button><button class="p" data-enviar>Enviar agora</button></div></div>';
        document.body.appendChild(p);
        p.addEventListener('click', async (e) => {
            if (e.target === p || e.target.closest('[data-fechar]')) { p.remove(); return; }
            const d = e.target.closest('[data-descartar]');
            if (d) {
                if (confirm('Descartar este pedido? Ele NÃO será enviado.')) { await apagar(d.dataset.descartar); p.remove(); await atualizarAviso(); abrirPainel(); }
                return;
            }
            if (e.target.closest('[data-enviar]')) {
                if (!navigator.onLine) { mostrarAviso('Ainda sem internet. Tente de novo em instantes.', 'erro'); return; }
                p.remove();
                await sincronizar(true);
            }
        });
    }

    window.PedidoOffline = { enfileirar, sincronizar, listar, contar: () => listar().then(l => l.length), novoUuid };

    window.addEventListener('online', () => { atualizarAviso(); sincronizar(); });
    window.addEventListener('offline', atualizarAviso);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) sincronizar(); });
    window.addEventListener('load', () => { atualizarAviso(); setTimeout(sincronizar, 2000); });
    setInterval(() => { if (navigator.onLine) sincronizar(); }, 15000);
})();
