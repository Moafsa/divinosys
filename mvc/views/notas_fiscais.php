<?php
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php?view=login');
    exit;
}

$tenantId = $_SESSION['tenant_id'] ?? null;
$filialId = $_SESSION['filial_id'] ?? null;

if (!$tenantId) {
    echo '<div class="alert alert-danger">Sessão inválida.</div>';
    return;
}

// Paginação
$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

// Filtros
$statusFiltro = $_GET['status'] ?? '';
$buscaFiltro  = trim($_GET['busca'] ?? '');

require_once __DIR__ . '/../../system/Database.php';
$db   = \System\Database::getInstance();
$conn = $db->getConnection();

// Condições
$where  = ['nf.tenant_id = ?'];
$params = [$tenantId];
if ($filialId) { $where[] = '(nf.filial_id = ? OR nf.filial_id IS NULL)'; $params[] = $filialId; }
if ($statusFiltro) { $where[] = 'nf.status = ?'; $params[] = $statusFiltro; }
if ($buscaFiltro)  { $where[] = '(nf.chave_acesso ILIKE ? OR CAST(nf.numero_nota AS TEXT) ILIKE ?)'; $params[] = "%$buscaFiltro%"; $params[] = "%$buscaFiltro%"; }

$whereStr = implode(' AND ', $where);

// Total
$stmtCount = $conn->prepare("SELECT COUNT(*) FROM notas_fiscais nf WHERE $whereStr");
$stmtCount->execute($params);
$total = (int)$stmtCount->fetchColumn();
$totalPages = max(1, ceil($total / $perPage));

// Dados
$paramsPaged = array_merge($params, [$perPage, $offset]);
$stmtNF = $conn->prepare(
    "SELECT nf.*, p.idpedido, p.valor_total as pedido_valor
     FROM notas_fiscais nf
     LEFT JOIN pedido p ON nf.pedido_id = p.idpedido
     WHERE $whereStr
     ORDER BY nf.created_at DESC
     LIMIT ? OFFSET ?"
);
$stmtNF->execute($paramsPaged);
$notas = $stmtNF->fetchAll(\PDO::FETCH_ASSOC);

function statusBadge($s) {
    return match($s) {
        'issued'     => '<span class="badge bg-success">Autorizada</span>',
        'cancelled'  => '<span class="badge bg-danger">Cancelada</span>',
        'error'      => '<span class="badge bg-danger">Erro</span>',
        default      => '<span class="badge bg-secondary">' . htmlspecialchars($s) . '</span>',
    };
}
?>

