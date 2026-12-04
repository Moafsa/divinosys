<?php
/**
 * Modal NFC-e: emissão de nota fiscal com CPF/CNPJ, modo de descrição e impressão DANFE
 * Inclua este arquivo no final de qualquer view que precise emitir NFC-e.
 * Requer: Bootstrap 5, SweetAlert2, jQuery ou fetch API.
 *
 * Uso JS: abrirModalNfce(pedidoId, valorTotal)
 */
?>
<!-- Modal NFC-e -->
<div class="modal fade" id="modalNfce" tabindex="-1" aria-labelledby="modalNfceLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="modalNfceLabel">
                    <i class="fas fa-receipt me-2"></i> Emitir NFC-e
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">

                <!-- Wizard steps indicator -->
                <div class="d-flex mb-4 gap-2 align-items-center justify-content-center">
                    <span class="badge rounded-pill fs-6 nfce-step-badge" id="nfce-step-badge-1" style="background:#198754">1. Identificação</span>
                    <i class="fas fa-chevron-right text-muted"></i>
                    <span class="badge rounded-pill fs-6 nfce-step-badge bg-secondary" id="nfce-step-badge-2">2. Itens</span>
                    <i class="fas fa-chevron-right text-muted"></i>
                    <span class="badge rounded-pill fs-6 nfce-step-badge bg-secondary" id="nfce-step-badge-3">3. Resultado</span>
                </div>

                <!-- PASSO 1: CPF/CNPJ + modo -->
                <div id="nfce-passo-1">
                    <div class="mb-3">
                        <label class="form-label fw-bold">CPF/CNPJ do cliente <small class="text-muted fw-normal">(opcional)</small></label>
                        <input type="text" class="form-control form-control-lg" id="nfce-cpf-cnpj"
                               placeholder="000.000.000-00 ou 00.000.000/0000-00"
                               oninput="formatarCpfCnpjNfce(this)" maxlength="18">
                        <small class="text-muted">Deixe em branco para "consumidor não identificado"</small>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Forma de apresentação dos itens na nota</label>
                        <div class="d-flex flex-column gap-2">
                            <div class="form-check p-3 border rounded" style="cursor:pointer" onclick="document.getElementById('nfce-modo-detalhado').click()">
                                <input class="form-check-input" type="radio" name="nfce-modo" id="nfce-modo-detalhado" value="detalhado" checked>
                                <label class="form-check-label fw-bold" for="nfce-modo-detalhado">
                                    <i class="fas fa-list-ul me-2 text-primary"></i> Detalhado
                                    <small class="d-block text-muted fw-normal mt-1">Lista todos os produtos individualmente como no pedido</small>
                                </label>
                            </div>
                            <div class="form-check p-3 border rounded" style="cursor:pointer" onclick="document.getElementById('nfce-modo-agrupado').click()">
                                <input class="form-check-input" type="radio" name="nfce-modo" id="nfce-modo-agrupado" value="agrupado">
                                <label class="form-check-label fw-bold" for="nfce-modo-agrupado">
                                    <i class="fas fa-layer-group me-2 text-warning"></i> Agrupado por categoria
                                    <small class="d-block text-muted fw-normal mt-1">Ex: "Alimentos (5 itens) – R$45,00" + "Bebidas (3 itens) – R$18,00"</small>
                                </label>
                            </div>
                            <div class="form-check p-3 border rounded" style="cursor:pointer" onclick="document.getElementById('nfce-modo-simplificado').click()">
                                <input class="form-check-input" type="radio" name="nfce-modo" id="nfce-modo-simplificado" value="simplificado">
                                <label class="form-check-label fw-bold" for="nfce-modo-simplificado">
                                    <i class="fas fa-align-left me-2 text-secondary"></i> Simplificado (descrição livre)
                                    <small class="d-block text-muted fw-normal mt-1">Uma única linha com a descrição que você digitar. Total permanece correto.</small>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Campo de descrição livre (somente para simplificado) -->
                    <div id="nfce-descricao-livre-wrap" class="mb-3 d-none">
                        <label class="form-label fw-bold">Descrição do item</label>
                        <input type="text" class="form-control" id="nfce-descricao-livre"
                               placeholder="Ex: Almoço executivo, Jantar mesa 5, Refeição...">
                    </div>
                </div>

                <!-- PASSO 2: Preview dos itens -->
                <div id="nfce-passo-2" class="d-none">
                    <div class="alert alert-info py-2">
                        <i class="fas fa-eye me-1"></i> Prévia dos itens que constarão na nota
                    </div>
                    <div id="nfce-preview-itens">
                        <div class="text-center py-3"><div class="spinner-border text-success"></div></div>
                    </div>
                    <hr>
                    <div class="d-flex justify-content-between fw-bold fs-5">
                        <span>Total da nota:</span>
                        <span class="text-success" id="nfce-total-preview">R$ –</span>
                    </div>
                </div>

                <!-- PASSO 3: Resultado -->
                <div id="nfce-passo-3" class="d-none text-center">
                    <div id="nfce-resultado-ok" class="d-none">
                        <div class="text-success mb-3"><i class="fas fa-check-circle" style="font-size:4rem"></i></div>
                        <h4 class="text-success">NFC-e Autorizada!</h4>
                        <div class="bg-light rounded p-3 my-3 text-start">
                            <small class="text-muted d-block mb-1">Chave de Acesso:</small>
                            <code id="nfce-chave" class="fs-6 user-select-all" style="word-break:break-all"></code>
                        </div>
                        <button class="btn btn-success btn-lg me-2" onclick="imprimirDanfeNfce()">
                            <i class="fas fa-print me-2"></i> Imprimir DANFE
                        </button>
                        <button class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button>
                    </div>
                    <div id="nfce-resultado-erro" class="d-none">
                        <div class="text-danger mb-3"><i class="fas fa-times-circle" style="font-size:4rem"></i></div>
                        <h4 class="text-danger">Erro na emissão</h4>
                        <div class="alert alert-danger text-start" id="nfce-erro-msg"></div>
                        <button class="btn btn-secondary me-2" onclick="voltarPassoNfce(1)">
                            <i class="fas fa-arrow-left me-1"></i> Voltar
                        </button>
                        <button class="btn btn-outline-danger" data-bs-dismiss="modal">Fechar</button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary d-none" id="nfce-btn-voltar" onclick="voltarPassoNfce()">
                    <i class="fas fa-arrow-left me-1"></i> Voltar
                </button>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="nfce-btn-cancelar">Cancelar</button>
                <button type="button" class="btn btn-success" id="nfce-btn-avancar" onclick="avancarPassoNfce()">
                    Avançar <i class="fas fa-arrow-right ms-1"></i>
                </button>
                <button type="button" class="btn btn-success d-none" id="nfce-btn-emitir" onclick="emitirNfceConfirmado()">
                    <i class="fas fa-paper-plane me-1"></i> Emitir Nota
                </button>
            </div>
        </div>
    </div>
