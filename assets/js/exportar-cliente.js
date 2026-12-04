/* Exportar o histórico completo de um cliente (pedidos, o que foi pedido e forma de pagamento).
   Uso: botão com class="js-historico" data-ref="f-12|345" data-nome="Fulano" */
window.ExportarCliente = (function () {
    'use strict';

    const esc = (t) => String(t == null ? '' : t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function montarUrl(ref, formato) {
        const p = new URLSearchParams({ cliente: String(ref), formato: formato });
        if (document.getElementById('ehPeriodo').checked) {
            const ini = document.getElementById('ehIni').value, fim = document.getElementById('ehFim').value;
            if (ini) p.set('data_inicio', ini);
            if (fim) p.set('data_fim', fim);
        }
        if (document.getElementById('ehAbertos').checked) p.set('abertos', '1');
        return 'api/exportar_cliente.php?' + p.toString();
    }

    function periodoValido() {
        if (!document.getElementById('ehPeriodo').checked) return true;
        const ini = document.getElementById('ehIni').value, fim = document.getElementById('ehFim').value;
        if (ini && fim && ini > fim) { Swal.showValidationMessage('A data inicial é maior que a final'); return false; }
        return true;
    }

    function abrir(ref, nome) {
        Swal.fire({
            // dentro de um modal do Bootstrap, o aviso precisa ficar dentro dele para os campos aceitarem digitação
            target: document.querySelector('.modal.show') || document.body,
            title: 'Exportar histórico',
            html:
                '<div class="text-start">' +
                '<p class="mb-2"><b>' + esc(nome) + '</b><br><small class="text-muted">Todos os pedidos, o que foi pedido em cada um e as formas de pagamento.</small></p>' +
                '<div class="form-check"><input class="form-check-input" type="radio" name="ehTipo" id="ehTudo" checked><label class="form-check-label" for="ehTudo">Todo o histórico</label></div>' +
                '<div class="form-check mb-2"><input class="form-check-input" type="radio" name="ehTipo" id="ehPeriodo"><label class="form-check-label" for="ehPeriodo">Escolher período</label></div>' +
                '<div class="row g-2 mb-2" id="ehDatas" style="display:none">' +
                '<div class="col-6"><label class="form-label mb-0 small">De</label><input type="date" class="form-control form-control-sm" id="ehIni"></div>' +
                '<div class="col-6"><label class="form-label mb-0 small">Até</label><input type="date" class="form-control form-control-sm" id="ehFim"></div></div>' +
                '<div class="form-check"><input class="form-check-input" type="checkbox" id="ehAbertos"><label class="form-check-label" for="ehAbertos">Somente o que está em aberto</label></div>' +
                '</div>',
            showDenyButton: true,
            showCancelButton: true,
            confirmButtonText: '<i class="fas fa-file-pdf"></i> Baixar PDF',
            denyButtonText: '<i class="fas fa-file-excel"></i> Planilha (Excel)',
            cancelButtonText: 'Fechar',
            confirmButtonColor: '#d9480f',
            denyButtonColor: '#198754',
            didOpen: () => {
                const alterna = () => { document.getElementById('ehDatas').style.display = document.getElementById('ehPeriodo').checked ? 'flex' : 'none'; };
                document.getElementById('ehTudo').addEventListener('change', alterna);
                document.getElementById('ehPeriodo').addEventListener('change', alterna);
            },
            preConfirm: () => { if (!periodoValido()) return false; window.location.href = montarUrl(ref, 'pdf'); return true; },
            preDeny: () => { if (!periodoValido()) return false; window.location.href = montarUrl(ref, 'csv'); return true; }
        });
    }

    document.addEventListener('click', (ev) => {
        const b = ev.target.closest && ev.target.closest('.js-historico');
        if (!b) return;
        ev.preventDefault();
        abrir(b.dataset.ref, b.dataset.nome);
    });

    return { abrir: abrir };
})();
