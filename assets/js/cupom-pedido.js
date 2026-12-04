/* Cupom do pedido — UM único layout (o da pipeline de pedidos), usado em todos os lugares que imprimem:
   pipeline, tela de pedido, celular e Central de Impressão. */
window.CupomPedido = (function () {
    'use strict';

    const esc = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const dinheiro = (v) => 'R$ ' + (parseFloat(v) || 0).toFixed(2).replace('.', ',');
    const lista = (v) => Array.isArray(v) ? v.filter(Boolean) : (typeof v === 'string' ? v.split(',').map((s) => s.trim()).filter(Boolean) : []);

    /**
     * d = {
     *   est: {nome, endereco, telefone},
     *   numero, data, hora, tipoTexto, cliente, telefone, endereco, atendente,
     *   itens: [{qtd, nome, unit, tamanho, com:[], sem:[], obs}],
     *   total, observacao,
     *   largura (mm, só para impressora térmica), vias, semPrecos, rotuloVia, reimpressao
     * }
     */
    function html(d) {
        const est = d.est || {};
        const largura = d.largura ? Number(d.largura) : null;
        const vias = Math.max(1, d.vias || 1);

        let itens = '';
        (d.itens || []).forEach((i) => {
            const com = lista(i.com), sem = lista(i.sem);
            itens += '<div class="item"><div class="item-nome">' + esc(i.qtd) + 'x ' + esc(i.nome || 'Produto') + (i.tamanho && i.tamanho !== 'normal' ? ' (' + esc(i.tamanho) + ')' : '') + '</div>' +
                (d.semPrecos ? '' : '<div class="item-detalhes">' + dinheiro(i.unit) + '</div>');
            if (com.length) itens += '<div class="modificacoes">' + com.map((x) => '<div class="adicionado">+ ' + esc(x) + '</div>').join('') + '</div>';
            if (sem.length) itens += '<div class="modificacoes">' + sem.map((x) => '<div class="removido">- ' + esc(x) + '</div>').join('') + '</div>';
            if (i.obs) itens += '<div class="item-detalhes">Obs: ' + esc(i.obs) + '</div>';
            itens += '</div>';
        });

        const corpo = '<div class="header">' +
            '<div class="empresa">' + esc(String(est.nome || '').toUpperCase()) + '</div>' +
            (est.endereco ? '<div class="endereco">' + esc(est.endereco) + '</div>' : '') +
            (est.telefone ? '<div class="endereco">Tel: ' + esc(est.telefone) + '</div>' : '') +
            '</div>' +
            '<div class="pedido-info"><strong>PEDIDO #' + esc(d.numero) + '</strong><br>' +
            'Data/Hora: ' + esc(d.data || '') + ' ' + esc(d.hora || '') + '<br>' +
            esc(d.tipoTexto || '') + '<br>' +
            (d.cliente ? 'Cliente: ' + esc(d.cliente) : '') +
            (d.telefone ? '<br>Telefone: ' + esc(d.telefone) : '') +
            (d.endereco ? '<br>Entrega: ' + esc(d.endereco) : '') +
            (d.atendente ? '<br>Atendente: ' + esc(d.atendente) : '') +
            (d.rotuloVia ? '<br>Via: ' + esc(d.rotuloVia) : '') + '</div>' +
            '<div class="itens"><strong>ITENS DO PEDIDO:</strong><br>' + itens + '</div>' +
            (d.semPrecos ? '' : '<div class="total"><strong>TOTAL: ' + dinheiro(d.total) + '</strong></div>') +
            (d.observacao ? '<div class="observacao"><strong>OBSERVAÇÃO:</strong> ' + esc(d.observacao) + '</div>' : '') +
            '<div class="footer">' + (d.reimpressao ? '*** REIMPRESSÃO ***<br>' : '') + 'Obrigado pela preferência!<br>Volte sempre!</div>';

        let paginas = '';
        for (let v = 0; v < vias; v++) paginas += '<div class="via' + (v < vias - 1 ? ' quebra' : '') + '">' + corpo + '</div>';

        const css = "body { font-family: 'Courier New', monospace; font-size: 16px; margin: 0; padding: 15px; line-height: 1.4; }" +
            '.header { text-align: center; border-bottom: 2px solid #000; padding-bottom: 15px; margin-bottom: 15px; }' +
            '.empresa { font-weight: bold; font-size: 20px; margin-bottom: 5px; }' +
            '.endereco { font-size: 14px; margin-bottom: 10px; }' +
            '.pedido-info { margin: 15px 0; font-size: 16px; font-weight: bold; }' +
            '.item { margin: 8px 0; padding: 5px 0; border-bottom: 1px dotted #ccc; }' +
            '.item-nome { font-weight: bold; font-size: 18px; color: #000; }' +
            '.item-detalhes { font-size: 16px; margin-left: 15px; margin-top: 5px; }' +
            '.modificacoes { margin-left: 25px; font-size: 15px; margin-top: 8px; }' +
            '.adicionado { color: #006400; font-weight: bold; } .removido { color: #DC143C; font-weight: bold; }' +
            '.total { border-top: 2px solid #000; padding-top: 15px; margin-top: 20px; font-weight: bold; font-size: 20px; text-align: center; }' +
            '.footer { text-align: center; margin-top: 25px; font-size: 14px; font-weight: bold; }' +
            '.observacao { margin-top: 15px; padding: 10px; background-color: #f0f0f0; border: 1px solid #000; font-size: 16px; font-weight: bold; }' +
            '.quebra { page-break-after: always; }' +
            '@media print { body { margin: 0; padding: 10px; font-size: 14px; } .item-nome { font-size: 16px; } .total { font-size: 18px; } }' +
            // impressora térmica: largura do papel e fonte um pouco menor no rolo de 58 mm
            (largura ? '@page { size: ' + largura + 'mm auto; margin: 0; } * { box-sizing: border-box; } body { width: ' + largura + 'mm; }' + (largura <= 58 ? ' body { zoom: .82; }' : '') : '');

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Cupom Fiscal - Pedido #' + esc(d.numero) + '</title><style>' + css + '</style></head><body>' + paginas + '</body></html>';
    }

    /** Abre a janela e imprime (mesmo comportamento da pipeline). */
    function janela(htmlStr) {
        const w = window.open('', '_blank', 'width=400,height=600,scrollbars=yes,resizable=yes');
        if (!w) {
            alert('Erro: Não foi possível abrir janela de impressão. Verifique se o popup está bloqueado.');
            return;
        }
        w.document.write(htmlStr);
        w.document.close();
        let impresso = false;
        const imprimir = () => {
            if (impresso || w.closed) return;
            impresso = true;
            try {
                w.focus();
                w.print();
                setTimeout(() => { try { w.close(); } catch (e) {} }, 3000);
            } catch (e) {
                console.error('Erro ao imprimir:', e);
                alert('Erro ao imprimir. Verifique se há uma impressora configurada.');
            }
        };
        w.addEventListener('load', () => setTimeout(imprimir, 500));
        setTimeout(imprimir, 1500); // plano B caso o evento "load" não dispare
    }

    function tipoTexto(p) {
        if (p.idmesa && p.idmesa !== '999' && p.idmesa !== '998') return 'Mesa: ' + p.idmesa;
        if (p.idmesa === '998') return 'RETIRADA NO BALCÃO';
        return 'DELIVERY';
    }

    /** Busca o pedido no servidor e imprime no layout da pipeline. */
    function imprimirPorId(pedidoId, est) {
        return fetch('mvc/ajax/pedidos.php?buscar_pedido=1&pedido_id=' + encodeURIComponent(pedidoId), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => r.json())
            .then((data) => {
                if (!data.success) throw new Error(data.message || 'Erro ao carregar dados do pedido para impressão');
                const p = data.pedido;
                janela(html({
                    est: est || (typeof estabelecimento !== 'undefined' ? estabelecimento : {}),
                    numero: p.idpedido, data: p.data, hora: p.hora_pedido, tipoTexto: tipoTexto(p),
                    cliente: p.cliente, telefone: p.telefone_cliente, atendente: p.usuario_nome,
                    itens: (data.itens || []).map((i) => ({ qtd: i.quantidade, nome: i.nome_produto, unit: i.valor_unitario, com: i.ingredientes_com, sem: i.ingredientes_sem, obs: i.observacao })),
                    total: p.valor_total, observacao: p.observacao
                }));
            })
            .catch((e) => {
                console.error('Erro ao imprimir pedido:', e);
                if (window.Swal) Swal.fire('Erro', 'Erro ao imprimir pedido', 'error'); else alert('Erro ao imprimir pedido');
            });
    }

    return { html: html, janela: janela, imprimirPorId: imprimirPorId };
})();