</div>

<!-- DANFE para impressão (preenchido via JS) -->
<div id="danfe-print-area" style="display:none">
    <div id="danfe-content"></div>
</div>

<script>
(function() {
    let _nfcePedidoId = null;
    let _nfceValorTotal = 0;
    let _nfcePasso = 1;
    let _nfceItensPreview = [];
    let _nfceChave = '';
    let _nfceNumero = '';

    window.abrirModalNfce = function(pedidoId, valorTotal) {
        _nfcePedidoId = pedidoId;
        _nfceValorTotal = parseFloat(valorTotal) || 0;
        _nfcePasso = 1;
        _nfceChave = '';

        // Reset UI
        document.getElementById('nfce-cpf-cnpj').value = '';
        document.getElementById('nfce-modo-detalhado').checked = true;
        document.getElementById('nfce-descricao-livre').value = '';
        document.getElementById('nfce-descricao-livre-wrap').classList.add('d-none');
        document.getElementById('nfce-resultado-ok').classList.add('d-none');
        document.getElementById('nfce-resultado-erro').classList.add('d-none');
        irParaPassoNfce(1);

        const modal = new bootstrap.Modal(document.getElementById('modalNfce'));
        modal.show();
    };

    window.avancarPassoNfce = function() {
        if (_nfcePasso === 1) {
            const modo = document.querySelector('input[name="nfce-modo"]:checked').value;
            if (modo === 'simplificado') {
                const desc = document.getElementById('nfce-descricao-livre').value.trim();
                if (!desc) { alert('Digite a descrição do item.'); return; }
            }
            irParaPassoNfce(2);
            carregarPreviewItens();
        } else if (_nfcePasso === 2) {
            irParaPassoNfce(3);
            emitirNfceConfirmado();
        }
    };

    window.voltarPassoNfce = function(destino) {
        irParaPassoNfce(destino || (_nfcePasso - 1));
    };

    function irParaPassoNfce(passo) {
        _nfcePasso = passo;
        document.getElementById('nfce-passo-1').classList.toggle('d-none', passo !== 1);
        document.getElementById('nfce-passo-2').classList.toggle('d-none', passo !== 2);
        document.getElementById('nfce-passo-3').classList.toggle('d-none', passo !== 3);

        document.getElementById('nfce-btn-avancar').classList.toggle('d-none', passo === 3);
        document.getElementById('nfce-btn-emitir').classList.add('d-none');
        document.getElementById('nfce-btn-voltar').classList.toggle('d-none', passo === 1 || passo === 3);
        document.getElementById('nfce-btn-cancelar').classList.toggle('d-none', passo === 3);

        if (passo === 2) {
            document.getElementById('nfce-btn-avancar').textContent = '';
            document.getElementById('nfce-btn-avancar').innerHTML = '<i class="fas fa-paper-plane me-1"></i> Emitir Nota';
        } else if (passo === 1) {
            document.getElementById('nfce-btn-avancar').innerHTML = 'Avançar <i class="fas fa-arrow-right ms-1"></i>';
        }

        // Badges
        ['1','2','3'].forEach(n => {
            const badge = document.getElementById('nfce-step-badge-' + n);
            badge.classList.remove('bg-secondary');
            badge.style.background = '';
            if (parseInt(n) < passo) {
                badge.style.background = '#6c757d';
            } else if (parseInt(n) === passo) {
                badge.style.background = '#198754';
            } else {
                badge.classList.add('bg-secondary');
            }
        });
    }

    function carregarPreviewItens() {
        const modo = document.querySelector('input[name="nfce-modo"]:checked').value;
        const desc = document.getElementById('nfce-descricao-livre').value.trim();

        document.getElementById('nfce-preview-itens').innerHTML =
            '<div class="text-center py-3"><div class="spinner-border text-success"></div></div>';

        fetch('mvc/ajax/fiscal_info.php?action=get_itens_pedido&pedido_id=' + _nfcePedidoId + '&modo=' + modo + '&descricao=' + encodeURIComponent(desc))
            .then(r => r.json())
            .then(data => {
                if (!data.success) {
                    document.getElementById('nfce-preview-itens').innerHTML =
                        '<div class="alert alert-warning">' + (data.error || 'Erro ao carregar itens') + '</div>';
                    return;
                }
                _nfceItensPreview = data.itens;
                renderTabelaEditavel(data.itens);
            })
            .catch(() => {
                document.getElementById('nfce-preview-itens').innerHTML =
                    '<div class="alert alert-danger">Erro de comunicação</div>';
            });
    }

    function renderTabelaEditavel(itens) {
        const rows = itens.map((item, i) => `
            <tr data-idx="${i}">
                <td style="min-width:140px">
                    <input type="text" class="form-control form-control-sm nfce-item-desc"
                           value="${escHtml(item.xProd)}" oninput="atualizarItemNfce(${i})">
                </td>
                <td style="width:70px">
                    <input type="number" class="form-control form-control-sm text-center nfce-item-qtd"
                           value="${item.qCom}" min="0.001" step="1" oninput="recalcularLinhaНфce(${i})">
                </td>
                <td style="width:110px">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text px-1">R$</span>
                        <input type="number" class="form-control form-control-sm nfce-item-unit"
                               value="${parseFloat(item.vUnCom).toFixed(2)}" min="0" step="0.01" oninput="recalcularLinhaНфce(${i})">
                    </div>
                </td>
                <td class="text-end fw-bold align-middle nfce-item-total" style="width:100px">
                    R$ ${formatarMoeda(item.vProd)}
                </td>
                <td style="width:36px">
                    <button class="btn btn-outline-danger btn-sm px-1 py-0" onclick="removerItemNfce(${i})" title="Remover">
                        <i class="fas fa-times"></i>
                    </button>
                </td>
            </tr>`).join('');

        document.getElementById('nfce-preview-itens').innerHTML = `
            <table class="table table-sm table-bordered mb-1" id="nfce-tabela-itens">
                <thead class="table-light">
                    <tr>
                        <th>Descrição</th>
                        <th class="text-center">Qtd</th>
                        <th>Unit.</th>
                        <th class="text-end">Total</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>${rows}</tbody>
            </table>
            <button class="btn btn-outline-secondary btn-sm mt-1" onclick="adicionarItemNfce()">
                <i class="fas fa-plus me-1"></i> Adicionar linha
            </button>`;

        recalcularTotalNfce();
    }

    function escHtml(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

    window.recalcularLinhaНфce = function(idx) {
        const rows = document.querySelectorAll('#nfce-tabela-itens tbody tr');
        const row = rows[idx];
        if (!row) return;
        const qtd = parseFloat(row.querySelector('.nfce-item-qtd').value) || 0;
        const unit = parseFloat(row.querySelector('.nfce-item-unit').value) || 0;
        const total = qtd * unit;
        row.querySelector('.nfce-item-total').textContent = 'R$ ' + formatarMoeda(total);
        recalcularTotalNfce();
    };

    window.atualizarItemNfce = function(idx) { recalcularTotalNfce(); };

    function recalcularTotalNfce() {
        let soma = 0;
        document.querySelectorAll('#nfce-tabela-itens tbody tr').forEach(row => {
            const qtd = parseFloat(row.querySelector('.nfce-item-qtd')?.value) || 0;
            const unit = parseFloat(row.querySelector('.nfce-item-unit')?.value) || 0;
            soma += qtd * unit;
        });
        document.getElementById('nfce-total-preview').textContent = 'R$ ' + formatarMoeda(soma);
    }

    window.removerItemNfce = function(idx) {
        const rows = document.querySelectorAll('#nfce-tabela-itens tbody tr');
        if (rows.length <= 1) { alert('A nota precisa de pelo menos 1 item.'); return; }
        rows[idx]?.remove();
        // Re-index data-idx
        document.querySelectorAll('#nfce-tabela-itens tbody tr').forEach((r, i) => {
            r.setAttribute('data-idx', i);
            r.querySelector('.nfce-item-qtd').setAttribute('oninput', `recalcularLinhaНфce(${i})`);
            r.querySelector('.nfce-item-unit').setAttribute('oninput', `recalcularLinhaНфce(${i})`);
            r.querySelector('button').setAttribute('onclick', `removerItemNfce(${i})`);
        });
        recalcularTotalNfce();
    };

    window.adicionarItemNfce = function() {
        const tbody = document.querySelector('#nfce-tabela-itens tbody');
        const idx = tbody.querySelectorAll('tr').length;
        const tr = document.createElement('tr');
        tr.setAttribute('data-idx', idx);
        tr.innerHTML = `
            <td><input type="text" class="form-control form-control-sm nfce-item-desc" value="ITEM" oninput="atualizarItemNfce(${idx})"></td>
            <td><input type="number" class="form-control form-control-sm text-center nfce-item-qtd" value="1" min="0.001" step="1" oninput="recalcularLinhaНфce(${idx})"></td>
            <td><div class="input-group input-group-sm"><span class="input-group-text px-1">R$</span><input type="number" class="form-control form-control-sm nfce-item-unit" value="0.00" min="0" step="0.01" oninput="recalcularLinhaНфce(${idx})"></div></td>
            <td class="text-end fw-bold align-middle nfce-item-total">R$ 0,00</td>
            <td><button class="btn btn-outline-danger btn-sm px-1 py-0" onclick="removerItemNfce(${idx})" title="Remover"><i class="fas fa-times"></i></button></td>`;
        tbody.appendChild(tr);
    };

    function coletarItensEditados() {
        const itens = [];
        document.querySelectorAll('#nfce-tabela-itens tbody tr').forEach((row, i) => {
            const desc = row.querySelector('.nfce-item-desc').value.trim().toUpperCase() || 'ITEM';
            const qtd  = parseFloat(row.querySelector('.nfce-item-qtd').value) || 1;
            const unit = parseFloat(row.querySelector('.nfce-item-unit').value) || 0;
            itens.push({
                cProd:  String(i + 1),
                xProd:  desc,
                NCM:    '21069090',
                CFOP:   '5102',
                uCom:   'UN',
                qCom:   qtd,
                vUnCom: unit,
                vProd:  Math.round(qtd * unit * 100) / 100,
                CSOSN:  '102',
            });
        });
        return itens;
    }

    window.emitirNfceConfirmado = function() {
        const modo = document.querySelector('input[name="nfce-modo"]:checked').value;
        const cpfCnpj = document.getElementById('nfce-cpf-cnpj').value.replace(/\D/g,'');
        const desc = document.getElementById('nfce-descricao-livre').value.trim();
        const itensEditados = coletarItensEditados();

        irParaPassoNfce(3);
        document.getElementById('nfce-resultado-ok').classList.add('d-none');
        document.getElementById('nfce-resultado-erro').classList.add('d-none');
        document.getElementById('nfce-passo-3').innerHTML = `
            <div class="text-center py-4">
                <div class="spinner-border text-success mb-3" style="width:3rem;height:3rem"></div>
                <p class="text-muted">Comunicando com SEFAZ-RS...</p>
            </div>`;

        fetch('mvc/ajax/fiscal_info.php?action=emitir_nfce', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({
                pedido_id: _nfcePedidoId,
                cpf_cnpj: cpfCnpj || null,
                modo: modo,
                descricao: desc || null,
                itens_override: itensEditados.length ? itensEditados : null
            })
        })
        .then(r => r.json())
        .then(data => {
            document.getElementById('nfce-passo-3').innerHTML = `
                <div id="nfce-resultado-ok" class="d-none"></div>
                <div id="nfce-resultado-erro" class="d-none"></div>`;

            // Rebuild the step-3 content
            document.getElementById('nfce-passo-3').innerHTML = `
                <div id="nfce-resultado-ok" class="${data.success ? '' : 'd-none'}">
                    <div class="text-success mb-2"><i class="fas fa-check-circle" style="font-size:3.5rem"></i></div>
                    <h4 class="text-success">NFC-e Autorizada!</h4>
                    <div class="text-muted mb-3">Nota Nº <strong class="text-dark">${data.numero || '–'}</strong></div>
                    <div class="bg-light rounded p-2 my-2 text-start">
                        <small class="text-muted d-block mb-1">Chave de Acesso:</small>
                        <code class="small user-select-all" style="word-break:break-all;font-size:10px">${data.chave || ''}</code>
                    </div>
                    <p class="text-muted small">O QR Code para verificação estará disponível no cupom impresso.</p>
                    <button class="btn btn-success btn-lg me-2" onclick="imprimirDanfeNfce()">
                        <i class="fas fa-print me-2"></i> Imprimir Cupom (DANFE)
                    </button>
                    <button class="btn btn-outline-secondary" data-bs-dismiss="modal">Fechar</button>
                </div>
                <div id="nfce-resultado-erro" class="${data.success ? 'd-none' : ''}">
                    <div class="text-danger mb-3"><i class="fas fa-times-circle" style="font-size:4rem"></i></div>
                    <h4 class="text-danger">Erro na emissão</h4>
                    <div class="alert alert-danger text-start">${data.error || 'Erro desconhecido'}</div>
                    <button class="btn btn-secondary me-2" onclick="location.reload()">
                        <i class="fas fa-arrow-left me-1"></i> Tentar novamente
                    </button>
                    <button class="btn btn-outline-danger" data-bs-dismiss="modal">Fechar</button>
                </div>`;

            if (data.success) {
                _nfceChave = data.chave;
                _nfceNumero = data.numero;
                _nfceItensParaImpressao = data.itens || _nfceItensPreview;
                _nfceQrCode    = data.qrcode    || '';
                _nfceEmitente  = data.emitente  || {};
                _nfceTpAmb     = data.tpAmb     || 2;
                _nfceTotalNota = data.totalNota  || _nfceValorTotal;
            }
        })
        .catch(err => {
            document.getElementById('nfce-passo-3').innerHTML = `
                <div class="text-danger mb-3"><i class="fas fa-times-circle" style="font-size:4rem"></i></div>
                <h4 class="text-danger">Erro de comunicação</h4>
                <div class="alert alert-danger">${err.message}</div>
                <button class="btn btn-outline-danger" data-bs-dismiss="modal">Fechar</button>`;
        });
    };

    // Radio mode change handler
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('input[name="nfce-modo"]').forEach(r => {
            r.addEventListener('change', function() {
                document.getElementById('nfce-descricao-livre-wrap').classList.toggle('d-none', this.value !== 'simplificado');
            });
        });
    });

    window.imprimirDanfeNfce = function() {
        const chave   = _nfceChave;
        const numero  = _nfceNumero;
        const itens   = _nfceItensParaImpressao || [];
        const total   = _nfceTotalNota || itens.reduce((s,i) => s + parseFloat(i.vProd||0), 0) || _nfceValorTotal;
        const qrCode  = _nfceQrCode;
        const emit    = _nfceEmitente;
        const isHom   = _nfceTpAmb === 2;

        const cnpjFmt = (v) => v.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/,'$1.$2.$3/$4-$5');
        const chaveFmt = chave ? chave.replace(/(\d{4})(?=\d)/g,'$1 ') : '';

        const linhasItens = itens.map(i => {
            const qt  = parseFloat(i.qCom  || 0);
            const un  = parseFloat(i.vUnCom|| 0);
            const vp  = parseFloat(i.vProd || qt*un);
            return `<tr>
                <td colspan="2" style="padding-bottom:0">${i.xProd}</td>
            </tr><tr>
                <td style="padding-left:4px;color:#555">${qt % 1 === 0 ? qt : qt.toFixed(3)} x R$ ${formatarMoeda(un)}</td>
                <td style="text-align:right;font-weight:bold">R$ ${formatarMoeda(vp)}</td>
            </tr>`;
        }).join('');

        const now = new Date().toLocaleString('pt-BR');
        const fantasia  = emit.xFant && emit.xFant !== emit.xNome ? emit.xFant : '';
        const razao     = emit.xNome || 'D FERREIRA DOS SANTOS E CIA LTDA';
        const nomeTitle = fantasia || razao;
        const nomeSubt  = fantasia ? razao : '';

        const qrImg = qrCode
            ? `<img src="https://api.qrserver.com/v1/create-qr-code/?size=180x180&data=${encodeURIComponent(qrCode)}" class="qr" alt="QR Code">`
            : '<p class="xs c">QR Code indisponível</p>';

        const html = `<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>NFC-e ${numero}</title>
<style>
  @page { margin: 4mm; }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    font-family: 'Courier New', Courier, monospace;
    font-size: 8.5pt;
    line-height: 1.3;
    color: #000;
    background: #fff;
  }
  .c   { text-align: center; }
  .r   { text-align: right; }
  .b   { font-weight: bold; }
  .sm  { font-size: 7.5pt; }
  .xs  { font-size: 7pt; color: #333; }
  .lg  { font-size: 11pt; }
  hr   { border: none; border-top: 1px dashed #000; margin: 4px 0; }
  .solid { border-top: 1px solid #000; }
  table { width: 100%; border-collapse: collapse; }
  td   { padding: 1px 0; vertical-align: top; }
  .hom { background:#000; color:#fff; text-align:center; font-weight:bold;
         font-size:7pt; padding:3px 2px; margin-bottom:5px; }
  .chave { font-size: 6.5pt; word-break: break-all; letter-spacing: 0.3px; }
  .qr  { display: block; margin: 5px auto; max-width: 55%; height: auto; }
  .tot { font-size: 12pt; font-weight: bold; }
</style>
</head><body>

${isHom ? '<div class="hom">★ EMITIDA EM AMBIENTE DE HOMOLOGAÇÃO — SEM VALOR FISCAL ★</div>' : ''}

<div class="c b lg">${nomeTitle}</div>
${nomeSubt ? `<div class="c sm">${nomeSubt}</div>` : ''}
<div class="c sm">CNPJ: ${emit.CNPJ ? cnpjFmt(emit.CNPJ) : '67.985.913/0001-85'} &nbsp; IE: ${emit.IE || '048/0058431'}</div>
<div class="c sm">${emit.xLgr || 'AV 25 DE JULHO'}, ${emit.nro || '1956'} – ${emit.xBairro || 'CENTRO'}</div>
<div class="c sm">${emit.xMun || 'FLORES DA CUNHA'}/${emit.UF || 'RS'} – CEP ${emit.CEP || '95270-000'}</div>

<hr>
<div class="c b">DOCUMENTO AUXILIAR DA NFC-e</div>
<div class="c sm">Nota Fiscal Eletrônica ao Consumidor Final</div>
<div class="c sm">Nº ${numero || '–'} &nbsp;&nbsp; ${now}</div>
<hr>

<table>
  <tr class="b solid"><td>DESCRIÇÃO</td><td class="r">VL TOTAL</td></tr>
  ${linhasItens}
</table>

<hr class="solid">
<table>
  <tr><td class="b">TOTAL</td><td class="r tot">R$ ${formatarMoeda(total)}</td></tr>
  <tr class="sm"><td>Forma de pagamento</td><td class="r">Dinheiro</td></tr>
</table>
<hr>

<div class="c sm b">Consumidor não identificado</div>
<hr>

<div class="c sm b">CONSULTE ESTA NOTA PELO QR CODE</div>
${qrImg}
<div class="c xs">www.sefaz.rs.gov.br/NFCE</div>

<hr>
<div class="c xs b">CHAVE DE ACESSO</div>
<div class="c chave">${chaveFmt}</div>
<hr>
<div class="c xs">Protocolo: ${chave ? chave.substring(34,43) : ''} &nbsp; ${now}</div>

<script>
  window.addEventListener('load', function() {
    var imgs = document.querySelectorAll('img');
    if (imgs.length) {
      var loaded = 0;
      imgs.forEach(function(img) {
        if (img.complete) { loaded++; if (loaded === imgs.length) window.print(); }
        else {
          img.onload = img.onerror = function() { loaded++; if (loaded === imgs.length) window.print(); };
        }
      });
    } else {
      window.print();
    }
    window.onafterprint = function() { window.close(); };
  });
<\/script>
</body></html>`;

        const win = window.open('', '_blank', 'width=400,height=700');
        win.document.write(html);
        win.document.close();
    };

    window.cancelarNotaFiscal = function(notaId, numero) {
        Swal.fire({
            title: 'Cancelar NFC-e Nº ' + numero,
            html: `<div class="text-start">
                <p class="text-muted small mb-2">Informe o motivo do cancelamento (mínimo 15 caracteres):</p>
                <textarea id="swal-xjust" class="form-control" rows="3" maxlength="255"
                    placeholder="Ex: Erro no lançamento do pedido..."></textarea>
                <div class="text-muted small mt-1" id="swal-char-count">0/255</div>
            </div>`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            confirmButtonText: 'Confirmar cancelamento',
            cancelButtonText: 'Voltar',
            didOpen: () => {
                const ta = document.getElementById('swal-xjust');
                ta.addEventListener('input', () => {
                    document.getElementById('swal-char-count').textContent = ta.value.length + '/255';
                });
            },
            preConfirm: () => {
                const xJust = document.getElementById('swal-xjust').value.trim();
                if (xJust.length < 15) {
                    Swal.showValidationMessage('A justificativa precisa ter ao menos 15 caracteres.');
                    return false;
                }
                return xJust;
            }
        }).then(result => {
            if (!result.isConfirmed) return;
            Swal.fire({ title: 'Cancelando...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

            fetch('mvc/ajax/fiscal_info.php?action=cancelar_nfce', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ nota_id: notaId, xJust: result.value })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({ icon: 'success', title: 'Nota cancelada!', text: data.message || '' })
                        .then(() => location.reload());
                } else {
                    Swal.fire({ icon: 'error', title: 'Erro ao cancelar', text: data.error || 'Erro desconhecido' });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: 'Erro de comunicação' }));
        });
    };

    window.formatarCpfCnpjNfce = function(input) {
        let v = input.value.replace(/\D/g,'');
        if (v.length <= 11) {
            v = v.replace(/(\d{3})(\d{3})(\d{3})(\d{2})/, '$1.$2.$3-$4');
        } else {
            v = v.replace(/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/, '$1.$2.$3/$4-$5');
        }
        input.value = v;
    };

    function formatarMoeda(v) {
        return parseFloat(v || 0).toFixed(2).replace('.', ',');
    }

    let _nfceItensParaImpressao = [];
    let _nfceQrCode = '';
    let _nfceEmitente = {};
    let _nfceTpAmb = 2;
    let _nfceTotalNota = 0;
})();
</script>