<div class="container-fluid mt-4">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <h4 class="mb-0"><i class="fas fa-receipt me-2 text-success"></i> Notas Fiscais Eletrônicas (NFC-e)</h4>
        <a href="index.php?view=configuracoes" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-arrow-left me-1"></i> Voltar
        </a>
    </div>

    <!-- Filtros -->
    <form method="GET" action="index.php" class="card card-body mb-4 p-3">
        <input type="hidden" name="view" value="notas_fiscais">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small text-muted mb-1">Buscar por chave ou número</label>
                <input type="text" name="busca" class="form-control form-control-sm" value="<?= htmlspecialchars($buscaFiltro) ?>" placeholder="Chave de acesso ou Nº da nota...">
            </div>
            <div class="col-md-3">
                <label class="form-label small text-muted mb-1">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">Todos</option>
                    <option value="issued"    <?= $statusFiltro === 'issued'    ? 'selected' : '' ?>>Autorizadas</option>
                    <option value="cancelled" <?= $statusFiltro === 'cancelled' ? 'selected' : '' ?>>Canceladas</option>
                    <option value="error"     <?= $statusFiltro === 'error'     ? 'selected' : '' ?>>Com erro</option>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary btn-sm w-100">
                    <i class="fas fa-search me-1"></i> Filtrar
                </button>
            </div>
            <?php if ($buscaFiltro || $statusFiltro): ?>
            <div class="col-md-2">
                <a href="index.php?view=notas_fiscais" class="btn btn-outline-secondary btn-sm w-100">
                    <i class="fas fa-times me-1"></i> Limpar
                </a>
            </div>
            <?php endif; ?>
        </div>
    </form>

    <!-- Resumo -->
    <div class="row g-3 mb-4">
        <?php
        $stmtRes = $conn->prepare("SELECT status, COUNT(*) as qtd, COALESCE(SUM(valor_total),0) as total FROM notas_fiscais WHERE tenant_id = ? GROUP BY status");
        $stmtRes->execute([$tenantId]);
        $resumo = [];
        foreach ($stmtRes->fetchAll(\PDO::FETCH_ASSOC) as $r) { $resumo[$r['status']] = $r; }
        $autorizadas = $resumo['issued'] ?? ['qtd'=>0,'total'=>0];
        $canceladas  = $resumo['cancelled'] ?? ['qtd'=>0,'total'=>0];
        ?>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="rounded-circle bg-success bg-opacity-10 p-3">
                        <i class="fas fa-check-circle text-success fs-4"></i>
                    </div>
                    <div>
                        <div class="text-muted small">Autorizadas</div>
                        <div class="fw-bold fs-5"><?= $autorizadas['qtd'] ?></div>
                        <div class="text-success small">R$ <?= number_format($autorizadas['total'], 2, ',', '.') ?></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="rounded-circle bg-danger bg-opacity-10 p-3">
                        <i class="fas fa-times-circle text-danger fs-4"></i>
                    </div>
                    <div>
                        <div class="text-muted small">Canceladas</div>
                        <div class="fw-bold fs-5"><?= $canceladas['qtd'] ?></div>
                        <div class="text-danger small">R$ <?= number_format($canceladas['total'], 2, ',', '.') ?></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="rounded-circle bg-primary bg-opacity-10 p-3">
                        <i class="fas fa-receipt text-primary fs-4"></i>
                    </div>
                    <div>
                        <div class="text-muted small">Total emitido</div>
                        <div class="fw-bold fs-5"><?= $total ?> nota<?= $total !== 1 ? 's' : '' ?></div>
                        <div class="text-primary small"><?= $totalPages ?> página<?= $totalPages !== 1 ? 's' : '' ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Tabela -->
    <div class="card shadow-sm">
        <div class="card-body p-0">
            <?php if (empty($notas)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-receipt fs-1 mb-3 d-block opacity-25"></i>
                    <p>Nenhuma nota fiscal encontrada.</p>
                    <?php if (!$buscaFiltro && !$statusFiltro): ?>
                        <small>As notas emitidas aparecerão aqui.</small>
                    <?php endif; ?>
                </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Nº</th>
                            <th>Série</th>
                            <th>Pedido</th>
                            <th>Valor</th>
                            <th>Status</th>
                            <th>Emissão</th>
                            <th>Chave de Acesso</th>
                            <th class="text-center">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($notas as $nota): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($nota['numero_nota'] ?? '–') ?></strong></td>
                            <td><?= htmlspecialchars($nota['serie_nota'] ?? '1') ?></td>
                            <td>
                                <?php if ($nota['pedido_id']): ?>
                                    <a href="index.php?view=fechar_pedido&pedido_id=<?= $nota['pedido_id'] ?>" class="text-decoration-none">
                                        #<?= $nota['pedido_id'] ?>
                                    </a>
                                <?php else: ?>–<?php endif; ?>
                            </td>
                            <td>R$ <?= number_format((float)($nota['valor_total'] ?? 0), 2, ',', '.') ?></td>
                            <td><?= statusBadge($nota['status'] ?? '') ?></td>
                            <td><?= $nota['data_emissao'] ? date('d/m/Y H:i', strtotime($nota['data_emissao'])) : '–' ?></td>
                            <td>
                                <?php if (!empty($nota['chave_acesso'])): ?>
                                    <code class="small" style="font-size:10px;word-break:break-all">
                                        <?= htmlspecialchars(substr($nota['chave_acesso'], 0, 22)) ?>...
                                    </code>
                                <?php else: ?>–<?php endif; ?>
                            </td>
                            <td class="text-center">
                                <div class="d-flex gap-1 justify-content-center">
                                    <?php if (!empty($nota['chave_acesso'])): ?>
                                    <button class="btn btn-sm btn-outline-secondary"
                                            onclick="copiarChave('<?= htmlspecialchars($nota['chave_acesso']) ?>')"
                                            title="Copiar chave de acesso">
                                        <i class="fas fa-copy"></i>
                                    </button>
                                    <button class="btn btn-sm btn-outline-success"
                                            onclick="imprimirNota('<?= htmlspecialchars($nota['chave_acesso']) ?>', '<?= htmlspecialchars($nota['numero_nota'] ?? '') ?>', <?= (float)($nota['valor_total'] ?? 0) ?>)"
                                            title="Imprimir DANFE">
                                        <i class="fas fa-print"></i>
                                    </button>
                                    <?php endif; ?>
                                    <?php if (!empty($nota['xml_content'])): ?>
                                    <button class="btn btn-sm btn-outline-primary"
                                            onclick="baixarXml(<?= $nota['id'] ?>)"
                                            title="Baixar XML">
                                        <i class="fas fa-file-code"></i>
                                    </button>
                                    <?php endif; ?>
                                    <?php if (($nota['status'] ?? '') === 'issued'): ?>
                                    <button class="btn btn-sm btn-outline-danger"
                                            onclick="cancelarNotaFiscal(<?= $nota['id'] ?>, '<?= htmlspecialchars($nota['numero_nota'] ?? '–') ?>')"
                                            title="Cancelar NFC-e">
                                        <i class="fas fa-ban"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Paginação -->
        <?php if ($totalPages > 1): ?>
        <div class="card-footer d-flex justify-content-between align-items-center">
            <small class="text-muted">
                Exibindo <?= count($notas) ?> de <?= $total ?> notas
            </small>
            <nav>
                <ul class="pagination pagination-sm mb-0">
                    <?php if ($page > 1): ?>
                    <li class="page-item">
                        <a class="page-link" href="?view=notas_fiscais&page=<?= $page-1 ?>&status=<?= urlencode($statusFiltro) ?>&busca=<?= urlencode($buscaFiltro) ?>">‹</a>
                    </li>
                    <?php endif; ?>
                    <?php for ($p = max(1,$page-2); $p <= min($totalPages,$page+2); $p++): ?>
                    <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                        <a class="page-link" href="?view=notas_fiscais&page=<?= $p ?>&status=<?= urlencode($statusFiltro) ?>&busca=<?= urlencode($buscaFiltro) ?>"><?= $p ?></a>
                    </li>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                    <li class="page-item">
                        <a class="page-link" href="?view=notas_fiscais&page=<?= $page+1 ?>&status=<?= urlencode($statusFiltro) ?>&busca=<?= urlencode($buscaFiltro) ?>">›</a>
                    </li>
                    <?php endif; ?>
                </ul>
            </nav>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
function copiarChave(chave) {
    navigator.clipboard.writeText(chave).then(() => {
        Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Chave copiada!', showConfirmButton: false, timer: 2000 });
    });
}

function imprimirNota(chave, numero, total) {
    const chaveFormatada = chave.replace(/(\d{4})/g,'$1 ').trim();
    const html = `<!DOCTYPE html><html><head><meta charset="utf-8"><title>DANFE NFC-e ${numero}</title>
    <style>body{font-family:monospace;font-size:11px;margin:0;padding:10px;max-width:300px}
    h2{font-size:13px;text-align:center;margin:4px 0}.center{text-align:center}.bold{font-weight:bold}
    hr{border:none;border-top:1px dashed #000;margin:6px 0}.total{font-size:14px;font-weight:bold;text-align:right}
    .chave{font-size:8px;word-break:break-all;text-align:center;background:#f0f0f0;padding:4px;border-radius:3px}
    @media print{body{max-width:none}}</style></head><body>
    <div class="center bold">SUPREMO LANCHES</div>
    <div class="center">CNPJ: 67.985.913/0001-85</div>
    <div class="center">AV 25 DE JULHO, 1956 – CENTRO</div>
    <div class="center">FLORES DA CUNHA/RS – CEP 95270-000</div>
    <hr><div class="center bold">CUPOM FISCAL ELETRÔNICO – NFC-e</div>
    <div class="center">Nº ${numero} – ${new Date().toLocaleString('pt-BR')}</div>
    <hr><div class="total">TOTAL: R$ ${total.toFixed(2).replace('.', ',')}</div>
    <hr><div class="center bold">CHAVE DE ACESSO</div>
    <div class="chave">${chaveFormatada}</div>
    <hr><div class="center" style="font-size:9px">Consulte em: www.sefaz.rs.gov.br/NFCE</div>
    <script>window.print();window.onafterprint=function(){window.close()}<\/script></body></html>`;
    const win = window.open('', '_blank', 'width=340,height=600');
    win.document.write(html);
    win.document.close();
}

function baixarXml(notaId) {
    window.location.href = 'mvc/ajax/fiscal_info.php?action=download_xml&nota_id=' + notaId;
}
</script>

<?php
// Bootstrap JS and SweetAlert2 needed for cancelarNotaFiscal
if (!defined('BOOTSTRAP_LOADED')):
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<?php endif; ?>
<?php include __DIR__ . '/components/modal_nfce.php'; ?>
