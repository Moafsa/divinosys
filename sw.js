/* Service worker do Divino Delivery: abre rápido, guarda a tela de Novo Pedido e a Central de Impressão para funcionarem sem internet. */
const VERSAO = 'v1';
const C_LIB = 'lib-' + VERSAO;       // CSS, JS, fontes e imagens
const C_PAG = 'paginas-' + VERSAO;   // últimas telas que abrem sem internet
const OFFLINE_URL = 'offline.html';
const HOSTS_LIB = ['cdn.jsdelivr.net', 'cdnjs.cloudflare.com', 'fonts.googleapis.com', 'fonts.gstatic.com', 'unpkg.com'];

self.addEventListener('install', (e) => {
    e.waitUntil(caches.open(C_PAG).then(c => c.add(new Request(OFFLINE_URL, { cache: 'reload' }))).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
    e.waitUntil((async () => {
        for (const k of await caches.keys()) {
            if (k !== C_LIB && k !== C_PAG) await caches.delete(k);
        }
        await self.clients.claim();
    })());
});

// Guarda a tela atual e as bibliotecas já na primeira visita (nessa hora o service worker ainda não controlava a página)
async function guardar({ pagina, urls }) {
    const lib = await caches.open(C_LIB);
    await Promise.all((urls || []).slice(0, 120).map(async (u) => {
        try {
            const alvo = new URL(u);
            const igual = alvo.origin === self.location.origin;
            if (!igual && !HOSTS_LIB.includes(alvo.hostname)) return;
            if (await lib.match(u)) return;
            let res;
            try { res = await fetch(new Request(u, { mode: igual ? 'same-origin' : 'cors' })); }
            catch (e) { res = await fetch(new Request(u, { mode: 'no-cors' })); }
            if (res && (res.ok || res.type === 'opaque')) await lib.put(u, res);
        } catch (e) { /* segue com os outros */ }
    }));
    const chave = pagina ? chavePagina(pagina) : null;
    if (chave) {
        try {
            const res = await fetch(pagina, { credentials: 'same-origin' });
            if (res.ok && !res.redirected) await (await caches.open(C_PAG)).put(chave, res);
        } catch (e) { /* sem rede agora */ }
    }
}

self.addEventListener('message', (e) => {
    const d = e.data;
    if (d === 'limpar') { e.waitUntil(caches.delete(C_PAG)); return; }
    if (d && d.tipo === 'guardar') e.waitUntil(guardar(d));
});

// Telas que ficam guardadas para abrir sem internet (a chave ignora parâmetros como ?mesa=)
function chavePagina(urlStr) {
    const u = new URL(urlStr);
    const view = u.searchParams.get('view');
    if (view === 'gerar_pedido' && !u.searchParams.get('editar')) {
        return new Request(u.origin + u.pathname + '?view=gerar_pedido');
    }
    if (view === 'central_impressao') {
        return new Request(u.origin + u.pathname + '?view=central_impressao&token=' + (u.searchParams.get('token') || ''));
    }
    return null;
}

async function navegar(req) {
    const chave = chavePagina(req.url);
    try {
        const res = await fetch(req);
        // o servidor mandou redirecionar (ex.: sessão expirou e vai para o login): respeita, nunca mostra a tela guardada
        if (res.type === 'opaqueredirect' || res.redirected) return res;
        if (chave && res.ok && res.type === 'basic') {
            const copia = res.clone();
            caches.open(C_PAG).then(c => c.put(chave, copia));
        }
        // servidor com defeito (ex.: reiniciando): mostra a última tela guardada
        if (chave && res.status >= 500) {
            const guardada = await caches.match(chave, { cacheName: C_PAG });
            if (guardada) return guardada;
        }
        return res;
    } catch (e) {
        if (chave) {
            const guardada = await caches.match(chave, { cacheName: C_PAG });
            if (guardada) return guardada;
        }
        return (await caches.match(OFFLINE_URL)) || Response.error();
    }
}

async function velhoEAtualiza(req) {
    const cache = await caches.open(C_LIB);
    const guardado = await cache.match(req);
    const rede = fetch(req).then(res => {
        if (res && (res.ok || res.type === 'opaque')) cache.put(req, res.clone());
        return res;
    }).catch(() => guardado);
    return guardado || rede;
}

self.addEventListener('fetch', (e) => {
    const req = e.request;
    if (req.method !== 'GET') return;
    const url = new URL(req.url);
    const mesmaOrigem = url.origin === self.location.origin;

    if (mesmaOrigem && url.pathname.includes('/mvc/ajax/')) return;   // dados ao vivo: nunca guardar
    if (mesmaOrigem && url.pathname.endsWith('/sw.js')) return;
    if (req.mode === 'navigate') {
        e.respondWith(navegar(req));
        return;
    }
    const estatico = mesmaOrigem
        ? (/\/assets\//.test(url.pathname) || /\.(css|js|png|jpe?g|svg|webp|woff2?|ico|webmanifest)$/.test(url.pathname))
        : HOSTS_LIB.includes(url.hostname);
    if (estatico) e.respondWith(velhoEAtualiza(req));
});
