// Mobile - Novo Pedido (experiência de app para garçons)
class MobilePedidoInterface {
    constructor() {
        this.currentTab = 'mesas';
        this.mesaSelecionada = null;
        this.carrinho = [];
        this.produtos = [];
        this.produtosPorId = {};
        this.mesas = [];
        this.categoriaAtiva = '';
        this.enviando = false;

        this.init();
    }

    init() {
        // O app do celular só cria pedidos novos. Ao EDITAR um pedido (?editar=ID) a tela normal é usada,
        // senão salvar criaria um segundo pedido e ainda ofereceria imprimir.
        const editando = /[?&]editar=/.test(window.location.search);
        if (window.innerWidth <= 768 && !editando) {
            this.createMobileInterface();
            document.body.classList.add('mp-ativo');

            setTimeout(() => {
                this.loadData();
                this.bindEvents();
            }, 100);
        }
    }

    esc(t) {
        return String(t == null ? '' : t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    fmt(v) {
        return parseFloat(v || 0).toFixed(2).replace('.', ',');
    }

    createMobileInterface() {
        const container = document.createElement('div');
        container.className = 'mobile-pedido-container';
        container.dataset.tab = 'mesas';
        container.innerHTML = `
            <header class="mp-appbar">
                <button type="button" class="mp-icon-btn" onclick="mobilePedido.abrirMenu()" aria-label="Menu">
                    <i class="fas fa-bars"></i>
                </button>
                <div class="mp-appbar-title">
                    <h1>Novo Pedido</h1>
                    <button type="button" class="mp-mesa-pill" id="mesa-info" onclick="mobilePedido.switchTab('mesas')">Selecione a mesa</button>
                </div>
                <button type="button" class="mp-icon-btn" onclick="mobilePedido.showCarrinhoModal()" aria-label="Ver carrinho">
                    <i class="fas fa-bag-shopping"></i>
                    <span class="mp-badge" id="mp-appbar-badge" hidden>0</span>
                </button>
            </header>

            <main class="mp-views">
                <section class="mobile-tab-content active" id="tab-mesas">
                    <div class="mp-section-head">
                        <h2 class="mp-section-title" id="mp-mesas-titulo">Qual mesa?</h2>
                        <button type="button" class="mp-btn-mini" id="mp-btn-vincular" hidden onclick="mobilePedido.abrirVincularComanda()">
                            <i class="fas fa-id-card"></i> Vincular comanda
                        </button>
                    </div>
                    <div class="mobile-mesas-grid" id="mobile-mesas-grid"></div>
                </section>

                <section class="mobile-tab-content" id="tab-produtos">
                    <div class="mp-sticky">
                        <div class="mp-search">
                            <i class="fas fa-magnifying-glass"></i>
                            <input type="search" id="mobile-search-produtos" placeholder="Buscar produtos" autocomplete="off" enterkeyhint="search">
                        </div>
                        <div class="mp-chips" id="mp-chips"></div>
                    </div>
                    <div class="mobile-produtos-grid" id="mobile-produtos-grid"></div>
                </section>

                <section class="mobile-tab-content" id="tab-cliente">
                    <h2 class="mp-section-title">Cliente</h2>
                    <div class="mp-card">
                        <label class="mp-label" for="mobile-cliente-nome">Nome</label>
                        <input type="text" id="mobile-cliente-nome" class="mp-input" placeholder="Digite o nome para buscar o cliente" autocomplete="off" data-cliente-ac data-ac-telefone="#mobile-cliente-telefone" data-ac-email="#mobile-cliente-email" data-ac-cpf="#mobile-cliente-cpf">

                        <label class="mp-label" for="mobile-cliente-telefone">Telefone</label>
                        <div class="mp-input-group">
                            <input type="tel" id="mobile-cliente-telefone" class="mp-input" placeholder="(11) 99999-9999" autocomplete="off">
                            <button type="button" class="mp-input-btn" onclick="mobilePedido.buscarClientePorTelefone()" aria-label="Buscar cliente">
                                <i class="fas fa-magnifying-glass"></i>
                            </button>
                        </div>
                        <small class="mp-hint">Digite o telefone e toque na lupa para carregar o cliente.</small>

                        <label class="mp-label" for="mobile-cliente-email">E-mail</label>
                        <input type="email" id="mobile-cliente-email" class="mp-input" placeholder="email@exemplo.com" autocomplete="off">

                        <label class="mp-label" for="mobile-cliente-cpf">CPF</label>
                        <input type="text" id="mobile-cliente-cpf" class="mp-input" placeholder="000.000.000-00" inputmode="numeric" autocomplete="off">

                        <div id="mobile-cliente-encontrado" class="mp-found" style="display: none;">
                            <i class="fas fa-circle-check"></i>
                            <span id="mobile-cliente-encontrado-texto">Cliente encontrado e carregado!</span>
                        </div>
                    </div>

                    <div class="mp-card" id="mobile-endereco-section" style="display: none;">
                        <h3 class="mp-card-title"><i class="fas fa-location-dot"></i> Endereço de entrega</h3>

                        <label class="mp-label" for="mobile-endereco-rua">Endereço *</label>
                        <input type="text" id="mobile-endereco-rua" class="mp-input" placeholder="Rua, número">

                        <label class="mp-label" for="mobile-endereco-bairro">Bairro *</label>
                        <input type="text" id="mobile-endereco-bairro" class="mp-input" placeholder="Bairro">

                        <div class="mp-grid-2">
                            <div>
                                <label class="mp-label" for="mobile-endereco-cidade">Cidade *</label>
                                <input type="text" id="mobile-endereco-cidade" class="mp-input" placeholder="Cidade">
                            </div>
                            <div>
                                <label class="mp-label" for="mobile-endereco-estado">UF *</label>
                                <input type="text" id="mobile-endereco-estado" class="mp-input" placeholder="UF" maxlength="2">
                            </div>
                        </div>

                        <label class="mp-label" for="mobile-endereco-cep">CEP</label>
                        <input type="text" id="mobile-endereco-cep" class="mp-input" placeholder="00000-000" inputmode="numeric">

                        <label class="mp-label" for="mobile-endereco-referencia">Referência</label>
                        <input type="text" id="mobile-endereco-referencia" class="mp-input" placeholder="Ponto de referência (opcional)">
                    </div>
                </section>

                <section class="mobile-tab-content" id="tab-carrinho">
                    <h2 class="mp-section-title">Seu pedido</h2>
                    <div id="mobile-carrinho-content"></div>
                </section>
            </main>

            <div class="mobile-carrinho-flutuante" id="mp-cartbar">
                <button type="button" class="mp-cart-info" onclick="mobilePedido.showCarrinhoModal()">
                    <span class="mp-cart-count" id="mobile-itens">0</span>
                    <span class="mp-cart-text"><small>Total</small><strong id="mobile-total">R$ 0,00</strong></span>
                </button>
                <button type="button" class="mp-cta" onclick="mobilePedido.finalizarPedido()">
                    Finalizar <i class="fas fa-arrow-right"></i>
                </button>
            </div>

            <nav class="mobile-tabs" aria-label="Navegação">
                <button type="button" class="mobile-tab active" data-tab="mesas">
                    <i class="fas fa-table-cells-large"></i><span>Mesas</span>
                </button>
                <button type="button" class="mobile-tab" data-tab="produtos">
                    <i class="fas fa-utensils"></i><span>Produtos</span>
                </button>
                <button type="button" class="mobile-tab" data-tab="cliente">
                    <i class="fas fa-user"></i><span>Cliente</span>
                </button>
                <button type="button" class="mobile-tab" data-tab="carrinho">
                    <i class="fas fa-bag-shopping"></i><span>Pedido</span>
                    <b class="mp-tab-badge" id="mp-tab-badge" hidden>0</b>
                </button>
            </nav>

            <div class="mobile-carrinho-modal" id="mobile-carrinho-modal">
                <div class="mp-backdrop" onclick="mobilePedido.hideCarrinhoModal()"></div>
                <div class="mobile-carrinho-content">
                    <div class="mp-handle"></div>
                    <div class="mobile-carrinho-header">
                        <h3 class="mobile-carrinho-title">Seu pedido</h3>
                        <button type="button" class="mobile-carrinho-close" onclick="mobilePedido.hideCarrinhoModal()" aria-label="Fechar">
                            <i class="fas fa-xmark"></i>
                        </button>
                    </div>
                    <div class="mp-sheet-body" id="mobile-carrinho-items"></div>
                    <div class="mp-sheet-foot" id="mp-sheet-foot">
                        <div class="mp-total-row"><span>Total</span><strong id="mp-sheet-total">R$ 0,00</strong></div>
                        <button type="button" class="mp-cta mp-cta-block" onclick="mobilePedido.finalizarPedido()">
                            Finalizar pedido <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>
            </div>

            <div class="mp-toasts" id="mp-toasts"></div>
        `;

        const originalContent = document.querySelector('.main-content');
        if (originalContent) {
            originalContent.parentNode.insertBefore(container, originalContent);
            originalContent.style.display = 'none';
        }
        this.container = container;

        const modo = this.modo();
        document.getElementById('mp-mesas-titulo').textContent = modo === 'comandas' ? 'Qual comanda?' : (modo === 'ambos' ? 'Mesa ou comanda?' : 'Qual mesa?');
        if (modo !== 'mesas') document.getElementById('mp-btn-vincular').hidden = false;
    }

    abrirMenu() {
        // O menu do sistema é a barra lateral (#sidebar). O menu antigo (#mobile-menu) é escondido pelo tema nas páginas que têm a barra.
        if (document.getElementById('sidebar') && typeof window.toggleMobileSidebar === 'function') {
            // depois do clique, senão o "fechar ao clicar fora" do sidebar.js fecha a barra no mesmo toque
            setTimeout(window.toggleMobileSidebar, 0);
            return;
        }
        if (typeof window.toggleMobileMenu === 'function') {
            window.toggleMobileMenu();
        } else {
            document.getElementById('mobile-menu-btn')?.click();
        }
    }

    loadData() {
        this.loadProdutos();

        if (window.mesasData) {
            this.mesas = window.mesasData;
            this.renderMesas();
        } else {
            this.loadMesas();
        }

        this.loadCategorias();

        this.mesaSelecionada = null;
        this.atualizarMesaPill();

        // volta de "vincular comanda": já deixa a comanda escolhida
        const pre = window.mesaPreSelecionada;
        if (pre) {
            const card = document.querySelector(`#mobile-mesas-grid [data-mesa-id="${CSS.escape(String(pre))}"]`);
            if (card) this.selecionarMesa(card.dataset.mesaId, card.dataset.mesaNome);
        }
    }

    modo() {
        return window.modoOperacao || 'mesas';
    }

    rotuloMesa() {
        return this.modo() === 'comandas' ? 'comanda' : (this.modo() === 'ambos' ? 'mesa ou comanda' : 'mesa');
    }

    atualizarMesaPill() {
        const pill = document.getElementById('mesa-info');
        if (!pill) return;
        if (this.mesaSelecionada) {
            pill.textContent = this.mesaSelecionada.id === 'delivery' ? 'Delivery' : this.mesaSelecionada.nome;
            pill.classList.add('definida');
        } else {
            pill.textContent = 'Selecione ' + (this.modo() === 'comandas' ? 'a comanda' : (this.modo() === 'ambos' ? 'mesa ou comanda' : 'a mesa'));
            pill.classList.remove('definida');
        }
    }

    renderMesas() {
        const grid = document.getElementById('mobile-mesas-grid');
        if (!grid) return;
        const comandasAtivas = this.modo() !== 'mesas';

        let html = this.mesas.map(mesa => {
            const ehComanda = mesa.tipo_atendimento === 'comanda';
            const nome = mesa.nome || `${ehComanda ? 'Comanda' : 'Mesa'} ${mesa.id_mesa}`;
            const cliente = (mesa.cliente_nome || '').trim();
            const vinculada = cliente !== '';
            const emUso = ['ocupada', '2'].includes(String(mesa.status));
            const estado = vinculada ? 'vinculada' : (emUso ? 'em-uso' : 'livre');
            const rotulo = vinculada ? cliente : (emUso ? 'Em uso' : 'Livre');
            return `
                <div class="mobile-mesa-card ${estado}" role="button" tabindex="0"
                     data-mesa-id="${this.esc(mesa.id_mesa)}" data-mesa-nome="${this.esc(nome)}"
                     data-cliente-nome="${this.esc(cliente)}" data-cliente-telefone="${this.esc(mesa.cliente_telefone || '')}" data-cliente-cpf="${this.esc(mesa.cliente_cpf || '')}">
                    <span class="mp-mesa-ico"><i class="fas ${ehComanda ? 'fa-id-card' : 'fa-table-cells-large'}"></i></span>
                    <span class="mobile-mesa-numero">${this.esc(nome)}</span>
                    <span class="mobile-mesa-status">${this.esc(rotulo)}</span>
                    ${vinculada && comandasAtivas ? `<button type="button" class="mp-desvincular" data-desvincular="${this.esc(mesa.id_mesa)}" aria-label="Desvincular ${this.esc(nome)}"><i class="fas fa-link-slash"></i></button>` : ''}
                </div>
            `;
        }).join('');

        html += `
            <div class="mobile-mesa-card livre delivery" role="button" tabindex="0" data-mesa-id="delivery" data-mesa-nome="Delivery">
                <span class="mp-mesa-ico"><i class="fas fa-motorcycle"></i></span>
                <span class="mobile-mesa-numero">Delivery</span>
                <span class="mobile-mesa-status">Entrega</span>
            </div>
        `;

        grid.innerHTML = html;
        if (this.mesaSelecionada) {
            grid.querySelector(`[data-mesa-id="${this.mesaSelecionada.id}"]`)?.classList.add('selected');
        }
    }

    qtdDoProduto(id) {
        return this.carrinho.reduce((n, it) => n + (parseInt(it.id) === parseInt(id) ? it.quantidade : 0), 0);
    }

    precoDoProduto(p) {
        const promo = p.em_promocao && parseFloat(p.preco_promocional) > 0;
        return promo ? parseFloat(p.preco_promocional) : parseFloat(p.preco_normal || p.preco || p.valor || 0);
    }

    renderProdutos() {
        const grid = document.getElementById('mobile-produtos-grid');
        if (!grid) return;

        this.produtosPorId = {};
        if (!this.produtos.length) {
            grid.innerHTML = '<div class="mp-empty"><i class="fas fa-magnifying-glass"></i><p>Nenhum produto encontrado</p></div>';
            return;
        }

        grid.innerHTML = this.produtos.map(p => {
            const id = parseInt(p.id);
            this.produtosPorId[id] = p;
            const promo = p.em_promocao && parseFloat(p.preco_promocional) > 0;
            const preco = this.precoDoProduto(p);
            const nome = p.nome || 'Produto';
            const categoria = p.categoria_nome || p.categoria || '';
            const qtd = this.qtdDoProduto(id);
            return `
                <div class="mobile-produto-card" data-id="${id}">
                    <div class="mp-prod-img">${p.imagem ? `<img src="${this.esc(p.imagem)}" alt="" loading="lazy" onerror="this.remove()">` : '<i class="fas fa-utensils"></i>'}</div>
                    <div class="mp-prod-info">
                        <div class="mobile-produto-nome">${this.esc(nome)}</div>
                        ${categoria ? `<div class="mobile-produto-categoria">${this.esc(categoria)}</div>` : ''}
                        <div class="mobile-produto-preco">${promo ? `<s>R$ ${this.fmt(p.preco_normal)}</s> ` : ''}R$ ${this.fmt(preco)}</div>
                    </div>
                    <button type="button" class="mp-add" aria-label="Adicionar ${this.esc(nome)}">${qtd ? `<span class="n">${qtd}</span>` : '<i class="fas fa-plus"></i>'}</button>
                </div>
            `;
        }).join('');
    }

    refreshBadgesProdutos() {
        document.querySelectorAll('#mobile-produtos-grid .mobile-produto-card').forEach(card => {
            const btn = card.querySelector('.mp-add');
            if (!btn || btn.classList.contains('ok')) return;
            const qtd = this.qtdDoProduto(card.dataset.id);
            btn.innerHTML = qtd ? `<span class="n">${qtd}</span>` : '<i class="fas fa-plus"></i>';
        });
    }

    selecionarMesa(mesaId, mesaNome) {
        const grid = document.getElementById('mobile-mesas-grid');
        const card = grid?.querySelector(`[data-mesa-id="${mesaId}"]`);

        this.mesaSelecionada = { id: mesaId, nome: mesaNome, tipo: mesaId === 'delivery' ? 'delivery' : 'mesa' };

        grid?.querySelectorAll('.mobile-mesa-card').forEach(c => c.classList.remove('selected'));
        card?.classList.add('selected');
        this.atualizarMesaPill();

        // comanda vinculada: já traz os dados do cliente (igual ao desktop)
        const preencher = (id, valor) => { const el = document.getElementById(id); if (el) el.value = valor || ''; };
        preencher('mobile-cliente-nome', card?.dataset.clienteNome);
        preencher('mobile-cliente-telefone', card?.dataset.clienteTelefone);
        preencher('mobile-cliente-cpf', card?.dataset.clienteCpf);

        const enderecoSection = document.getElementById('mobile-endereco-section');
        if (enderecoSection) {
            if (mesaId === 'delivery') {
                enderecoSection.style.display = 'block';
            } else {
                enderecoSection.style.display = 'none';
                ['rua', 'bairro', 'cidade', 'estado', 'cep', 'referencia'].forEach(campo => {
                    const el = document.getElementById(`mobile-endereco-${campo}`);
                    if (el) el.value = '';
                });
            }
        }

        if (navigator.vibrate) { try { navigator.vibrate(10); } catch (e) {} }
        this.switchTab('produtos');
    }

    abrirVincularComanda() {
        const modal = document.createElement('div');
        modal.className = 'mobile-personalizacao-modal';
        modal.innerHTML = `
            <div class="mp-backdrop"></div>
            <div class="mp-sheet">
                <div class="mp-handle"></div>
                <div class="mp-sheet-head">
                    <div><h3>Vincular comanda</h3><p>Ligue a comanda a um cliente</p></div>
                    <button type="button" class="mobile-carrinho-close" data-fechar aria-label="Fechar"><i class="fas fa-xmark"></i></button>
                </div>
                <div class="mp-sheet-body">
                    <label class="mp-label" for="vinc-comanda">Número da comanda</label>
                    <input type="text" id="vinc-comanda" class="mp-input" inputmode="numeric" placeholder="Digite ou leia o código" autocomplete="off">
                    <label class="mp-label" for="vinc-nome">Nome do cliente (opcional)</label>
                    <input type="text" id="vinc-nome" class="mp-input" placeholder="Ex.: João Silva" autocomplete="off">
                    <label class="mp-label" for="vinc-tel">Telefone (opcional)</label>
                    <input type="tel" id="vinc-tel" class="mp-input" placeholder="(11) 99999-9999" autocomplete="off">
                    <label class="mp-label" for="vinc-cpf">CPF (opcional)</label>
                    <input type="text" id="vinc-cpf" class="mp-input" inputmode="numeric" placeholder="000.000.000-00" autocomplete="off">
                </div>
                <div class="mp-sheet-foot">
                    <button type="button" class="mp-cta mp-cta-block" data-vincular>Vincular <i class="fas fa-link"></i></button>
                </div>
            </div>
        `;
        document.body.appendChild(modal);
        requestAnimationFrame(() => modal.classList.add('aberto'));
        const fechar = () => { modal.classList.remove('aberto'); setTimeout(() => modal.remove(), 220); };
        modal.querySelector('.mp-backdrop').addEventListener('click', fechar);
        modal.querySelector('[data-fechar]').addEventListener('click', fechar);

        fetch('mvc/ajax/vincular_comanda.php?action=get_next_comanda')
            .then(r => r.json())
            .then(d => { if (d.success && d.next_comanda) modal.querySelector('#vinc-comanda').value = d.next_comanda; })
            .catch(() => {});

        modal.querySelector('[data-vincular]').addEventListener('click', async () => {
            const comanda = modal.querySelector('#vinc-comanda').value.trim();
            if (!comanda) { this.showFeedback('Informe o número da comanda', 'warning'); return; }
            const fd = new FormData();
            fd.append('action', 'vincular');
            fd.append('comanda_id', comanda);
            fd.append('cliente_nome', modal.querySelector('#vinc-nome').value);
            fd.append('cliente_telefone', modal.querySelector('#vinc-tel').value);
            fd.append('cliente_cpf', modal.querySelector('#vinc-cpf').value);
            try {
                const r = await fetch('mvc/ajax/vincular_comanda.php', { method: 'POST', body: fd });
                const d = await r.json();
                if (!d.success) throw new Error(d.message || 'Falha ao vincular');
                this.showFeedback(d.message || 'Comanda vinculada!');
                setTimeout(() => { window.location.href = '?view=gerar_pedido&mesa=' + encodeURIComponent(d.comanda_id || comanda); }, 600);
            } catch (e) {
                this.showFeedback('Não foi possível vincular: ' + e.message, 'error');
            }
        });
    }

    async desvincularComanda(mesaId) {
        const ok = await this.dialogo({
            icone: 'fa-link-slash',
            titulo: 'Desvincular comanda?',
            texto: 'A comanda será liberada e ficará sem cliente.',
            ok: 'Desvincular',
            cancelar: 'Cancelar'
        });
        if (!ok) return;
        try {
            const fd = new FormData();
            fd.append('action', 'desvincular_comanda');
            fd.append('mesa_id', mesaId);
            const r = await fetch('mvc/ajax/mesa_multiplos_pedidos.php', { method: 'POST', body: fd });
            const d = await r.json();
            if (!d.success) throw new Error(d.message || 'Falha ao desvincular');
            this.showFeedback(d.message || 'Comanda desvinculada');
            setTimeout(() => { window.location.href = '?view=gerar_pedido'; }, 500);
        } catch (e) {
            this.showFeedback('Não foi possível desvincular: ' + e.message, 'error');
        }
    }

    exigirMesa() {
        if (this.mesaSelecionada) return true;
        this.showFeedback('Selecione uma mesa primeiro', 'warning');
        this.switchTab('mesas');
        return false;
    }

    async personalizarProduto(produtoId, nome, preco, ingredientes) {
        if (!this.exigirMesa()) return;

        try {
            const response = await fetch('mvc/ajax/produtos_fix.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'action=buscar_produto&contexto=pedido&produto_id=' + produtoId
            });
            const data = await response.json();

            if (data.success) {
                const ingredientesProduto = data.ingredientes || ingredientes || [];
                const todosIngredientes = data.todos_ingredientes || [];
                const precoAtualizado = this.precoDoProduto(data.produto) || preco;
                const precoMini = parseFloat(data.produto.preco_mini || 0);
                this.showPersonalizacaoModal(produtoId, nome, precoAtualizado, ingredientesProduto, todosIngredientes, precoMini);
            } else {
                this.showPersonalizacaoModal(produtoId, nome, preco, ingredientes || [], []);
            }
        } catch (error) {
            console.error('Erro ao buscar produto:', error);
            this.showPersonalizacaoModal(produtoId, nome, preco, ingredientes || [], []);
        }
    }

    adicionarProdutoRapido(produtoId, nome, preco, btn) {
        if (!this.exigirMesa()) return;

        // só junta com a linha "simples" do mesmo produto (sem ingredientes mexidos, tamanho normal e sem observação)
        const simples = this.carrinho.find(item =>
            parseInt(item.id) === parseInt(produtoId) &&
            (!item.tamanho || item.tamanho === 'normal') &&
            (!item.ingredientes_adicionados || item.ingredientes_adicionados.length === 0) &&
            (!item.ingredientes_removidos || item.ingredientes_removidos.length === 0) &&
            !item.observacao
        );

        if (simples) {
            simples.quantidade++;
        } else {
            this.carrinho.push({ id: produtoId, nome, preco, quantidade: 1, observacao: '' });
        }

        if (btn) {
            btn.classList.add('ok');
            btn.innerHTML = '<i class="fas fa-check"></i>';
            setTimeout(() => { btn.classList.remove('ok'); this.refreshBadgesProdutos(); }, 600);
        }
        if (navigator.vibrate) { try { navigator.vibrate(12); } catch (e) {} }
        this.updateCarrinho();
        const bar = document.getElementById('mp-cartbar');
        if (bar) { bar.classList.remove('pop'); void bar.offsetWidth; bar.classList.add('pop'); }
    }

    showPersonalizacaoModal(produtoId, nome, preco, ingredientesProduto = [], todosIngredientes = [], precoMini = 0) {
        const doProduto = Array.isArray(ingredientesProduto) ? ingredientesProduto : [];
        const idsProduto = new Set(doProduto.map(i => String(typeof i === 'object' ? i.id : i)));
        const extras = (todosIngredientes || []).filter(i => !idsProduto.has(String(i.id)));

        this.produtoAtualPersonalizacao = {
            id: produtoId,
            nome: nome,
            preco: preco,
            preco_normal: preco,
            preco_mini: precoMini,
            ingredientes_originais: [...doProduto]
        };

        const linha = (ing, jaEstava) => {
            const adicional = parseFloat(ing.preco_adicional || 0);
            return `
                <label class="mp-row${jaEstava ? '' : ' off-extra'}" data-id="${ing.id}" data-nome="${this.esc(ing.nome)}" data-preco="${adicional}" data-orig="${jaEstava ? 1 : 0}">
                    <span class="mp-row-nome">${this.esc(ing.nome)}</span>
                    ${!jaEstava && adicional > 0 ? `<span class="mp-row-preco">+ R$ ${this.fmt(adicional)}</span>` : ''}
                    <input type="checkbox" class="mp-switch"${jaEstava ? ' checked' : ''}>
                </label>
            `;
        };

        const LIM = 8;
        const originaisHTML = doProduto.filter(i => typeof i === 'object').map(i => linha(i, true)).join('');
        const extrasHTML = extras.map((i, k) => linha(i, false).replace('<label class="mp-row', k >= LIM ? '<label hidden class="mp-row extra-oculto' : '<label class="mp-row')).join('');

        const modal = document.createElement('div');
        modal.className = 'mobile-personalizacao-modal';
        modal.innerHTML = `
            <div class="mp-backdrop"></div>
            <div class="mp-sheet">
                <div class="mp-handle"></div>
                <div class="mp-sheet-head">
                    <div>
                        <h3>${this.esc(nome)}</h3>
                        <p>R$ ${this.fmt(preco)}${precoMini > 0 ? ` &middot; Mini R$ ${this.fmt(precoMini)}` : ''}</p>
                    </div>
                    <button type="button" class="mobile-carrinho-close" data-fechar aria-label="Fechar"><i class="fas fa-xmark"></i></button>
                </div>
                <div class="mp-sheet-body">
                    ${precoMini > 0 ? `
                        <div class="mp-seg" role="radiogroup" aria-label="Tamanho">
                            <label><input type="radio" name="mp-tamanho" value="normal" checked><span>Normal</span></label>
                            <label><input type="radio" name="mp-tamanho" value="mini"><span>Mini</span></label>
                        </div>` : ''}
                    ${originaisHTML ? `<div class="mp-group-title">Ingredientes <small>desligue para tirar</small></div>${originaisHTML}` : ''}
                    ${extrasHTML ? `<div class="mp-group-title">Adicionais <small>ligue para incluir</small></div>${extrasHTML}
                        ${extras.length > LIM ? `<button type="button" class="mp-more" data-mais>Ver todos os adicionais (${extras.length})</button>` : ''}` : ''}
                    ${!originaisHTML && !extrasHTML ? '<p class="mp-hint" style="margin:8px 0 14px">Este produto não tem ingredientes para personalizar.</p>' : ''}
                    <label class="mp-label" for="observacoes">Observações</label>
                    <textarea id="observacoes" class="mp-input" rows="2" placeholder="Ex.: bem passado, sem sal..."></textarea>
                </div>
                <div class="mp-sheet-foot mp-sheet-foot-row">
                    <div class="mp-qty">
                        <button type="button" data-qtd="-1" aria-label="Diminuir"><i class="fas fa-minus"></i></button>
                        <span class="qty-value">1</span>
                        <button type="button" data-qtd="1" aria-label="Aumentar"><i class="fas fa-plus"></i></button>
                    </div>
                    <button type="button" class="mp-cta" data-confirmar>
                        <span>Adicionar</span><span class="mp-sheet-total-btn"></span>
                    </button>
                </div>
            </div>
        `;
        document.body.appendChild(modal);
        requestAnimationFrame(() => modal.classList.add('aberto'));
        this.atualizarTotalPersonalizacao(modal);

        const fechar = () => { modal.classList.remove('aberto'); setTimeout(() => modal.remove(), 220); };
        modal.querySelector('.mp-backdrop').addEventListener('click', fechar);
        modal.querySelector('[data-fechar]').addEventListener('click', fechar);
        modal.addEventListener('change', () => this.atualizarTotalPersonalizacao(modal));
        modal.addEventListener('click', (e) => {
            const q = e.target.closest('[data-qtd]');
            if (q) {
                const span = modal.querySelector('.qty-value');
                span.textContent = Math.max(1, parseInt(span.textContent) + parseInt(q.dataset.qtd));
                this.atualizarTotalPersonalizacao(modal);
                return;
            }
            if (e.target.closest('[data-mais]')) {
                modal.querySelectorAll('.extra-oculto').forEach(el => el.hidden = false);
                e.target.closest('[data-mais]').remove();
                return;
            }
            if (e.target.closest('[data-confirmar]')) {
                this.confirmarPersonalizacao(produtoId, nome, preco, modal);
            }
        });
    }

    atualizarTotalPersonalizacao(modal) {
        const atual = this.produtoAtualPersonalizacao || { preco_normal: 0, preco_mini: 0 };
        const tamanho = modal.querySelector('input[name="mp-tamanho"]:checked')?.value || 'normal';
        let unit = tamanho === 'mini' && atual.preco_mini > 0 ? atual.preco_mini : atual.preco_normal;
        modal.querySelectorAll('.mp-row').forEach(row => {
            const marcado = row.querySelector('input').checked;
            const jaEstava = row.dataset.orig === '1';
            if (marcado && !jaEstava) unit += parseFloat(row.dataset.preco || 0);
            row.classList.toggle('off', jaEstava && !marcado);
        });
        const qtd = parseInt(modal.querySelector('.qty-value').textContent) || 1;
        modal.querySelector('.mp-sheet-total-btn').textContent = 'R$ ' + this.fmt(unit * qtd);
    }

    confirmarPersonalizacao(produtoId, nome, preco, modal) {
        const quantidade = parseInt(modal.querySelector('.qty-value').textContent) || 1;
        const observacoes = modal.querySelector('#observacoes').value;
        const tamanho = modal.querySelector('input[name="mp-tamanho"]:checked')?.value || 'normal';

        const produtoAtual = this.produtoAtualPersonalizacao || { preco_normal: preco, preco_mini: 0 };
        const precoBase = tamanho === 'mini' && produtoAtual.preco_mini > 0 ? produtoAtual.preco_mini : produtoAtual.preco_normal;

        const ingredientesAdicionados = [];
        const ingredientesRemovidos = [];

        modal.querySelectorAll('.mp-row').forEach(row => {
            const jaEstava = row.dataset.orig === '1';
            const atualmenteCom = row.querySelector('input').checked;
            if (jaEstava !== atualmenteCom) {
                const obj = {
                    id: parseInt(row.dataset.id),
                    nome: row.dataset.nome,
                    preco_adicional: parseFloat(row.dataset.preco || 0)
                };
                if (atualmenteCom) ingredientesAdicionados.push(obj);
                else ingredientesRemovidos.push(obj);
            }
        });

        let precoTotal = precoBase;
        ingredientesAdicionados.forEach(ing => { precoTotal += parseFloat(ing.preco_adicional); });

        const itemCarrinho = {
            id: produtoId,
            nome: nome,
            preco: precoTotal,
            preco_normal: produtoAtual.preco_normal,
            preco_mini: produtoAtual.preco_mini || 0,
            quantidade: quantidade,
            tamanho: tamanho,
            observacao: observacoes,
            ingredientes_adicionados: ingredientesAdicionados,
            ingredientes_removidos: ingredientesRemovidos
        };

        const modificado = ingredientesAdicionados.length > 0 || ingredientesRemovidos.length > 0 || observacoes.trim() !== '';
        if (modificado) {
            this.carrinho.push(itemCarrinho);
        } else {
            const existente = this.carrinho.findIndex(item =>
                parseInt(item.id) === parseInt(produtoId) &&
                (item.tamanho || 'normal') === tamanho &&
                (!item.ingredientes_adicionados || item.ingredientes_adicionados.length === 0) &&
                (!item.ingredientes_removidos || item.ingredientes_removidos.length === 0) &&
                !item.observacao
            );
            if (existente >= 0) this.carrinho[existente].quantidade += quantidade;
            else this.carrinho.push(itemCarrinho);
        }

        this.updateCarrinho();
        this.produtoAtualPersonalizacao = null;
        modal.classList.remove('aberto');
        setTimeout(() => modal.remove(), 220);
        if (navigator.vibrate) { try { navigator.vibrate(12); } catch (e) {} }
        const bar = document.getElementById('mp-cartbar');
        if (bar) { bar.classList.remove('pop'); void bar.offsetWidth; bar.classList.add('pop'); }
    }

    updateCarrinho() {
        const total = this.carrinho.reduce((sum, item) => sum + (item.preco * item.quantidade), 0);
        const itens = this.carrinho.reduce((sum, item) => sum + item.quantidade, 0);
        const texto = 'R$ ' + this.fmt(total);

        document.getElementById('mobile-total').textContent = texto;
        document.getElementById('mobile-itens').textContent = itens;
        const sheetTotal = document.getElementById('mp-sheet-total');
        if (sheetTotal) sheetTotal.textContent = texto;

        document.getElementById('mp-cartbar')?.classList.toggle('visivel', itens > 0);
        document.getElementById('mp-sheet-foot')?.classList.toggle('vazio', itens === 0);
        ['mp-appbar-badge', 'mp-tab-badge'].forEach(id => {
            const el = document.getElementById(id);
            if (!el) return;
            el.textContent = itens;
            el.hidden = itens === 0;
        });
        this.container?.classList.toggle('com-itens', itens > 0);

        this.renderCarrinho();
        this.refreshBadgesProdutos();
    }

    itemCarrinhoHTML(item, index) {
        const adicionados = (item.ingredientes_adicionados || []).map(ing => {
            const n = typeof ing === 'string' ? ing : (ing.nome || 'Ingrediente');
            const p = typeof ing === 'object' && ing.preco_adicional ? ` (+R$ ${this.fmt(ing.preco_adicional)})` : '';
            return `<span class="mp-tag add">+ ${this.esc(n)}${p}</span>`;
        }).join('');
        const removidos = (item.ingredientes_removidos || []).map(ing => {
            const n = typeof ing === 'string' ? ing : (ing.nome || 'Ingrediente');
            return `<span class="mp-tag rem">− ${this.esc(n)}</span>`;
        }).join('');

        return `
            <div class="mobile-carrinho-item">
                <div class="mobile-carrinho-item-info">
                    <p class="mobile-carrinho-item-nome">${this.esc(item.nome)}${item.tamanho && item.tamanho !== 'normal' ? ` <small>(${this.esc(item.tamanho)})</small>` : ''}</p>
                    ${adicionados || removidos ? `<div class="mp-tags">${adicionados}${removidos}</div>` : ''}
                    ${item.observacao ? `<p class="mp-obs">Obs: ${this.esc(item.observacao)}</p>` : ''}
                    <p class="mobile-carrinho-item-preco">R$ ${this.fmt(item.preco * item.quantidade)}</p>
                </div>
                <div class="mobile-carrinho-item-controls">
                    <div class="mobile-carrinho-qty">
                        <button type="button" class="mobile-carrinho-btn-qty" onclick="mobilePedido.alterarQuantidadePorIndex(${index}, -1)" aria-label="Diminuir"><i class="fas fa-minus"></i></button>
                        <span class="mobile-carrinho-qty-value">${item.quantidade}</span>
                        <button type="button" class="mobile-carrinho-btn-qty" onclick="mobilePedido.alterarQuantidadePorIndex(${index}, 1)" aria-label="Aumentar"><i class="fas fa-plus"></i></button>
                    </div>
                    <button type="button" class="mobile-carrinho-remove" onclick="mobilePedido.removerItemPorIndex(${index})" aria-label="Remover"><i class="fas fa-trash"></i></button>
                </div>
            </div>
        `;
    }

    renderCarrinho() {
        const content = document.getElementById('mobile-carrinho-content');
        const modalContent = document.getElementById('mobile-carrinho-items');
        if (!content || !modalContent) return;

        if (this.carrinho.length === 0) {
            const vazio = `
                <div class="mp-empty">
                    <i class="fas fa-bag-shopping"></i>
                    <p>Nenhum item ainda</p>
                    <button type="button" class="mp-btn-ghost" onclick="mobilePedido.hideCarrinhoModal(); mobilePedido.switchTab('produtos')">Ver produtos</button>
                </div>`;
            content.innerHTML = vazio;
            modalContent.innerHTML = vazio;
            return;
        }

        const itens = this.carrinho.map((item, index) => this.itemCarrinhoHTML(item, index)).join('');

        content.innerHTML = `
            ${itens}
            <label class="mp-label" for="mobile-observacao">Observação do pedido</label>
            <textarea id="mobile-observacao" class="mp-input" rows="2" placeholder="Ex.: tudo para viagem">${this.esc(this.observacaoPedido || '')}</textarea>
        `;
        content.querySelector('#mobile-observacao')?.addEventListener('input', (e) => { this.observacaoPedido = e.target.value; });
        modalContent.innerHTML = itens;
    }

    switchTab(tabName) {
        document.querySelectorAll('.mobile-tab').forEach(tab => {
            tab.classList.toggle('active', tab.dataset.tab === tabName);
        });
        document.querySelectorAll('.mobile-tab-content').forEach(content => {
            content.classList.toggle('active', content.id === `tab-${tabName}`);
        });
        this.currentTab = tabName;
        if (this.container) this.container.dataset.tab = tabName;
        this.hideCarrinhoModal();
    }

    showCarrinhoModal() {
        document.getElementById('mobile-carrinho-modal').classList.add('active');
    }

    hideCarrinhoModal() {
        document.getElementById('mobile-carrinho-modal')?.classList.remove('active');
    }

    finalizarPedido() {
        if (this.enviando) return;
        if (!this.mesaSelecionada) {
            this.hideCarrinhoModal();
            this.showFeedback('Selecione uma mesa primeiro', 'warning');
            this.switchTab('mesas');
            return;
        }
        if (this.carrinho.length === 0) {
            this.hideCarrinhoModal();
            this.showFeedback('Adicione produtos ao pedido', 'warning');
            this.switchTab('produtos');
            return;
        }
        this.enviarPedido();
    }

    async enviarPedido() {
        const observacao = document.getElementById('mobile-observacao')?.value || this.observacaoPedido || '';
        const dadosCliente = this.obterDadosCliente();

        if (this.mesaSelecionada.id === 'delivery' && !dadosCliente) {
            this.hideCarrinhoModal();
            this.showFeedback('Para delivery, preencha os dados do cliente e o endereço', 'warning');
            this.switchTab('cliente');
            return;
        }

        this.enviando = true;
        this.container?.classList.add('enviando');
        try {
            const formData = new URLSearchParams();
            formData.append('action', 'criar_pedido');
            formData.append('mesa_id', this.mesaSelecionada.id);
            formData.append('itens', JSON.stringify(this.carrinho));
            formData.append('observacao', observacao);
            if (dadosCliente) {
                formData.append('dados_cliente', JSON.stringify(dadosCliente));
            }

            const response = await fetch('index.php?action=pedidos', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            });
            const result = await response.json();

            if (!result.success) {
                throw new Error(result.error || result.message || 'Erro ao criar pedido');
            }

            const mesaParaImprimir = this.mesaSelecionada;
            const carrinhoParaImprimir = [...this.carrinho];
            this.hideCarrinhoModal();
            this.limparCarrinho();
            if (navigator.vibrate) { try { navigator.vibrate([15, 40, 15]); } catch (e) {} }

            // Já foi para as impressoras cadastradas (Central de Impressão): não pergunta de novo no celular
            const jaImpresso = result.impressao_automatica > 0;
            const imprimir = jaImpresso ? false : await this.dialogo({
                icone: 'fa-circle-check',
                titulo: 'Pedido enviado!',
                texto: 'Deseja imprimir o cupom?',
                ok: 'Imprimir',
                cancelar: 'Agora não'
            });
            if (jaImpresso) this.showFeedback('Pedido enviado para a impressora');
            if (imprimir) {
                const pedidoId = result.pedido_id || result.pedido?.idpedido || result.pedido?.id;
                this.imprimirPedido(pedidoId, mesaParaImprimir, carrinhoParaImprimir);
            }

            setTimeout(() => {
                window.location.href = window.dashboardUrl || 'index.php?view=dashboard';
            }, imprimir ? 1500 : 300);
        } catch (error) {
            console.error('Erro ao enviar pedido:', error);
            this.showFeedback('Não foi possível criar o pedido: ' + error.message, 'error');
        } finally {
            this.enviando = false;
            this.container?.classList.remove('enviando');
        }
    }

