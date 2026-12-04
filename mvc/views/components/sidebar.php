<?php
// Componente de Sidebar Padrão
$currentRoute = $_GET['view'] ?? 'dashboard';
$navigationMenu = $GLOBALS['navigationMenu'] ?? [];
$tenantName = $tenant['nome'] ?? 'Meu estabelecimento';
?>

<!-- Sidebar Overlay for Mobile -->
<div id="sidebar-overlay" class="sidebar-overlay"></div>

<!-- Sidebar -->
<button class="sidebar-toggle" id="sidebarToggle" type="button" aria-label="Abrir menu">
        <i class="fas fa-bars"></i>
    </button>
<aside class="sidebar collapsed" id="sidebar">
    <div class="sidebar-content">
        <a class="sidebar-brand" href="index.php?view=dashboard" aria-label="Início">
            <?php $logoPainel = \System\Tema::logoDoEstabelecimento(); ?>
            <span class="brand-icon<?php echo $logoPainel ? ' tem-logo' : ''; ?>">
                <i class="ph-bold ph-fork-knife"></i>
                <?php if ($logoPainel): ?><img src="<?php echo htmlspecialchars($logoPainel); ?>" alt="" onerror="this.remove()"><?php endif; ?>
            </span>
            <span class="brand-text">
                <b><?php echo htmlspecialchars($tenantName); ?></b>
                <small>Gestão do restaurante</small>
            </span>
        </a>
        <?php include __DIR__ . '/navigation_menu.php'; ?>
    </div>
</aside>
<script src="assets/js/pwa.js?v=<?php echo @filemtime(__DIR__ . '/../../../assets/js/pwa.js') ?: time(); ?>"></script>
