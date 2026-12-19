/**
 * Autocomplete de cliente pelo nome.
 *
 * Uso: no input de nome, adicionar  data-cliente-ac  e (opcional) os seletores dos campos a preencher:
 *   data-ac-telefone="#telefoneCliente"  data-ac-email="#clienteEmail"  data-ac-cpf="#clienteCpf"
 * Funciona por delegação de eventos, então vale também para campos criados depois
 * (ex.: dentro de modais do SweetAlert). A busca é feita em
 * mvc/ajax/clientes.php?action=buscar_por_nome e só traz clientes do estabelecimento atual.
 */
(function () {
    if (window.__clienteAutocompleteAtivo) return;
    window.__clienteAutocompleteAtivo = true;

    var MIN_CARACTERES = 2;
    var ATRASO_MS = 250;
    var estado = { input: null, lista: null, itens: [], ativo: -1, timer: null, controle: null, seq: 0 };

    var css = document.createElement('style');
    css.textContent =
        '.cli-ac-lista{position:absolute;left:0;right:0;top:100%;z-index:3000;background:#fff;border:1px solid #ced4da;' +
        'border-radius:.375rem;box-shadow:0 6px 18px rgba(0,0,0,.18);max-height:260px;overflow-y:auto;margin-top:2px;text-align:left}' +
        '.cli-ac-item{padding:.45rem .75rem;cursor:pointer;line-height:1.25;border-bottom:1px solid #f1f1f1;color:#212529}' +
        '.cli-ac-item:last-child{border-bottom:0}' +
        '.cli-ac-item.ativo,.cli-ac-item:hover{background:#e7f1ff}' +
        '.cli-ac-nome{font-weight:600;font-size:.95rem}' +
        '.cli-ac-info{font-size:.78rem;color:#6c757d}' +
        '.cli-ac-vazio{padding:.5rem .75rem;font-size:.85rem;color:#6c757d}';
    document.head.appendChild(css);

    function formatarTelefone(t) {
        var d = String(t || '').replace(/\D/g, '');
        if (d.length === 11) return '(' + d.slice(0, 2) + ') ' + d.slice(2, 7) + '-' + d.slice(7);
        if (d.length === 10) return '(' + d.slice(0, 2) + ') ' + d.slice(2, 6) + '-' + d.slice(6);
        return t || '';
    }

    function fechar() {
        clearTimeout(estado.timer);
        if (estado.controle) { try { estado.controle.abort(); } catch (e) {} estado.controle = null; }
        if (estado.lista && estado.lista.parentNode) estado.lista.parentNode.removeChild(estado.lista);
        estado.lista = null;
        estado.itens = [];
        estado.ativo = -1;
        estado.seq++;
    }

    function criarLista(input) {
        var pai = input.parentElement;
        if (!pai) return null;
        if (window.getComputedStyle(pai).position === 'static') pai.style.position = 'relative';
        var lista = document.createElement('div');
        lista.className = 'cli-ac-lista';
        lista.setAttribute('role', 'listbox');
        // mousedown (e não click) para não perder o foco do input antes de escolher
        lista.addEventListener('mousedown', function (e) {
            e.preventDefault();
            var el = e.target.closest('.cli-ac-item');
            if (el) escolher(parseInt(el.getAttribute('data-i'), 10));
        });
        pai.appendChild(lista);
        return lista;
    }

    function desenhar(input, clientes, termo) {
        if (!estado.lista || estado.lista.parentNode !== input.parentElement) {
            if (estado.lista && estado.lista.parentNode) estado.lista.parentNode.removeChild(estado.lista);
            estado.lista = criarLista(input);
        }
        if (!estado.lista) return;
        estado.input = input;
        estado.itens = clientes;
        estado.ativo = -1;
        estado.lista.textContent = '';

        if (!clientes.length) {
            var vazio = document.createElement('div');
            vazio.className = 'cli-ac-vazio';
            vazio.textContent = 'Nenhum cliente encontrado para "' + termo + '". Preencha os dados para cadastrar.';
            estado.lista.appendChild(vazio);
            return;
        }
        clientes.forEach(function (c, i) {
            var item = document.createElement('div');
            item.className = 'cli-ac-item';
            item.setAttribute('role', 'option');
            item.setAttribute('data-i', String(i));
            var nome = document.createElement('div');
            nome.className = 'cli-ac-nome';
            nome.textContent = c.nome || '';
            var info = document.createElement('div');
            info.className = 'cli-ac-info';
            var partes = [];
            if (c.telefone) partes.push(formatarTelefone(c.telefone));
            if (c.origem === 'fiado') partes.push('cliente do fiado');
            info.textContent = partes.join(' · ') || 'sem telefone';
            item.appendChild(nome);
            item.appendChild(info);
            estado.lista.appendChild(item);
        });
    }

    function marcar(idx) {
        if (!estado.lista) return;
        var els = estado.lista.querySelectorAll('.cli-ac-item');
        if (!els.length) return;
        if (idx < 0) idx = els.length - 1;
        if (idx >= els.length) idx = 0;
        estado.ativo = idx;
        els.forEach(function (el, i) { el.classList.toggle('ativo', i === idx); });
        els[idx].scrollIntoView({ block: 'nearest' });
    }

    function preencher(input, attr, valor) {
        var sel = input.getAttribute(attr);
        if (!sel) return;
        var alvo = document.querySelector(sel);
        if (!alvo || valor === undefined || valor === null || valor === '') return;
        alvo.value = valor;
        alvo.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function escolher(idx) {
        var c = estado.itens[idx];
        var input = estado.input;
        if (!c || !input) return;
        input.value = c.nome || '';
        preencher(input, 'data-ac-telefone', c.telefone);
        preencher(input, 'data-ac-email', c.email);
        preencher(input, 'data-ac-cpf', c.cpf);
        input.dispatchEvent(new Event('change', { bubbles: true }));
        fechar();
    }

    function buscar(input) {
        var termo = input.value.trim();
        if (termo.length < MIN_CARACTERES) { fechar(); return; }
        if (estado.controle) { try { estado.controle.abort(); } catch (e) {} }
        var meu = ++estado.seq;
        estado.controle = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        fetch('mvc/ajax/clientes.php?action=buscar_por_nome&term=' + encodeURIComponent(termo),
              estado.controle ? { signal: estado.controle.signal, credentials: 'same-origin' } : { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (meu !== estado.seq || document.activeElement !== input) return;
                if (d && d.success) desenhar(input, d.clientes || [], termo);
            })
            .catch(function () { /* busca cancelada ou falhou: não atrapalha a digitação */ });
    }

    document.addEventListener('input', function (e) {
        var el = e.target;
        if (!el || !el.matches || !el.matches('input[data-cliente-ac]')) return;
        clearTimeout(estado.timer);
        estado.timer = setTimeout(function () { buscar(el); }, ATRASO_MS);
    });

    document.addEventListener('keydown', function (e) {
        var el = e.target;
        if (!el || !el.matches || !el.matches('input[data-cliente-ac]') || !estado.lista) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); marcar(estado.ativo + 1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); marcar(estado.ativo - 1); }
        else if (e.key === 'Enter' && estado.ativo >= 0) { e.preventDefault(); e.stopPropagation(); escolher(estado.ativo); }
        else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); fechar(); }
    }, true);

    document.addEventListener('focusout', function (e) {
        if (e.target && e.target.matches && e.target.matches('input[data-cliente-ac]')) {
            setTimeout(function () { if (document.activeElement !== e.target) fechar(); }, 150);
        }
    });
})();