    limparCarrinho() {
        this.carrinho = [];
        this.mesaSelecionada = null;
        this.observacaoPedido = '';
        this.updateCarrinho();
        this.switchTab('mesas');
        document.querySelectorAll('.mobile-mesa-card').forEach(card => card.classList.remove('selected'));
        this.atualizarMesaPill();
    }

    dialogo({ icone = 'fa-circle-question', titulo = '', texto = '', ok = 'OK', cancelar = '' }) {
        return new Promise(resolve => {
            const d = document.createElement('div');
            d.className = 'mp-dialog';
            d.innerHTML = `
                <div class="mp-backdrop"></div>
                <div class="mp-dialog-box" role="dialog" aria-modal="true">
                    <div class="mp-dialog-ico"><i class="fas ${icone}"></i></div>
                    <h3>${this.esc(titulo)}</h3>
                    <p>${this.esc(texto)}</p>
                    <div class="mp-dialog-btns">
                        ${cancelar ? `<button type="button" class="mp-btn-ghost" data-r="0">${this.esc(cancelar)}</button>` : ''}
                        <button type="button" class="mp-cta" data-r="1">${this.esc(ok)}</button>
                    </div>
                </div>
            `;
            document.body.appendChild(d);
            requestAnimationFrame(() => d.classList.add('aberto'));
            d.addEventListener('click', (e) => {
                const b = e.target.closest('[data-r]');
                if (!b) return;
                d.classList.remove('aberto');
                setTimeout(() => d.remove(), 200);
                resolve(b.dataset.r === '1');
            });
        });
    }

