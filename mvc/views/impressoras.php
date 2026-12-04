<?php
$config = \System\Config::getInstance();
$session = \System\Session::getInstance();
$router = \System\Router::getInstance();
$db = \System\Database::getInstance();

$context = \System\TenantHelper::ensureTenantContext();
$tenant = $context['tenant'];
$filial = $context['filial'];
$user = $session->getUser();
\System\ImpressaoHelper::garantirTabelas($db);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Impressoras - <?php echo $config->get('app.name'); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="assets/css/sidebar.css" rel="stylesheet">
    <style>
        :root { --primary-color: <?php echo htmlspecialchars($tenant['cor_primaria'] ?? '#6f42c1'); ?>; }
        body { background-color: #f4f5f8; font-family: 'Segoe UI', system-ui, sans-serif; }
        .main-content { padding: 2rem; }
        .page-header { background: #fff; border-radius: 15px; padding: 1.5rem; box-shadow: 0 5px 15px rgba(0,0,0,.08); margin-bottom: 1.25rem; }
        .btn-primary { background: var(--primary-color); border-color: var(--primary-color); }
        .btn-primary:hover { background: var(--primary-color); border-color: var(--primary-color); opacity: .9; }
        .imp-card { background: #fff; border-radius: 16px; padding: 1.25rem; box-shadow: 0 4px 14px rgba(0,0,0,.07); height: 100%; display: flex; flex-direction: column; gap: .6rem; }
        .imp-card.inativa { opacity: .6; }
        .imp-nome { font-size: 1.1rem; font-weight: 800; display: flex; align-items: center; gap: .5rem; }
        .pill { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: .75rem; font-weight: 700; }
        .pill.on { background: #dcfce7; color: #166534; } .pill.off { background: #e5e7eb; color: #4b5563; }
        .pill.on::before, .pill.off::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
        .meta { font-size: .85rem; color: #6b7280; display: flex; flex-direction: column; gap: 3px; }
        .meta i { width: 18px; color: #9aa2af; }
        .imp-acoes { margin-top: auto; display: flex; flex-wrap: wrap; gap: .4rem; padding-top: .5rem; }
        .tabela { background: #fff; border-radius: 16px; box-shadow: 0 4px 14px rgba(0,0,0,.07); overflow: hidden; }
        .cat-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .25rem .75rem; max-height: 200px; overflow-y: auto; padding: .5rem; border: 1px solid #e5e7eb; border-radius: 10px; }
        code.cmd { display: block; padding: .75rem; border-radius: 10px; background: #0f172a; color: #e2e8f0; font-size: .78rem; word-break: break-all; user-select: all; }
        @media (max-width: 768px) { .main-content { padding: 1rem; } }
    </style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <?php include __DIR__ . '/components/sidebar.php'; ?>
        <div class="main-content expanded">
            <div class="content-wrapper">
                <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <h2 class="mb-1"><i class="fas fa-print me-2"></i>Impressoras</h2>
                        <p class="text-muted mb-0">Os pedidos, de qualquer lugar (celular, balcão, cardápio online), são impressos automaticamente na impressora que você configurar aqui.</p>
                    </div>
                    <button class="btn btn-primary" onclick="abrirEdicao()"><i class="fas fa-plus me-1"></i> Nova impressora</button>
                </div>

                <div class="alert alert-light border small">
                    <i class="fas fa-circle-info me-1 text-primary"></i>
                    Cada impressora tem uma <b>Central de Impressão</b>: uma janela do Chrome, aberta no computador onde a impressora está ligada. Use uma impressora por computador (cozinha, balcão, bar...). Clique em <b>Conectar</b> para ver o passo a passo.
                </div>

                <div class="row g-3" id="cards"></div>

                <h5 class="mt-4 mb-2">Últimos envios</h5>
                <div class="tabela">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light"><tr><th>Hora</th><th>Impressora</th><th>Pedido</th><th>Tipo</th><th>Situação</th><th></th></tr></thead>
                        <tbody id="fila"><tr><td colspan="6" class="text-center text-muted py-4">Nenhum envio ainda.</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Editar -->
<div class="modal fade" id="modalImp" tabindex="-1">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="modalImpTitulo">Nova impressora</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <input type="hidden" id="impId">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Nome</label>
                    <input type="text" class="form-control" id="impNome" placeholder="Ex.: Cozinha, Balcão, Bar" maxlength="80">
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-semibold">Largura do papel</label>
                        <select class="form-select" id="impLargura"><option value="80">80 mm</option><option value="58">58 mm</option></select>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold">Vias por pedido</label>
                        <input type="number" class="form-control" id="impVias" min="1" max="5" value="1">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Modelo do cupom</label>
                    <div class="form-check"><input class="form-check-input" type="radio" name="impModelo" id="modeloCompleto" value="completo" checked><label class="form-check-label" for="modeloCompleto"><b>Cupom completo</b> <span class="text-muted small">- com preços e total (balcão, caixa)</span></label></div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="impModelo" id="modeloCozinha" value="cozinha"><label class="form-check-label" for="modeloCozinha"><b>Cozinha</b> <span class="text-muted small">- sem preços, letras grandes</span></label></div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Tipos de pedido que imprime</label>
                    <div class="d-flex flex-wrap gap-3">
                        <div class="form-check"><input class="form-check-input tipo-chk" type="checkbox" id="tipoMesa" value="mesa" checked><label class="form-check-label" for="tipoMesa">Mesa / Comanda</label></div>
                        <div class="form-check"><input class="form-check-input tipo-chk" type="checkbox" id="tipoDelivery" value="delivery" checked><label class="form-check-label" for="tipoDelivery">Delivery</label></div>
                        <div class="form-check"><input class="form-check-input tipo-chk" type="checkbox" id="tipoRetirada" value="retirada" checked><label class="form-check-label" for="tipoRetirada">Retirada</label></div>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">O que imprime</label>
                    <div class="form-check"><input class="form-check-input" type="radio" name="impCats" id="catsTodas" value="todas" checked><label class="form-check-label" for="catsTodas">Todos os itens do pedido</label></div>
                    <div class="form-check mb-2"><input class="form-check-input" type="radio" name="impCats" id="catsEscolher" value="escolher"><label class="form-check-label" for="catsEscolher">Só itens destas categorias <span class="text-muted small">(ex.: Bebidas no bar)</span></label></div>
                    <div class="cat-grid" id="catGrid" style="display:none"></div>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="impAtiva" checked><label class="form-check-label" for="impAtiva">Impressora ativa</label>
                </div>
            </div>
            <div class="modal-footer"><button class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="impSalvar">Salvar</button></div>
        </div>
    </div>
</div>

<!-- Conectar -->
<div class="modal fade" id="modalConectar" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Conectar: <span id="conNome"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <div class="p-3 mb-3 rounded-3" style="background:#eef2ff">
                    <b><i class="fas fa-wand-magic-sparkles me-1"></i> Jeito mais fácil (Windows)</b>
                    <p class="small text-muted mb-2">Baixe e abra o instalador no computador da impressora. Ele <b>lista as impressoras do computador para você escolher qual será usada</b>, cria o atalho na Área de Trabalho <b>e</b> na inicialização do Windows, já com o link desta impressora e a impressão sem janela de confirmação, e cria o atalho <b>Trocar impressora</b> para mudar depois. A impressora escolhida é ativada toda vez que a Central abre; basta ligar o computador.</p>
                    <a class="btn btn-primary btn-sm" id="conInstalador"><i class="fas fa-download me-1"></i> Baixar instalador (.bat)</a>
                    <p class="small text-muted mt-2 mb-0"><b>Atenção:</b> este instalador cria só o atalho da <b>impressão</b>. Para ter o <b>sistema inteiro</b> como aplicativo neste computador (Novo Pedido, Pedidos etc., inclusive sem internet), use <a href="instalar_sistema.php">Instalar o Divino Delivery neste computador</a> ou o item <b>Instalar aplicativo</b> do menu lateral.</p>
                </div>
                <p class="text-muted">Ou, passo a passo, no computador onde a impressora está ligada:</p>
                <ol class="mb-3">
                    <li class="mb-2"><b>Deixe a impressora como padrão do Windows</b> (Configurações &gt; Impressoras). <span class="text-muted small">O instalador (.bat) faz isso sozinho depois que você escolhe a impressora.</span></li>
                    <li class="mb-2"><b>Abra a Central de Impressão</b> e deixe a janela aberta:
                        <div class="input-group mt-1"><input type="text" class="form-control" id="conLink" readonly><button class="btn btn-outline-secondary" onclick="copiar('conLink')"><i class="fas fa-copy"></i></button><a class="btn btn-primary" id="conAbrir" target="_blank" rel="noopener">Abrir agora</a></div>
                    </li>
                    <li class="mb-2"><b>Para imprimir sem a janela de confirmação</b>, crie um atalho do Chrome (clique direito &gt; Novo &gt; Atalho) com este destino e use sempre ele:
                        <code class="cmd mt-1" id="conCmd"></code>
                        <small class="text-muted">O parâmetro vale só para essa janela; o Chrome normal, onde você usa o sistema, não muda.</small>
                    </li>
                    <li><b>Faça um teste:</b> <button class="btn btn-sm btn-outline-primary" id="conTeste"><i class="fas fa-vial me-1"></i> Enviar cupom de teste</button></li>
                </ol>
                <div class="alert alert-warning small mb-0"><i class="fas fa-triangle-exclamation me-1"></i> Este link é a chave da impressora. Se alguém de fora o conhecer, pode ver os pedidos. <a href="#" id="conNovo">Gerar um link novo</a> invalida o antigo (você precisará abrir a Central de novo).</div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/sidebar.js"></script>
<script>
(function () {
    const API = 'mvc/ajax/impressao.php';
    const $ = (id) => document.getElementById(id);
    const esc = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let impressoras = [], categorias = [], atual = null;

    async function api(action, dados = {}) {
        const fd = new FormData(); fd.append('action', action);
        Object.entries(dados).forEach(([k, v]) => fd.append(k, v));
        const r = await fetch(API, { method: 'POST', body: fd });
        const d = await r.json();
        if (!d.success) throw new Error(d.message || 'Erro');
        return d;
    }
    const linkDa = (imp) => new URL('index.php?view=central_impressao&token=' + imp.token, location.href).href;
    const comandoDa = (imp) => '"C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe" --app="' + linkDa(imp) + '" --kiosk-printing --user-data-dir="C:\\ChromeImpressao"';
    window.copiar = (id) => { const el = $(id); el.select(); document.execCommand('copy'); };

    function resumoTipos(t) { return t === null ? 'Todos os tipos de pedido' : t.map(x => ({ mesa: 'Mesa/Comanda', delivery: 'Delivery', retirada: 'Retirada' }[x])).join(', '); }

    function desenharCards() {
        if (!impressoras.length) {
            $('cards').innerHTML = '<div class="col-12"><div class="text-center text-muted py-5 bg-white rounded-4"><i class="fas fa-print fa-3x mb-3"></i><p class="mb-1 fw-semibold">Nenhuma impressora cadastrada</p><small>Clique em "Nova impressora" para começar.</small></div></div>';
            return;
        }
        $('cards').innerHTML = impressoras.map(i => `
            <div class="col-md-6 col-xl-4"><div class="imp-card ${i.ativa ? '' : 'inativa'}">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="imp-nome"><i class="fas fa-print text-secondary"></i> ${esc(i.nome)}</div>
                    <span class="pill ${i.online ? 'on' : 'off'}">${i.ativa ? (i.online ? 'Conectada' : 'Offline') : 'Desativada'}</span>
                </div>
                <div class="meta">
                    <span><i class="fas fa-receipt"></i> ${i.modelo === 'cozinha' ? 'Cozinha (sem preços)' : 'Cupom completo'} &middot; ${i.largura_mm} mm &middot; ${i.vias} via${i.vias > 1 ? 's' : ''}</span>
                    <span><i class="fas fa-layer-group"></i> ${i.categorias ? esc(i.categorias.join(', ')) : 'Todas as categorias'}</span>
                    <span><i class="fas fa-route"></i> ${resumoTipos(i.tipos)}</span>
                    ${i.pendentes ? `<span class="text-warning"><i class="fas fa-hourglass-half text-warning"></i> ${i.pendentes} na fila</span>` : ''}
                    ${i.com_erro ? `<span class="text-danger"><i class="fas fa-triangle-exclamation text-danger"></i> ${i.com_erro} com erro</span>` : ''}
                </div>
                <div class="imp-acoes">
                    <button class="btn btn-sm btn-primary" onclick="conectar(${i.id})"><i class="fas fa-plug me-1"></i> Conectar</button>
                    <button class="btn btn-sm btn-outline-secondary" onclick="testar(${i.id})" title="Enviar cupom de teste"><i class="fas fa-vial"></i></button>
                    <button class="btn btn-sm btn-outline-secondary" onclick="abrirEdicao(${i.id})" title="Editar"><i class="fas fa-pen"></i></button>
                    <button class="btn btn-sm btn-outline-danger" onclick="excluir(${i.id})" title="Excluir"><i class="fas fa-trash"></i></button>
                </div>
            </div></div>`).join('');
    }

    function desenharFila(fila) {
        if (!fila.length) { $('fila').innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">Nenhum envio ainda.</td></tr>'; return; }
        const cor = { pendente: 'warning text-dark', imprimindo: 'info text-dark', impresso: 'success', erro: 'danger' };
        const txt = { pendente: 'Na fila', imprimindo: 'Imprimindo', impresso: 'Impresso', erro: 'Erro' };
        $('fila').innerHTML = fila.map(f => `<tr>
            <td>${esc(String(f.created_at).slice(11, 16))}</td><td>${esc(f.impressora)}</td><td>${f.pedido_id ? '#' + f.pedido_id : '<span class="text-muted">teste</span>'}</td>
            <td>${f.tipo === 'reimpressao' ? 'Reimpressão' : (f.tipo === 'teste' ? 'Teste' : 'Novo pedido')}</td>
            <td><span class="badge bg-${cor[f.status] || 'secondary'}">${txt[f.status] || esc(f.status)}</span>${f.erro ? ` <small class="text-danger">${esc(f.erro)}</small>` : ''}</td>
            <td class="text-end"><button class="btn btn-sm btn-outline-secondary" onclick="reimprimir(${f.id})" title="Imprimir de novo"><i class="fas fa-rotate-right"></i></button></td></tr>`).join('');
    }

    async function carregar() {
        try {
            const d = await api('listar'); impressoras = d.impressoras; categorias = d.categorias; desenharCards();
            const f = await api('fila'); desenharFila(f.fila);
        } catch (e) { console.error(e); }
    }

    window.abrirEdicao = (id) => {
        const i = impressoras.find(x => x.id === id) || null;
        $('modalImpTitulo').textContent = i ? 'Editar impressora' : 'Nova impressora';
        $('impId').value = i ? i.id : '';
        $('impNome').value = i ? i.nome : '';
        $('impLargura').value = i ? i.largura_mm : 80;
        $('impVias').value = i ? i.vias : 1;
        (i && i.modelo === 'cozinha' ? $('modeloCozinha') : $('modeloCompleto')).checked = true;
        ['mesa', 'delivery', 'retirada'].forEach(t => { $('tipo' + t.charAt(0).toUpperCase() + t.slice(1)).checked = !i || i.tipos === null || i.tipos.includes(t); });
        $('catGrid').innerHTML = categorias.map(c => `<div class="form-check"><input class="form-check-input cat-chk" type="checkbox" value="${esc(c)}" id="cat_${esc(c)}"${i && i.categorias && i.categorias.includes(c) ? ' checked' : ''}><label class="form-check-label" for="cat_${esc(c)}">${esc(c)}</label></div>`).join('') || '<span class="text-muted small">Nenhuma categoria cadastrada.</span>';
        const so = !!(i && i.categorias);
        (so ? $('catsEscolher') : $('catsTodas')).checked = true;
        $('catGrid').style.display = so ? 'grid' : 'none';
        $('impAtiva').checked = i ? i.ativa : true;
        new bootstrap.Modal($('modalImp')).show();
    };
    document.querySelectorAll('input[name="impCats"]').forEach(r => r.addEventListener('change', () => { $('catGrid').style.display = $('catsEscolher').checked ? 'grid' : 'none'; }));

    $('impSalvar').addEventListener('click', async () => {
        try {
            const tipos = Array.from(document.querySelectorAll('.tipo-chk:checked')).map(x => x.value);
            const cats = $('catsEscolher').checked ? Array.from(document.querySelectorAll('.cat-chk:checked')).map(x => x.value) : null;
            if ($('catsEscolher').checked && !cats.length) throw new Error('Marque ao menos uma categoria (ou escolha "Todos os itens").');
            await api('salvar', {
                id: $('impId').value, nome: $('impNome').value, largura_mm: $('impLargura').value, vias: $('impVias').value,
                modelo: document.querySelector('input[name="impModelo"]:checked').value, tipos: JSON.stringify(tipos),
                categorias: JSON.stringify(cats), ativa: $('impAtiva').checked ? 1 : ''
            });
            bootstrap.Modal.getInstance($('modalImp')).hide();
            carregar();
        } catch (e) { alert(e.message); }
    });

    window.conectar = (id) => {
        atual = impressoras.find(x => x.id === id);
        $('conNome').textContent = atual.nome;
        $('conLink').value = linkDa(atual);
        $('conAbrir').href = linkDa(atual);
        $('conCmd').textContent = comandoDa(atual);
        $('conInstalador').href = API + '?action=baixar_instalador&id=' + atual.id;
        new bootstrap.Modal($('modalConectar')).show();
    };
    $('conTeste').addEventListener('click', async () => { try { await api('teste', { id: atual.id }); carregar(); alert('Cupom de teste enviado. Ele sai na impressora em alguns segundos, se a Central de Impressão estiver aberta.'); } catch (e) { alert(e.message); } });
    $('conNovo').addEventListener('click', async (ev) => {
        ev.preventDefault();
        if (!confirm('Gerar um link novo? A Central de Impressão que está aberta vai parar de funcionar até você abrir o novo link.')) return;
        try { const d = await api('novo_token', { id: atual.id }); atual.token = d.token; await carregar(); atual = impressoras.find(x => x.id === atual.id); $('conLink').value = linkDa(atual); $('conAbrir').href = linkDa(atual); $('conCmd').textContent = comandoDa(atual); } catch (e) { alert(e.message); }
    });

    window.testar = async (id) => { try { await api('teste', { id }); carregar(); } catch (e) { alert(e.message); } };
    window.excluir = async (id) => { if (!confirm('Excluir esta impressora e os envios dela?')) return; try { await api('excluir', { id }); carregar(); } catch (e) { alert(e.message); } };
    window.reimprimir = async (id) => { try { await api('reimprimir', { id }); carregar(); } catch (e) { alert(e.message); } };

    carregar();
    setInterval(carregar, 6000);
})();
</script>
<?php include __DIR__ . '/components/mobile_menu.php'; ?>
</body>
</html>