    scrollToTop() {
        const ativo = document.querySelector('.mobile-tab-content.active');
        if (ativo) ativo.scrollTop = 0;
    }

    showFeedback(message, type = 'success') {
        const host = document.getElementById('mp-toasts') || document.body;
        const toast = document.createElement('div');
        toast.className = 'mp-toast ' + type;
        const icone = type === 'warning' ? 'fa-triangle-exclamation' : (type === 'error' ? 'fa-circle-xmark' : 'fa-circle-check');
        toast.innerHTML = `<i class="fas ${icone}"></i><span></span>`;
        toast.querySelector('span').textContent = message;
        host.appendChild(toast);
        requestAnimationFrame(() => toast.classList.add('aberto'));
        setTimeout(() => { toast.classList.remove('aberto'); setTimeout(() => toast.remove(), 250); }, type === 'success' ? 1800 : 3200);
    }

    bindEvents() {
        document.querySelectorAll('.mobile-tab').forEach(tab => {
            tab.addEventListener('click', (e) => this.switchTab(e.currentTarget.dataset.tab));
        });

        document.getElementById('mobile-mesas-grid').addEventListener('click', (e) => {
            const desv = e.target.closest('[data-desvincular]');
            if (desv) { e.stopPropagation(); this.desvincularComanda(desv.dataset.desvincular); return; }
            const card = e.target.closest('.mobile-mesa-card');
            if (card) this.selecionarMesa(card.dataset.mesaId, card.dataset.mesaNome);
        });

        document.getElementById('mobile-produtos-grid').addEventListener('click', (e) => {
            const card = e.target.closest('.mobile-produto-card');
            if (!card) return;
            const p = this.produtosPorId[parseInt(card.dataset.id)];
            if (!p) return;
            const id = parseInt(p.id);
            const preco = this.precoDoProduto(p);
            const btn = e.target.closest('.mp-add');
            if (btn) {
                this.adicionarProdutoRapido(id, p.nome || 'Produto', preco, btn);
            } else {
                this.personalizarProduto(id, p.nome || 'Produto', preco, p.ingredientes || []);
            }
        });

        const searchInput = document.getElementById('mobile-search-produtos');
        if (searchInput) {
            let timer;
            searchInput.addEventListener('input', (e) => {
                clearTimeout(timer);
                const query = e.target.value.trim();
                timer = setTimeout(() => this.loadProdutos(query, this.categoriaAtiva), 200);
            });
            searchInput.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') { e.preventDefault(); searchInput.blur(); }
            });
        }

        document.getElementById('mp-chips').addEventListener('click', (e) => {
            const chip = e.target.closest('.mp-chip');
            if (!chip) return;
            this.categoriaAtiva = chip.dataset.id || '';
            document.querySelectorAll('#mp-chips .mp-chip').forEach(c => c.classList.toggle('active', c === chip));
            const query = document.getElementById('mobile-search-produtos')?.value.trim() || '';
            this.loadProdutos(query, this.categoriaAtiva);
        });
    }

    loadCategorias() {
        const chips = document.getElementById('mp-chips');
        if (!chips) return;
        const categorias = Array.isArray(window.categoriasData) ? window.categoriasData : [];
        chips.innerHTML = '<button type="button" class="mp-chip active" data-id="">Todas</button>' +
            categorias.map(cat => `<button type="button" class="mp-chip" data-id="${this.esc(cat.id)}">${this.esc(cat.nome)}</button>`).join('');
    }

    async loadMesas() {
        try {
            const response = await fetch('api/mesas.php');
            const data = await response.json();
            this.mesas = data.mesas || [];
            this.renderMesas();
        } catch (error) {
            console.error('Erro ao carregar mesas:', error);
            // Fallback para mesas padrão
            this.mesas = [
                { id_mesa: '1', nome: 'Mesa 1', status: 'livre' },
                { id_mesa: '2', nome: 'Mesa 2', status: 'livre' },
                { id_mesa: '3', nome: 'Mesa 3', status: 'ocupada' },
                { id_mesa: '4', nome: 'Mesa 4', status: 'livre' },
                { id_mesa: '5', nome: 'Mesa 5', status: 'livre' },
                { id_mesa: '6', nome: 'Mesa 6', status: 'livre' },
                { id_mesa: '7', nome: 'Mesa 7', status: 'livre' },
                { id_mesa: '8', nome: 'Mesa 8', status: 'livre' },
                { id_mesa: '9', nome: 'Mesa 9', status: 'livre' },
                { id_mesa: '10', nome: 'Mesa 10', status: 'livre' },
                { id_mesa: 'delivery', nome: 'Delivery', status: 'livre' }
            ];
            this.renderMesas();
        }
    }

    async loadProdutos(query = '', categoriaId = '') {
        try {
            console.log('🔄 Carregando produtos...', { query, categoriaId });
            
            // Construir URL com parâmetros
            // Sempre usar buscar_produtos para manter consistência (aceita query vazia)
            let url = 'index.php?action=produtos&buscar_produtos=1';
            
            if (query && query.trim()) {
                url += `&q=${encodeURIComponent(query.trim())}`;
            }
            
            if (categoriaId && categoriaId.trim()) {
                url += `&categoria_id=${encodeURIComponent(categoriaId.trim())}`;
            }
            
            console.log('📡 URL da busca:', url);
            
            const response = await fetch(url, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            
            console.log('📡 Status da resposta:', response.status, response.statusText);
            
            if (response.ok) {
                const data = await response.json();
                console.log('📦 Dados recebidos:', data);
                
                if (!data.success) {
                    console.error('❌ Erro na resposta:', data.message || 'Erro desconhecido');
                    throw new Error(data.message || 'Erro ao buscar produtos');
                }
                
                let produtosRecebidos = data.produtos || [];
                console.log('📦 Produtos recebidos da API:', produtosRecebidos.length);
                
                // Remover duplicados por ID (caso haja duplicação na query)
                // Usar Map para garantir unicidade por ID
                const produtosMap = new Map();
                
                produtosRecebidos.forEach(produto => {
                    const produtoId = parseInt(produto.id); // Garantir que ID seja sempre inteiro
                    if (!produtosMap.has(produtoId)) {
                        produtosMap.set(produtoId, produto);
                    }
                });
                
                this.produtos = Array.from(produtosMap.values());
                console.log('🍔 Produtos únicos após remoção de duplicados:', this.produtos.length);
                
                // Se não encontrou produtos e não há query, tentar usar dados PHP
                if (this.produtos.length === 0 && !query && window.produtosData && Array.isArray(window.produtosData)) {
                    console.log('🔄 Usando dados PHP como fallback...', window.produtosData.length, 'produtos');
                    // Sempre remover duplicados dos dados PHP (mesmo que já venham únicos)
                    const produtosPHPMap = new Map();
                    
                    window.produtosData.forEach(produto => {
                        const produtoId = parseInt(produto.id); // Garantir que ID seja sempre inteiro
                        if (!produtosPHPMap.has(produtoId)) {
                            produtosPHPMap.set(produtoId, produto);
                        } else {
                            console.warn('⚠️ Produto duplicado encontrado nos dados PHP:', produtoId, produto.nome);
                        }
                    });
                    
                    this.produtos = Array.from(produtosPHPMap.values());
                    console.log('🍔 Produtos únicos do PHP:', this.produtos.length);
                }
            } else {
                const errorText = await response.text();
                console.error('❌ Erro HTTP:', response.status, errorText);
                throw new Error(`Erro HTTP ${response.status}: ${errorText}`);
            }
            
            this.renderProdutos();
        } catch (error) {
            console.error('❌ Erro ao carregar produtos:', error);
            
            // Tentar usar dados PHP se disponíveis
            if (window.produtosData && window.produtosData.length > 0) {
                console.log('🔄 Usando dados PHP como fallback...');
                this.produtos = window.produtosData;
                this.renderProdutos();
            } else {
                console.log('⚠️ Nenhum produto encontrado');
                this.produtos = [];
                this.renderProdutos();
            }
        }
    }

    alterarQuantidade(produtoId, delta) {
        const item = this.carrinho.find(item => item.id === produtoId);
        if (!item) return;
        
        item.quantidade += delta;
        
        if (item.quantidade <= 0) {
            this.removerItem(produtoId);
        } else {
            this.updateCarrinho();
        }
    }

    alterarQuantidadePorIndex(index, delta) {
        if (index < 0 || index >= this.carrinho.length) return;
        
        this.carrinho[index].quantidade += delta;
        
        if (this.carrinho[index].quantidade <= 0) {
            this.removerItemPorIndex(index);
        } else {
            this.updateCarrinho();
        }
    }

    removerItem(produtoId) {
        this.carrinho = this.carrinho.filter(item => item.id !== produtoId);
        this.updateCarrinho();
    }

    removerItemPorIndex(index) {
        if (index < 0 || index >= this.carrinho.length) return;
        this.carrinho.splice(index, 1);
        this.updateCarrinho();
    }

    buscarClientePorTelefone() {
        const telefone = document.getElementById('mobile-cliente-telefone')?.value.trim();
        if (!telefone) {
            this.showFeedback('Digite o telefone do cliente', 'warning');
            return;
        }
        
        fetch(`mvc/ajax/clientes.php?action=buscar_por_telefone&telefone=${encodeURIComponent(telefone)}`)
            .then(response => response.json())
            .then(data => {
                if (data.success && data.cliente) {
                    // Carregar dados do cliente nos campos
                    document.getElementById('mobile-cliente-nome').value = data.cliente.nome || '';
                    document.getElementById('mobile-cliente-email').value = data.cliente.email || '';
                    document.getElementById('mobile-cliente-cpf').value = data.cliente.cpf || '';
                    
                    // Se o cliente tem endereço e é delivery, preencher campos de endereço
                    if (this.mesaSelecionada && this.mesaSelecionada.id === 'delivery' && data.cliente.endereco) {
                        const endereco = typeof data.cliente.endereco === 'string' 
                            ? JSON.parse(data.cliente.endereco) 
                            : data.cliente.endereco;
                        
                        if (endereco) {
                            document.getElementById('mobile-endereco-rua').value = endereco.endereco || '';
                            document.getElementById('mobile-endereco-bairro').value = endereco.bairro || '';
                            document.getElementById('mobile-endereco-cidade').value = endereco.cidade || '';
                            document.getElementById('mobile-endereco-estado').value = endereco.estado || '';
                            document.getElementById('mobile-endereco-cep').value = endereco.cep || '';
                            document.getElementById('mobile-endereco-referencia').value = endereco.referencia || '';
                        }
                    }
                    
                    // Mostrar mensagem de sucesso
                    const alertDiv = document.getElementById('mobile-cliente-encontrado');
                    const alertTexto = document.getElementById('mobile-cliente-encontrado-texto');
                    if (alertDiv && alertTexto) {
                        alertTexto.textContent = `Cliente encontrado: ${data.cliente.nome}`;
                        alertDiv.style.display = 'block';
                        setTimeout(() => {
                            alertDiv.style.display = 'none';
                        }, 3000);
                    }
                    
                    this.showFeedback(`Cliente encontrado: ${data.cliente.nome}`, 'success');
                } else {
                    this.showFeedback('Cliente não encontrado. Você pode cadastrar preenchendo os dados.', 'info');
                }
            })
            .catch(error => {
                console.error('Erro ao buscar cliente:', error);
                this.showFeedback('Erro ao buscar cliente', 'error');
            });
    }

    obterDadosCliente() {
        const nome = document.getElementById('mobile-cliente-nome')?.value.trim() || '';
        const telefone = document.getElementById('mobile-cliente-telefone')?.value.trim() || '';
        const email = document.getElementById('mobile-cliente-email')?.value.trim() || '';
        const cpf = document.getElementById('mobile-cliente-cpf')?.value.trim() || '';
        
        // Se não tem nome, retornar null
        if (!nome) {
            return null;
        }
        
        const dados = {
            nome: nome,
            telefone: telefone || null,
            email: email || null,
            cpf: cpf || null
        };
        
        // Se for delivery, adicionar endereço
        if (this.mesaSelecionada && this.mesaSelecionada.id === 'delivery') {
            const enderecoRua = document.getElementById('mobile-endereco-rua')?.value.trim() || '';
            const enderecoBairro = document.getElementById('mobile-endereco-bairro')?.value.trim() || '';
            const enderecoCidade = document.getElementById('mobile-endereco-cidade')?.value.trim() || '';
            const enderecoEstado = document.getElementById('mobile-endereco-estado')?.value.trim() || '';
            const enderecoCep = document.getElementById('mobile-endereco-cep')?.value.trim() || '';
            const enderecoReferencia = document.getElementById('mobile-endereco-referencia')?.value.trim() || '';
            
            // Validar campos obrigatórios de endereço
            if (!enderecoRua || !enderecoBairro || !enderecoCidade || !enderecoEstado) {
                this.showFeedback('Preencha todos os campos obrigatórios do endereço (Rua, Bairro, Cidade e Estado)', 'warning');
                return null;
            }
            
            dados.endereco = {
                endereco: enderecoRua,
                bairro: enderecoBairro,
                cidade: enderecoCidade,
                estado: enderecoEstado,
                cep: enderecoCep || null,
                referencia: enderecoReferencia || null
            };
        }
        
        return dados;
    }

    getUsuarioNome() {
        // Usar nome do usuário passado pelo PHP
        return window.usuarioNome || 'Garçom';
    }

    imprimirPedido(pedidoId) {
        // mesmo layout da pipeline de pedidos (assets/js/cupom-pedido.js)
        if (window.CupomPedido) {
            CupomPedido.imprimirPorId(pedidoId, typeof estabelecimento !== 'undefined' ? estabelecimento : undefined);
        }
    }
}

// Inicializar quando a página carregar
document.addEventListener('DOMContentLoaded', () => {
    if (window.innerWidth <= 768) {
        window.mobilePedido = new MobilePedidoInterface();
    }
});

// Re-inicializar ao redimensionar
window.addEventListener('resize', () => {
    if (window.innerWidth <= 768 && !window.mobilePedido) {
        window.mobilePedido = new MobilePedidoInterface();
    } else if (window.innerWidth > 768 && window.mobilePedido) {
        // Remover interface mobile se voltar ao desktop
        const mobileContainer = document.querySelector('.mobile-pedido-container');
        if (mobileContainer) {
            mobileContainer.remove();
        }
        window.mobilePedido = null;
        document.body.classList.remove('mp-ativo');
        
        // Mostrar conteúdo original
        const originalContent = document.querySelector('.main-content');
        if (originalContent) {
            originalContent.style.display = 'block';
        }
    }
});
