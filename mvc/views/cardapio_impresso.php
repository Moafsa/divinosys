<?php
$config  = \System\Config::getInstance();
$session = \System\Session::getInstance();
$router  = \System\Router::getInstance();
$db      = \System\Database::getInstance();

// ── MODO COMPARTILHAMENTO (acesso sem sessão via token HMAC) ──
$shareMode  = false;
$shareToken = $_GET['share_token'] ?? null;
if ($shareToken && isset($_GET['tenant'], $_GET['filial'])) {
    $stTenant = (int)$_GET['tenant'];
    $stFilial = (int)$_GET['filial'];
    $appKey   = $config->getEnv('APP_KEY', 'divinosys-secret');
    $expected = hash_hmac('sha256', "{$stTenant}:{$stFilial}", $appKey);
    if (hash_equals($expected, $shareToken)) {
        $row = $db->fetch(
            "SELECT f.*, t.nome AS tenant_nome, t.id AS tenant_id
             FROM filiais f JOIN tenants t ON f.tenant_id = t.id
             WHERE f.id = ? AND f.tenant_id = ?",
            [$stFilial, $stTenant]
        );
        if ($row) {
            $shareMode = true;
            $tenant    = ['id' => $row['tenant_id'], 'nome' => $row['tenant_nome']];
            $filial    = $row;
        }
    }
    if (!$shareMode) { http_response_code(403); die('Link inválido ou expirado.'); }
}

if (!$shareMode) {
    $user   = $session->getUser();
    $tenant = $session->getTenant();
    $filial = $session->getFilial();
    if (!$tenant) { header('Location: index.php?view=dashboard'); exit; }
}

$nomeEstab = $filial['nome'] ?? $tenant['nome'] ?? 'Meu Estabelecimento';
$telefone  = $filial['telefone'] ?? $tenant['telefone'] ?? '';

// Token para o botão "Compartilhar" (só gerado quando logado, não em shareMode)
$shareTokenForPage = '';
if (!$shareMode && $tenant && $filial) {
    $appKey = $config->getEnv('APP_KEY', 'divinosys-secret');
    $shareTokenForPage = hash_hmac('sha256', $tenant['id'] . ':' . ($filial['id'] ?? 0), $appKey);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Cardápio – <?= htmlspecialchars($nomeEstab) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcode-generator/1.4.4/qrcode.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;700;900&family=Merriweather:wght@400;700&family=Oswald:wght@400;700&family=Roboto+Slab:wght@400;700&family=Montserrat:wght@400;700&family=Lato:wght@400;700&family=Dancing+Script:wght@700&family=Cinzel:wght@400;700&family=IM+Fell+English&display=swap" rel="stylesheet">
<style>
/* ─── ROOT ─── */
:root {
  --verde: #1a4a1a; --verde2: #2d6e2d; --ouro: #c8a400; --ouro2: #f5c800;
  --creme: #f9f5e7; --borda: #c8a400;
}
*{box-sizing:border-box;margin:0;padding:0;}
body{background:#1a1a1a;color:#ddd;font-family:'Segoe UI',sans-serif;display:flex;flex-direction:column;height:100vh;overflow:hidden;}

/* ─── TOP BAR ─── */
#topbar{background:#111;border-bottom:1px solid #333;padding:6px 14px;display:flex;align-items:center;gap:8px;flex-shrink:0;}
#topbar .btn{font-size:11px;padding:4px 9px;}
.tab-pg{padding:5px 14px;border-radius:20px;font-size:12px;cursor:pointer;border:1px solid #444;color:#aaa;background:transparent;transition:.2s;}
.tab-pg.active{background:var(--ouro);border-color:var(--ouro);color:#000;font-weight:bold;}

/* ─── LAYOUT ─── */
#main{display:flex;flex:1;min-height:0;}

/* ─── PAINEL ─── */
#painel{width:240px;min-width:240px;background:#1e1e1e;border-right:1px solid #2a2a2a;overflow-y:auto;padding:10px 12px;font-size:12px;}
#painel h6{color:#888;font-size:9px;text-transform:uppercase;letter-spacing:1.5px;margin:12px 0 4px;padding-top:8px;border-top:1px solid #2a2a2a;}
#painel h6:first-child{border-top:none;margin-top:0;}
#painel .form-label{font-size:11px;color:#aaa;margin-bottom:2px;}
#painel .form-select,#painel .form-control{background:#282828;border:1px solid #383838;color:#ddd;font-size:11px;padding:4px 8px;}
#painel .form-select:focus,#painel .form-control:focus{background:#303030;border-color:var(--ouro);box-shadow:none;color:#fff;}
#painel .form-check-input:checked{background-color:var(--ouro);border-color:var(--ouro);}
#painel .form-check-label{font-size:11px;color:#bbb;}
.painel-btn{font-size:11px;padding:5px 8px;border-radius:5px;width:100%;margin-bottom:4px;}

/* categ drag assignment */
.cat-item{display:flex;align-items:center;gap:4px;margin-bottom:3px;background:#252525;padding:3px 6px;border-radius:4px;}
.cat-item label{font-size:11px;color:#ccc;flex:1;cursor:pointer;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.cat-item .pg-btn{font-size:9px;padding:1px 5px;border-radius:10px;border:1px solid #444;color:#888;cursor:pointer;background:transparent;}
.cat-item .pg-btn.p1.on{background:#1a4a1a;border-color:#2d6e2d;color:#7fc97f;}
.cat-item .pg-btn.p2.on{background:#3a1a4a;border-color:#6d2d8a;color:#c07ff0;}
.cat-item .vis-chk{width:13px;height:13px;}

/* ─── PREVIEW ─── */
#preview-area{flex:1;overflow:auto;background:#2a2a2a;display:flex;align-items:flex-start;justify-content:center;padding:20px;}
#cw{transform-origin:top center;transition:transform .15s;}

/* ═══════════════════════════════════════════════════════
   TEMPLATE BASE — usa variáveis CSS customizáveis
═══════════════════════════════════════════════════════ */
.cardapio-page{
  /* defaults — sobrescritos pelo inline style do render() */
  --cp: #1a4a1a;    /* cor principal */
  --ca: #c8a400;    /* cor destaque / accent */
  --cf: #f9f5e7;    /* cor fundo */
  --ct: #1a1a1a;    /* cor texto */
  --cpr: #f5c800;   /* cor preco (pode ser igual ao accent) */
  background:var(--cf);
  position:relative;font-family:'Georgia',serif;
}

/* ─── HEADER (em-based → escala com font-size do pai) ─── */
.cp-header{
  background:var(--cp);
  padding:.9em 1.3em .7em;
  display:flex;align-items:center;gap:.9em;
  border-bottom:4px solid var(--ca);
}
.logo-badge{
  width:5em;height:5em;border-radius:50%;
  background:white;border:3px solid var(--ca);
  flex-shrink:0;display:flex;flex-direction:column;
  align-items:center;justify-content:center;overflow:hidden;position:relative;
}
.logo-badge img{width:100%;height:100%;object-fit:cover;border-radius:50%;}
.logo-badge .logo-text{text-align:center;line-height:1.1;}
.logo-badge .logo-text .lt-nome{font-size:.55em;font-weight:bold;color:var(--cp);text-transform:uppercase;letter-spacing:1px;}
.logo-badge .logo-text .lt-icon{font-size:1.6em;color:var(--cp);margin:1px 0;}
.logo-badge .logo-text .lt-sub{font-size:.48em;color:var(--ca);text-transform:uppercase;letter-spacing:1px;}
.logo-ring{position:absolute;inset:2px;border-radius:50%;border:1.5px dashed var(--ca);pointer-events:none;}

.cp-header-center{flex:1;text-align:center;}
.cp-titulo{font-size:2.4em;font-weight:900;color:white;letter-spacing:.15em;text-transform:uppercase;line-height:1;font-family:'Arial Black','Arial',sans-serif;}
.cp-tagline-wrap{display:inline-flex;align-items:center;gap:.4em;margin-top:.25em;}
.cp-tagline-line{height:1.5px;background:var(--ca);width:1.5em;}
.cp-tagline{background:var(--ca);color:var(--cp);font-size:.5em;font-weight:bold;letter-spacing:.15em;text-transform:uppercase;padding:.2em .7em;border-radius:2px;}
.cp-header-right{text-align:right;color:#ccc;font-size:.85em;min-width:80px;}
.cp-header-right .tel{font-size:1.5em;font-weight:bold;color:white;margin-top:.2em;}

/* ─── SEÇÃO TÍTULO (em-based) ─── */
.secao-titulo{
  background:var(--cp);color:white;
  padding:.35em .7em;font-size:1em;font-weight:bold;
  text-transform:uppercase;letter-spacing:.15em;
  display:flex;align-items:center;justify-content:center;gap:.4em;
}
.secao-titulo .star{color:var(--ca);font-size:.7em;}
.secao-titulo-wrap{margin:.4em .4em 0;}

/* ─── PRODUTO ROW ─── */
.prod-row{
  display:flex;align-items:flex-start;justify-content:space-between;
  padding:.28em .55em;border-bottom:1px dotted #d0c9b0;gap:.4em;
}
.prod-row:last-child{border-bottom:none;}
.prod-info{flex:1;min-width:0;}
.prod-nome{font-size:.9em;font-weight:bold;color:var(--ct);line-height:1.2;border-radius:2px;padding:0 2px;}
.prod-nome:hover{background:rgba(0,0,0,.06);outline:1px dashed #aaa;}
.prod-desc{font-size:.68em;color:var(--cd,#777);line-height:1.3;margin-top:.1em;}
.prod-precos{text-align:right;white-space:nowrap;flex-shrink:0;}
.prod-preco{font-size:1em;font-weight:bold;color:var(--cp);display:block;cursor:pointer;padding:.05em .25em;border-radius:3px;}
.prod-preco:hover{background:rgba(200,164,0,.2);outline:1px dashed var(--ca);}
.prod-preco-mini{font-size:.68em;color:#888;display:block;cursor:pointer;padding:0 .25em;}
.prod-preco-mini:hover{background:rgba(200,164,0,.15);border-radius:3px;}
/* ─── BOTÃO OCULTAR PRODUTO ─── */
.btn-ocultar-prod{background:none;border:none;color:#aaa;cursor:pointer;font-size:.7em;padding:0 .2em;line-height:1;flex-shrink:0;opacity:0;transition:.15s;}
.prod-row:hover .btn-ocultar-prod{opacity:0.5;}
.btn-ocultar-prod:hover{opacity:1!important;color:#f55;}
@media print{.no-print{display:none!important;}}

/* ─── PAGE BOUNDARY ─── */
.page-boundary{
  position:absolute;left:0;right:0;
  border-top:2px dashed rgba(220,50,50,0.8);
  z-index:100;pointer-events:none;
}
.page-boundary::after{
  content:attr(data-label);
  position:absolute;right:4px;top:-14px;
  font-size:9px;background:rgba(220,50,50,.85);color:white;
  padding:1px 5px;border-radius:2px;font-family:sans-serif;white-space:nowrap;
}

/* ─── BLEED / SANGRIA ─── */
.bleed-wrap{display:inline-block;position:relative;}
.bleed-wrap.show-bleed{padding:14px;background:#aaa;}
.crop-tl,.crop-tr,.crop-bl,.crop-br{
  position:absolute;width:10px;height:10px;display:none;
}
.show-bleed .crop-tl,.show-bleed .crop-tr,
.show-bleed .crop-bl,.show-bleed .crop-br{display:block;}
.crop-tl{top:2px;left:2px;border-top:1.5px solid #000;border-left:1.5px solid #000;}
.crop-tr{top:2px;right:2px;border-top:1.5px solid #000;border-right:1.5px solid #000;}
.crop-bl{bottom:2px;left:2px;border-bottom:1.5px solid #000;border-left:1.5px solid #000;}
.crop-br{bottom:2px;right:2px;border-bottom:1.5px solid #000;border-right:1.5px solid #000;}

/* ─── DRAG HANDLE ─── */
.drag-handle{
  cursor:grab;color:#555;font-size:13px;padding:0 3px;
  flex-shrink:0;user-select:none;line-height:1;
}
.drag-handle:active{cursor:grabbing;}
.cat-item.drag-over{background:#353535;outline:1px dashed #c8a400;}
.prod-row.drag-over{background:rgba(200,164,0,.15);outline:1px dashed #c8a400;}

/* ─── GRID PRINCIPAL ─── */
.cp-body{padding:.4em .4em .3em;}
.cp-cols{column-gap:.4em;}

/* ─── BLOCO CATEGORIA ─── */
.cat-bloco{background:white;border:1px solid #ddd;border-radius:3px;overflow:hidden;margin-bottom:.35em;}
/* título não fica órfão no fim de coluna */
.secao-titulo-wrap{break-after:avoid;page-break-after:avoid;}

/* ─── BOTÃO QUEBRAR COLUNA (produto) ─── */
.btn-col-break{
  background:none;border:none;color:#aaa;cursor:pointer;font-size:.65em;
  padding:0 .15em;line-height:1;flex-shrink:0;opacity:0;transition:.15s;
}
.prod-row:hover .btn-col-break{opacity:0.5;}
.btn-col-break.active{opacity:1!important;color:#4af;}
.btn-col-break.active:hover,.btn-col-break:hover{opacity:1!important;color:#4af;}
.prod-row.has-col-break{border-top:2px dashed rgba(68,170,255,.6);}
/* sidebar break button */
.cat-item .pg-btn.brk.on{background:#1a2a4a;border-color:#4a6aaa;color:#9fc0ff;}

/* ─── RODAPÉ (em-based) ─── */
.cp-footer{
  background:var(--cp);color:#ccc;
  padding:.55em 1.3em;font-size:.9em;
  display:flex;align-items:center;justify-content:space-between;
  border-top:3px solid var(--ca);margin-top:auto;
}
.cp-footer .f-center{text-align:center;flex:1;}
.cp-footer .f-item{display:flex;align-items:center;gap:.3em;color:#ccc;}
.cp-footer .f-item i{color:var(--ca);}
.cp-footer .obrigado{font-style:italic;font-family:'Georgia',serif;color:var(--ca);font-size:1.4em;}

/* ─── VERSO: BOTTOM BAR (social + patrocinadores) ─── */
.verso-bottom{display:flex;align-items:stretch;gap:.5em;padding:.45em .55em;border-top:3px solid var(--cp);background:var(--cf);}
.vb-social{background:var(--cp);color:white;border-radius:7px;padding:.5em .65em;display:flex;align-items:center;gap:.5em;flex:0 0 auto;box-shadow:0 2px 6px rgba(0,0,0,.18);}
.vb-qr{background:white;border-radius:4px;padding:3px;display:flex;align-items:center;justify-content:center;width:90px;height:90px;}
.vb-qr svg{width:84px;height:84px;}
.vb-social-text{text-align:center;min-width:100px;}
.vb-ig-handle{color:var(--ca);font-weight:bold;font-size:.88em;margin:.15em 0;}
.vb-disc-box{background:rgba(0,0,0,.35);border-radius:4px;padding:.3em .45em;margin-top:.25em;font-size:.66em;color:#ddd;line-height:1.3;}
.vb-disc-pct{display:block;font-size:1.45em;font-weight:bold;color:var(--ca);}
.vb-patroc{flex:1;display:flex;flex-direction:column;justify-content:center;gap:.3em;}
.vb-patroc-header{font-size:.68em;font-weight:bold;text-transform:uppercase;letter-spacing:.12em;color:var(--cp);text-align:center;}
.vb-patroc-grid{display:grid;gap:.3em;flex:1;}
.vb-patroc-item{background:white;border:2px solid var(--cp);border-radius:7px;padding:.45em .65em;text-align:center;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;box-shadow:0 1px 5px rgba(0,0,0,.1);}
.vb-patroc-logo{max-height:60px;max-width:120px;object-fit:contain;border-radius:3px;}
.vb-p-nome{font-size:.92em;font-weight:bold;color:#111;line-height:1.25;}
.vb-p-sub{font-size:.74em;color:var(--cp);font-weight:600;}
.vb-p-tel{font-size:.72em;color:#555;}
.vb-feito{text-align:center;font-size:.63em;color:#999;padding:.25em;border-top:1px solid #e0dac8;}
.vb-feito b{color:var(--cp);}
.tpl-moderno .vb-social{background:linear-gradient(135deg,var(--cp),color-mix(in srgb,var(--cp) 60%,#3da85a));}

/* ─── CLÁSSICO: sobrescreve --cp para preto ─── */
/* (As cores serão sobrescritas pelo inline style do JS) */

/* ─── MODERNO: gradiente no header ─── */
.tpl-moderno .cp-header{background:linear-gradient(135deg,var(--cp),color-mix(in srgb,var(--cp) 60%,#3da85a));}
.tpl-moderno .secao-titulo{background:linear-gradient(135deg,var(--cp),color-mix(in srgb,var(--cp) 60%,#3da85a));}
.tpl-moderno .cp-footer{background:linear-gradient(135deg,var(--cp),color-mix(in srgb,var(--cp) 60%,#3da85a));}
.tpl-moderno .verso-social{background:linear-gradient(135deg,var(--cp),color-mix(in srgb,var(--cp) 60%,#3da85a));}
.tpl-moderno .prod-preco{background:color-mix(in srgb,var(--cp) 10%,white);border-radius:3px;padding:0 .25em;}

/* ─── PRINT ─── */
@media print {
  body>*:not(#print-root){display:none!important;}
  #print-root{display:block!important;position:fixed;inset:0;}
  #print-root .cardapio-page{page-break-after:always;width:100%;height:100%;}
  @page{margin:3mm;}
}
#print-root{display:none;}
</style>
</head>
<body>

<!-- TOP BAR -->
<div id="topbar">
  <a href="index.php?view=dashboard" class="btn btn-outline-secondary"><i class="fas fa-arrow-left me-1"></i>Voltar</a>
  <span style="font-size:11px;color:#666;">|</span>
  <button class="tab-pg active" id="btn-p1" onclick="mudarPagina(1)">📄 Frente (Cardápio)</button>
  <button class="tab-pg" id="btn-p2" onclick="mudarPagina(2)">📄 Verso (Bebidas/Social)</button>
  <button class="btn btn-outline-secondary" id="btn-undo" onclick="undo()" disabled title="Desfazer (Ctrl+Z)" style="font-size:11px;padding:3px 9px;"><i class="fas fa-undo"></i></button>
  <button class="btn btn-outline-secondary" id="btn-redo" onclick="redo()" disabled title="Refazer (Ctrl+Y)" style="font-size:11px;padding:3px 9px;"><i class="fas fa-redo"></i></button>
  <div class="ms-auto d-flex align-items-center gap-2">
    <span style="font-size:11px;color:#666;">Zoom:</span>
    <button class="btn btn-outline-secondary" style="font-size:11px;padding:3px 8px;" onclick="ajZoom(-0.1)">−</button>
    <span id="zoom-lbl" style="font-size:11px;min-width:34px;text-align:center;">100%</span>
    <button class="btn btn-outline-secondary" style="font-size:11px;padding:3px 8px;" onclick="ajZoom(0.1)">+</button>
    <button class="btn btn-outline-secondary" style="font-size:11px;padding:3px 8px;" onclick="fitZoom()">Ajustar</button>
  </div>
</div>

<div id="main">
<!-- ─── PAINEL ─── -->
<div id="painel">

  <h6>🎨 Template</h6>
  <select class="form-select mb-1" id="sel-tpl" onchange="render()">
    <option value="rustico">🌿 Rústico – verde + dourado</option>
    <option value="classico">🖤 Clássico – preto elegante</option>
    <option value="moderno">🌱 Moderno – gradiente verde</option>
  </select>

  <h6>🖋️ Tipografia</h6>
  <select class="form-select mb-1" id="sel-font" onchange="render()">
    <option value="Georgia, serif">Georgia (Clássica)</option>
    <option value="'Playfair Display', serif">Playfair Display (Elegante)</option>
    <option value="'Merriweather', serif">Merriweather (Legível)</option>
    <option value="'Oswald', sans-serif">Oswald (Condensada)</option>
    <option value="'Roboto Slab', serif">Roboto Slab (Moderna)</option>
    <option value="'Montserrat', sans-serif">Montserrat (Geométrica)</option>
    <option value="'Lato', sans-serif">Lato (Clean Sans)</option>
    <option value="'Dancing Script', cursive">Dancing Script (Cursiva)</option>
    <option value="'Cinzel', serif">Cinzel (Romano)</option>
    <option value="'IM Fell English', serif">IM Fell English (Vintage)</option>
  </select>

  <h6>📐 Tamanho</h6>
  <select class="form-select mb-1" id="sel-tam" onchange="applySize()">
    <option value="a4r">A4 Retrato  (210×297mm)</option>
    <option value="a4p">A4 Paisagem (297×210mm)</option>
    <option value="a3r">A3 Retrato  (297×420mm)</option>
    <option value="a3p">A3 Paisagem (420×297mm)</option>
    <option value="a5r">A5 Mesa     (148×210mm)</option>
  </select>

  <h6>🖼️ Logo do estabelecimento</h6>
  <div class="mb-1">
    <label class="form-label">Imagem (opcional)</label>
    <input type="file" class="form-control" id="inp-logo" accept="image/*" onchange="loadLogo(this)">
  </div>
  <div class="mb-1">
    <label class="form-label">Subtítulo do logo</label>
    <input type="text" class="form-control" id="inp-logo-sub" value="LANCHES" placeholder="LANCHES / RESTAURANTE...">
  </div>
  <div class="mb-1">
    <label class="form-label">Tamanho do logo</label>
    <input type="range" class="form-range" id="inp-logo-size" min="3" max="10" step="0.5" value="5" oninput="render();document.getElementById('lbl-logo').textContent=Math.round(this.value*20)+'%'">
    <div style="display:flex;justify-content:space-between;font-size:10px;color:#777;">
      <span>Pequeno</span><span id="lbl-logo">100%</span><span>Grande</span>
    </div>
  </div>

  <h6>📱 Redes Sociais</h6>
  <div class="mb-1">
    <label class="form-label"><i class="fab fa-whatsapp text-success"></i> WhatsApp / Tel</label>
    <input type="text" class="form-control" id="inp-tel" value="<?= htmlspecialchars($telefone) ?>" placeholder="(00) 0000-0000">
  </div>
  <div class="mb-1">
    <label class="form-label"><i class="fab fa-instagram" style="color:#e1306c"></i> Instagram</label>
    <input type="text" class="form-control" id="inp-ig" placeholder="@seurestaurante">
  </div>
  <div class="mb-1">
    <label class="form-label">Desconto para quem seguir (%)</label>
    <input type="number" class="form-control" id="inp-disc" value="5" min="0" max="50">
  </div>

  <h6>🎨 Cores do Cardápio</h6>
  <div class="d-flex flex-column gap-1 mb-1">
    <div class="d-flex align-items-center gap-2">
      <input type="color" id="cor-principal" value="#1a4a1a" oninput="render()" style="width:32px;height:28px;padding:2px;border:1px solid #444;border-radius:4px;background:#282828;cursor:pointer;">
      <label class="form-label mb-0" style="flex:1;">Cor principal (header/seções)</label>
    </div>
    <div class="d-flex align-items-center gap-2">
      <input type="color" id="cor-destaque" value="#c8a400" oninput="render()" style="width:32px;height:28px;padding:2px;border:1px solid #444;border-radius:4px;background:#282828;cursor:pointer;">
      <label class="form-label mb-0" style="flex:1;">Cor destaque (estrelas/preços)</label>
    </div>
    <div class="d-flex align-items-center gap-2">
      <input type="color" id="cor-fundo" value="#f9f5e7" oninput="render()" style="width:32px;height:28px;padding:2px;border:1px solid #444;border-radius:4px;background:#282828;cursor:pointer;">
      <label class="form-label mb-0" style="flex:1;">Cor de fundo do cardápio</label>
    </div>
    <div class="d-flex align-items-center gap-2">
      <input type="color" id="cor-texto" value="#1a1a1a" oninput="render()" style="width:32px;height:28px;padding:2px;border:1px solid #444;border-radius:4px;background:#282828;cursor:pointer;">
      <label class="form-label mb-0" style="flex:1;">Cor do texto dos produtos</label>
    </div>
    <div class="d-flex align-items-center gap-2">
      <input type="color" id="cor-desc" value="#777777" oninput="render()" style="width:32px;height:28px;padding:2px;border:1px solid #444;border-radius:4px;background:#282828;cursor:pointer;">
      <label class="form-label mb-0" style="flex:1;">Cor das descrições</label>
    </div>
  </div>
  <div class="d-flex gap-1 flex-wrap mb-1">
    <button class="btn btn-outline-secondary" style="font-size:10px;padding:3px 7px;" onclick="aplicarPreset('#1a4a1a','#c8a400','#f9f5e7','#1a1a1a','#777777')" title="Verde + Dourado">🌿</button>
    <button class="btn btn-outline-secondary" style="font-size:10px;padding:3px 7px;" onclick="aplicarPreset('#111111','#e0e0e0','#ffffff','#111111','#888888')" title="Preto elegante">🖤</button>
    <button class="btn btn-outline-secondary" style="font-size:10px;padding:3px 7px;" onclick="aplicarPreset('#8B0000','#ffd700','#fff8f0','#1a1a1a','#7a5555')" title="Vermelho + Dourado">🔴</button>
    <button class="btn btn-outline-secondary" style="font-size:10px;padding:3px 7px;" onclick="aplicarPreset('#1a3a6e','#f0a500','#f0f4ff','#1a1a1a','#556688')" title="Azul + Laranja">🔵</button>
    <button class="btn btn-outline-secondary" style="font-size:10px;padding:3px 7px;" onclick="aplicarPreset('#5a1f6e','#e8b800','#fdf5ff','#1a1a1a','#7a6688')" title="Roxo + Dourado">🟣</button>
    <button class="btn btn-outline-secondary" style="font-size:10px;padding:3px 7px;" onclick="aplicarPreset('#1a5a3a','#ff6600','#f5fff8','#1a1a1a','#558866')" title="Verde + Laranja">🟠</button>
  </div>

  <h6>🏢 Patrocinadores (verso)</h6>
  <div id="patroc-fields">
    <div style="font-size:10px;color:#aaa;margin-bottom:3px;font-weight:600;">PATROCINADOR 1</div>
    <input type="text" class="form-control mb-1" id="p1-nome" placeholder="Nome" oninput="render()">
    <input type="text" class="form-control mb-1" id="p1-site" placeholder="Site (www...)" oninput="render()">
    <input type="text" class="form-control mb-1" id="p1-fone" placeholder="Telefone" oninput="render()">
    <div style="display:flex;align-items:center;gap:4px;margin-bottom:8px;">
      <label style="font-size:10px;color:#aaa;white-space:nowrap;">Logo:</label>
      <input type="file" accept="image/*" id="p1-logo-input" style="font-size:10px;flex:1;color:#ccc;" onchange="handleSponsorLogo(1,this)">
      <button onclick="clearSponsorLogo(1)" class="btn btn-outline-secondary btn-sm" style="font-size:10px;padding:1px 5px;">✕</button>
    </div>
    <div style="font-size:10px;color:#aaa;margin-bottom:3px;font-weight:600;">PATROCINADOR 2</div>
    <input type="text" class="form-control mb-1" id="p2-nome" placeholder="Nome" oninput="render()">
    <input type="text" class="form-control mb-1" id="p2-site" placeholder="Site (www...)" oninput="render()">
    <input type="text" class="form-control mb-1" id="p2-fone" placeholder="Telefone" oninput="render()">
    <div style="display:flex;align-items:center;gap:4px;margin-bottom:8px;">
      <label style="font-size:10px;color:#aaa;white-space:nowrap;">Logo:</label>
      <input type="file" accept="image/*" id="p2-logo-input" style="font-size:10px;flex:1;color:#ccc;" onchange="handleSponsorLogo(2,this)">
      <button onclick="clearSponsorLogo(2)" class="btn btn-outline-secondary btn-sm" style="font-size:10px;padding:1px 5px;">✕</button>
    </div>
    <input type="text" class="form-control mb-1" id="feito-nome" placeholder='"Feito por" – ex: Conext' oninput="render()">
  </div>

  <h6>💰 Ajustar Preços</h6>
  <div class="d-flex gap-1 mb-1">
    <div style="flex:1">
      <label class="form-label">Variação %</label>
      <input type="number" class="form-control" id="inp-pct" value="0" step="1">
    </div>
    <div style="flex:1">
      <label class="form-label">Arredondar</label>
      <select class="form-select" id="sel-round">
        <option value="0">Sem</option>
        <option value="0.5">R$0,50</option>
        <option value="1" selected>R$1,00</option>
        <option value="5">R$5,00</option>
      </select>
    </div>
  </div>
  <button class="painel-btn btn btn-warning" onclick="applyPrices()"><i class="fas fa-sync me-1"></i>Aplicar Ajuste</button>
  <button class="painel-btn btn btn-outline-secondary" onclick="resetPrices()"><i class="fas fa-undo me-1"></i>Restaurar Originais</button>

  <h6>⚙️ Opções</h6>
  <div class="mb-2">
    <label class="form-label">Tamanho da fonte</label>
    <input type="range" class="form-range" id="inp-font" min="0.8" max="2.2" step="0.1" value="1.3" oninput="render();document.getElementById('lbl-font').textContent=Math.round(this.value*100)+'%'">
    <div style="display:flex;justify-content:space-between;font-size:10px;color:#777;">
      <span>Pequeno</span><span id="lbl-font">130%</span><span>Grande</span>
    </div>
  </div>
  <div class="form-check mb-1">
    <input class="form-check-input" type="checkbox" id="chk-desc" checked onchange="render()">
    <label class="form-check-label" for="chk-desc">Mostrar descrições</label>
  </div>
  <div class="form-check mb-1">
    <input class="form-check-input" type="checkbox" id="chk-sangria" onchange="render()">
    <label class="form-check-label" for="chk-sangria">Sangria e marcas de corte</label>
  </div>
  <button class="painel-btn btn btn-outline-warning" onclick="restaurarProdutos()" style="margin-bottom:4px;">
    <i class="fas fa-eye me-1"></i>Restaurar produtos ocultos
  </button>
  <div class="mb-1">
    <label class="form-label">Colunas Frente</label>
    <select class="form-select" id="sel-cols" onchange="render()">
      <option value="1">1 Coluna</option>
      <option value="2" selected>2 Colunas</option>
      <option value="3">3 Colunas</option>
      <option value="4">4 Colunas</option>
      <option value="5">5 Colunas</option>
      <option value="6">6 Colunas</option>
    </select>
  </div>
  <div class="mb-1">
    <label class="form-label">Colunas Verso</label>
    <select class="form-select" id="sel-cols2" onchange="render()">
      <option value="1">1 Coluna</option>
      <option value="2" selected>2 Colunas</option>
      <option value="3">3 Colunas</option>
      <option value="4">4 Colunas</option>
      <option value="5">5 Colunas</option>
      <option value="6">6 Colunas</option>
    </select>
  </div>

  <h6>📋 Categorias (Frente P1 | Verso P2)</h6>
  <div id="cat-list"></div>

  <h6>⬇️ Exportar</h6>
  <button class="painel-btn btn btn-success" onclick="printPDF()"><i class="fas fa-file-pdf me-1"></i>Imprimir / PDF</button>
  <div style="font-size:9px;color:#f0a030;line-height:1.4;margin-bottom:4px;padding:4px 6px;background:#2a2a00;border-radius:4px;">
    No diálogo do Chrome:<br>
    <b>Margens → Nenhuma</b><br>
    Mais configurações → Tamanho do papel
  </div>
  <button class="painel-btn btn btn-primary" onclick="exportImg()"><i class="fas fa-image me-1"></i>Exportar PNG</button>
  <div id="exp-status" style="font-size:10px;color:#888;margin-top:4px;"></div>

<?php if (!$shareMode): ?>
  <h6>🔗 Compartilhar</h6>
  <button class="painel-btn btn btn-warning text-dark" onclick="abrirModalCompartilhar()"><i class="fas fa-share-alt me-1"></i>Compartilhar Cardápio</button>
  <div style="font-size:9px;color:#aaa;line-height:1.4;margin-top:4px;">
    Gera um link para exportar PDF/PNG sem precisar fazer login.
  </div>
<?php endif; ?>
</div>

<!-- ── MODAL DE COMPARTILHAMENTO ─── -->
<?php if (!$shareMode): ?>
<div id="modal-share" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.7);align-items:center;justify-content:center;">
  <div style="background:#1e1e1e;border:1px solid #444;border-radius:12px;padding:28px 24px;max-width:520px;width:90%;position:relative;">
    <button onclick="document.getElementById('modal-share').style.display='none'" style="position:absolute;top:10px;right:14px;background:none;border:none;color:#aaa;font-size:20px;cursor:pointer;">✕</button>
    <h5 style="color:#fff;margin-bottom:4px;"><i class="fas fa-share-alt me-2 text-warning"></i>Compartilhar Cardápio</h5>
    <p style="color:#aaa;font-size:12px;margin-bottom:16px;">Quem receber este link pode exportar o cardápio em PDF ou PNG sem precisar fazer login.</p>
    <div style="display:flex;gap:8px;align-items:stretch;">
      <input id="share-url-input" type="text" readonly style="flex:1;background:#111;color:#eee;border:1px solid #555;border-radius:6px;padding:8px 10px;font-size:11px;word-break:break-all;">
      <button id="share-copy-btn" onclick="copiarLinkShare()" style="background:#f0a030;color:#000;border:none;border-radius:6px;padding:8px 14px;font-weight:600;cursor:pointer;white-space:nowrap;">Copiar</button>
    </div>
    <div id="share-copy-ok" style="display:none;color:#4caf50;font-size:12px;margin-top:8px;"><i class="fas fa-check me-1"></i>Link copiado!</div>
    <hr style="border-color:#333;margin:16px 0 12px;">
    <div style="display:flex;gap:8px;">
      <a id="share-whatsapp" href="#" target="_blank" style="flex:1;background:#25d366;color:#fff;border-radius:6px;padding:8px;text-align:center;text-decoration:none;font-size:13px;font-weight:600;">
        <i class="fab fa-whatsapp me-1"></i>WhatsApp
      </a>
      <button onclick="document.getElementById('modal-share').style.display='none'" style="flex:1;background:#333;color:#ccc;border:none;border-radius:6px;padding:8px;cursor:pointer;">Fechar</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ─── PREVIEW ─── -->
<div id="preview-area">
  <div id="cw"></div>
</div>
</div>

<!-- PRINT ROOT (hidden, full scale) -->
<div id="print-root"></div>

<script>
// ── SHARE MODE ───────────────────────────────────────
const SHARE_MODE   = <?= $shareMode ? 'true' : 'false' ?>;
const SHARE_TOKEN  = <?= json_encode($shareTokenForPage) ?>;
const SHARE_TENANT = <?= (int)($tenant['id'] ?? 0) ?>;
const SHARE_FILIAL = <?= (int)($filial['id'] ?? 0) ?>;

// ══════════════════════════════════════════════════════
// ESTADO
// ══════════════════════════════════════════════════════
let allCats = [];           // { id, nome, page:1|2, visible:bool, produtos:[] }
let precosOrig = {};        // pid → { normal, mini }
let precosEdit = {};        // 'pid_tipo' → valor
let prodHidden = new Set(); // ids de produtos ocultos no cardápio
let prodNomes  = {};        // pid → nome customizado
let colBreakBefore = new Set(); // cat ids: forçar nova coluna antes da categoria
let colBreakProd   = new Set(); // prod ids: forçar nova coluna antes deste produto
let logoDataUrl = null;
let _bodyHOverride = null;  // altura real medida do corpo (two-pass render)
let _measuredHeights = null; // alturas reais medidas dos itens (three-pass render)
let p1LogoDataUrl = null;
let p2LogoDataUrl = null;
let zoomV = 1;
let activePage = 1;
let undoStack = [];
let redoStack = [];

const SIZES = {
  a4r:{ w:793,  h:1122, css:'A4 portrait',  wmm:'210mm', hmm:'297mm' },
  a4p:{ w:1122, h:793,  css:'A4 landscape', wmm:'297mm', hmm:'210mm' },
  a3r:{ w:1122, h:1586, css:'A3 portrait',  wmm:'297mm', hmm:'420mm' },
  a3p:{ w:1586, h:1122, css:'A3 landscape', wmm:'420mm', hmm:'297mm' },
  a5r:{ w:559,  h:793,  css:'A5 portrait',  wmm:'148mm', hmm:'210mm' },
};

// ── INIT ───────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
  if (SHARE_MODE) {
    // Modo compartilhamento: oculta painel de edição, mostra banner
    const painel = document.getElementById('painel');
    if (painel) painel.style.display = 'none';
    // Reduz preview-area para ocupar tela toda
    const main = document.getElementById('main');
    if (main) main.style.gridTemplateColumns = '1fr';
    // Injeta barra de exportação no topo
    const barHtml = `
    <div id="share-bar" style="position:fixed;top:0;left:0;right:0;z-index:9000;background:#1a1a1a;border-bottom:2px solid #f0a030;display:flex;align-items:center;gap:12px;padding:8px 20px;">
      <span style="color:#f0a030;font-weight:700;font-size:14px;">📋 Cardápio – Modo Compartilhado</span>
      <button onclick="printPDF()" style="background:#22c55e;color:#fff;border:none;border-radius:6px;padding:6px 16px;font-weight:600;cursor:pointer;">
        <i class="fas fa-file-pdf me-1"></i>Exportar PDF
      </button>
      <button onclick="exportImg()" style="background:#3b82f6;color:#fff;border:none;border-radius:6px;padding:6px 16px;font-weight:600;cursor:pointer;">
        <i class="fas fa-image me-1"></i>Exportar PNG
      </button>
      <span id="exp-status" style="font-size:11px;color:#888;"></span>
    </div>
    <div style="height:48px;"></div>`;
    document.body.insertAdjacentHTML('afterbegin', barHtml);
    // Aplica settings da URL se houver
    applyShareSettings();
    loadData();
    applySize();
    window.addEventListener('resize', fitZoom);
    return;
  }

  loadFormState(); // restaurar campos do formulário antes de tudo
  // Restaurar logos
  try {
    const raw = localStorage.getItem(lsKey('logos'));
    if (raw) {
      const logos = JSON.parse(raw);
      if (logos.main) logoDataUrl   = logos.main;
      if (logos.p1)   p1LogoDataUrl = logos.p1;
      if (logos.p2)   p2LogoDataUrl = logos.p2;
    }
  } catch(e) {}
  loadData();
  applySize();
  window.addEventListener('resize', fitZoom);
  // re-render on any panel change
  ['inp-logo-sub','inp-tel','inp-ig','inp-disc',
   'p1-nome','p1-site','p1-fone','p2-nome','p2-site','p2-fone','feito-nome']
    .forEach(id => {
      const el = document.getElementById(id);
      if(el) el.addEventListener('input', () => render());
    });
  // Atalhos Ctrl+Z / Ctrl+Y
  document.addEventListener('keydown', e => {
    if ((e.ctrlKey||e.metaKey) && e.key === 'z' && !e.shiftKey) { e.preventDefault(); undo(); }
    if ((e.ctrlKey||e.metaKey) && (e.key === 'y' || (e.key === 'z' && e.shiftKey))) { e.preventDefault(); redo(); }
  });
});

// ── SHARE: aplica ?s= da URL ──────────────────────────
function applyShareSettings() {
  try {
    const sp = new URLSearchParams(window.location.search);
    const raw = sp.get('s');
    if (!raw) return;
    const s = JSON.parse(atob(raw));
    const set = (id, val) => { const el=document.getElementById(id); if(el && val!=null) el.value=val; };
    const setChk = (id, val) => { const el=document.getElementById(id); if(el && val!=null) el.checked=!!val; };
    set('sel-tpl', s.tpl);  set('sel-tam', s.tam);
    set('sel-cols', s.c1);  set('sel-cols2', s.c2);
    set('inp-font', s.fn);  set('sel-font', s.ff);
    set('inp-logo-size', s.ls);
    set('cor-principal', s.cp); set('cor-destaque', s.cd);
    set('cor-fundo', s.cf);     set('cor-texto', s.ct);
    set('inp-ig', s.ig);        set('inp-disc', s.disc);
    setChk('chk-desc', s.desc); setChk('chk-mini', s.mini);
    // Patrocinadores e rodapé
    set('inp-logo-sub', s.lsub);
    set('p1-nome', s.p1n);  set('p1-site', s.p1s);  set('p1-fone', s.p1f);
    set('p2-nome', s.p2n);  set('p2-site', s.p2s);  set('p2-fone', s.p2f);
    set('feito-nome', s.fn2);
    setChk('chk-sangria', s.sangr);
  } catch(e) {}
}

// ── SHARE: abre modal com URL ─────────────────────────
function abrirModalCompartilhar() {
  const g = id => document.getElementById(id);
  const s = {
    tpl:  g('sel-tpl')?.value,     tam:  g('sel-tam')?.value,
    c1:   g('sel-cols')?.value,    c2:   g('sel-cols2')?.value,
    fn:   g('inp-font')?.value,    ff:   g('sel-font')?.value,
    ls:   g('inp-logo-size')?.value,
    cp:   g('cor-principal')?.value, cd: g('cor-destaque')?.value,
    cf:   g('cor-fundo')?.value,   ct:   g('cor-texto')?.value,
    ig:   g('inp-ig')?.value,      disc: g('inp-disc')?.value,
    desc: g('chk-desc')?.checked ? 1 : 0,
    mini: g('chk-mini')?.checked ? 1 : 0,
    // Dados de patrocinadores e rodapé
    lsub: g('inp-logo-sub')?.value,
    p1n:  g('p1-nome')?.value,     p1s: g('p1-site')?.value,  p1f: g('p1-fone')?.value,
    p2n:  g('p2-nome')?.value,     p2s: g('p2-site')?.value,  p2f: g('p2-fone')?.value,
    fn2:  g('feito-nome')?.value,
    sangr: g('chk-sangria')?.checked ? 1 : 0,
  };
  const sEnc = btoa(JSON.stringify(s));
  // Preserva params existentes da URL atual (ex: view=cardapio_impresso do router)
  const baseParams = new URLSearchParams(window.location.search);
  baseParams.delete('share_token'); baseParams.delete('tenant');
  baseParams.delete('filial'); baseParams.delete('s');
  baseParams.set('share_token', SHARE_TOKEN);
  baseParams.set('tenant', SHARE_TENANT);
  baseParams.set('filial', SHARE_FILIAL);
  baseParams.set('s', sEnc);
  const base = window.location.origin + window.location.pathname;
  const url  = base + '?' + baseParams.toString();
  document.getElementById('share-url-input').value = url;
  document.getElementById('share-whatsapp').href =
    'https://wa.me/?text=' + encodeURIComponent('Veja nosso cardápio e exporte em PDF: ' + url);
  document.getElementById('share-copy-ok').style.display = 'none';
  document.getElementById('modal-share').style.display = 'flex';
}

function copiarLinkShare() {
  const inp = document.getElementById('share-url-input');
  navigator.clipboard.writeText(inp.value).then(() => {
    document.getElementById('share-copy-ok').style.display = 'block';
    setTimeout(() => document.getElementById('share-copy-ok').style.display='none', 2500);
  }).catch(() => { inp.select(); document.execCommand('copy'); });
}

// ── PERSISTÊNCIA LOCALSTORAGE ──────────────────────────
function lsKey(k) { return 'ci_' + k; }
function lsSave() {
  try {
    const data = { pages:{}, vis:{}, order:[], prodOrder:{} };
    allCats.forEach(c => {
      data.pages[c.id]    = c.page;
      data.vis[c.id]      = c.visible;
      data.prodOrder[c.id]= c.produtos.map(p => p.id);
    });
    data.order = allCats.map(c => c.id);
    localStorage.setItem(lsKey('cats'), JSON.stringify(data));
  } catch(e) {}
}
function lsLoad() {
  try {
    const raw = localStorage.getItem(lsKey('cats'));
    if (!raw) return null;
    return JSON.parse(raw);
  } catch(e) { return null; }
}

// ── SALVAR/RESTAURAR ESTADO COMPLETO ──────────────────
let _saveDbTimer = null;
function saveState() {
  const formFields = ['sel-tpl','sel-font','sel-tam','inp-logo-sub','inp-tel','inp-ig','inp-disc',
     'cor-principal','cor-destaque','cor-fundo','cor-texto','cor-desc',
     'inp-font','inp-logo-size','sel-cols','sel-cols2',
     'p1-nome','p1-site','p1-fone','p2-nome','p2-site','p2-fone','feito-nome'];
  try {
    const form = {};
    formFields.forEach(id => { const el=document.getElementById(id); if(el) form[id]=el.value; });
    ['chk-desc','chk-sangria'].forEach(id => { const el=document.getElementById(id); if(el) form[id]=el.checked; });
    const stateObj = {
      form,
      precosEdit: JSON.parse(JSON.stringify(precosEdit)),
      prodNomes:  JSON.parse(JSON.stringify(prodNomes)),
      prodHidden: [...prodHidden],
      colBreakBefore: [...colBreakBefore],
      colBreakProd:   [...colBreakProd],
    };
    localStorage.setItem(lsKey('fullstate'), JSON.stringify(stateObj));
    // Salva no BD com debounce de 2s (só quando logado, não em share mode)
    if (!SHARE_MODE) {
      clearTimeout(_saveDbTimer);
      _saveDbTimer = setTimeout(() => {
        // Inclui estado de categorias (páginas, ordem, visibilidade)
        const cats = {};
        allCats.forEach(c => { cats[c.id] = { page: c.page, visible: c.visible }; });
        // Logos de patrocinadores (base64) incluídos no BD para funcionar no link compartilhado
        const fullDbState = {
          ...stateObj, cats, catOrder: allCats.map(c => c.id),
          p1Logo: p1LogoDataUrl || null,
          p2Logo: p2LogoDataUrl || null,
        };
        fetch('mvc/ajax/cardapio_impresso.php?action=save_config', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(fullDbState)
        }).catch(() => {});
      }, 2000);
    }
  } catch(e) {}
  // Logos em chave separada (podem ser grandes — falha silenciosa se exceder limite)
  try {
    const logos = {};
    if (logoDataUrl)   logos.main = logoDataUrl;
    if (p1LogoDataUrl) logos.p1   = p1LogoDataUrl;
    if (p2LogoDataUrl) logos.p2   = p2LogoDataUrl;
    if (Object.keys(logos).length)
      localStorage.setItem(lsKey('logos'), JSON.stringify(logos));
    else
      localStorage.removeItem(lsKey('logos'));
  } catch(e) {}
}

function loadFormState() {
  try {
    const raw = localStorage.getItem(lsKey('fullstate'));
    if (!raw) return;
    const state = JSON.parse(raw);
    if (!state.form) return;
    Object.entries(state.form).forEach(([id, val]) => {
      const el = document.getElementById(id);
      if (!el) return;
      if (typeof val === 'boolean') el.checked = val;
      else el.value = val;
    });
  } catch(e) {}
}

function loadDataState() {
  try {
    const raw = localStorage.getItem(lsKey('fullstate'));
    if (!raw) return;
    const state = JSON.parse(raw);
    if (state.precosEdit)    precosEdit    = state.precosEdit;
    if (state.prodNomes)     prodNomes     = state.prodNomes;
    if (state.prodHidden)    prodHidden    = new Set(state.prodHidden);
    if (state.colBreakBefore) colBreakBefore = new Set(state.colBreakBefore);
    if (state.colBreakProd)  colBreakProd  = new Set(state.colBreakProd);
  } catch(e) {}
}

// ── UNDO / REDO ───────────────────────────────────────
function snapshotState() {
  return {
    precosEdit:    JSON.parse(JSON.stringify(precosEdit)),
    prodNomes:     JSON.parse(JSON.stringify(prodNomes)),
    prodHidden:    [...prodHidden],
    allCatsState:  allCats.map(c => ({id:c.id, page:c.page, visible:c.visible})),
    colBreakBefore:[...colBreakBefore],
    colBreakProd:  [...colBreakProd],
  };
}
function pushHistory() {
  undoStack.push(snapshotState());
  if (undoStack.length > 25) undoStack.shift();
  redoStack = [];
  updateUndoRedoBtns();
}
function restoreSnapshot(snap) {
  precosEdit     = snap.precosEdit;
  prodNomes      = snap.prodNomes;
  prodHidden     = new Set(snap.prodHidden);
  colBreakBefore = new Set(snap.colBreakBefore);
  colBreakProd   = new Set(snap.colBreakProd);
  snap.allCatsState.forEach(sc => {
    const c = allCats.find(c => c.id == sc.id);
    if (c) { c.page = sc.page; c.visible = sc.visible; }
  });
  buildCatList();
  lsSave();
  render();
}
function undo() {
  if (!undoStack.length) return;
  redoStack.push(snapshotState());
  restoreSnapshot(undoStack.pop());
  updateUndoRedoBtns();
}
function redo() {
  if (!redoStack.length) return;
  undoStack.push(snapshotState());
  restoreSnapshot(redoStack.pop());
  updateUndoRedoBtns();
}
function updateUndoRedoBtns() {
  const u = document.getElementById('btn-undo');
  const r = document.getElementById('btn-redo');
  if (u) u.disabled = undoStack.length === 0;
  if (r) r.disabled = redoStack.length === 0;
}

// ── LOAD DATA ─────────────────────────────────────────
function loadData() {
  const ajaxUrl = SHARE_MODE
    ? `mvc/ajax/cardapio_impresso.php?action=get_cardapio&share_token=${encodeURIComponent(new URLSearchParams(location.search).get('share_token')||'')}&tenant=${SHARE_TENANT}&filial=${SHARE_FILIAL}`
    : 'mvc/ajax/cardapio_impresso.php?action=get_cardapio';
  fetch(ajaxUrl)
    .then(r => r.json())
    .then(d => {
      if (!d.success) { alert('Erro: ' + (d.error||'')); return; }
      // Em share mode: usa logo_url do banco como fallback
      if (d.logo_url && !logoDataUrl) {
        logoDataUrl = d.logo_url; // logo do banco (share mode ou fallback)
      }
      allCats = (d.categorias||[])
        .filter(c => c.produtos && c.produtos.length)
        .map(c => ({...c, page: 1, visible: true}));

      // BD tem prioridade; localStorage como fallback; heurística como último recurso
      const dbState = d.ci_config || null;
      const lsState = lsLoad();
      const savedCats = dbState || lsState; // prefere BD

      if (savedCats && (savedCats.cats || savedCats.pages)) {
        // Formato BD: { cats: { id: {page, visible} }, catOrder: [...] }
        // Formato LS: { pages: { id: 1|2 }, vis: { id: bool }, order: [...] }
        const pages = dbState ? Object.fromEntries(Object.entries(dbState.cats||{}).map(([k,v])=>[k,v.page])) : savedCats.pages;
        const vis   = dbState ? Object.fromEntries(Object.entries(dbState.cats||{}).map(([k,v])=>[k,v.visible])) : savedCats.vis;
        const order = dbState ? (dbState.catOrder||[]) : (savedCats.order||[]);
        allCats.forEach(c => {
          if (pages[c.id] !== undefined) c.page    = pages[c.id];
          if (vis[c.id]   !== undefined) c.visible = vis[c.id];
        });
        if (order.length) {
          const orderMap = {};
          order.forEach((id, idx) => { orderMap[id] = idx; });
          allCats.sort((a, b) => {
            const ia = orderMap[a.id] !== undefined ? orderMap[a.id] : 9999;
            const ib = orderMap[b.id] !== undefined ? orderMap[b.id] : 9999;
            return ia - ib;
          });
        }
        // Restaurar ordem dos produtos dentro de cada categoria
        const prodOrder = savedCats.prodOrder || {};
        allCats.forEach(cat => {
          const savedPids = prodOrder[cat.id];
          if (!savedPids || !savedPids.length) return;
          const pidMap = {};
          cat.produtos.forEach(p => { pidMap[p.id] = p; });
          const ordered = savedPids.map(pid => pidMap[pid]).filter(Boolean);
          const savedSet = new Set(savedPids.map(String));
          cat.produtos.forEach(p => { if (!savedSet.has(String(p.id))) ordered.push(p); });
          cat.produtos = ordered;
        });
      } else {
        // Heurística padrão: categorias de bebidas → verso; resto → frente
        const totalProd = allCats.reduce((s,c) => s + c.produtos.length, 0);
        let p2Prod = 0;
        allCats.forEach(c => {
          const nome = c.nome.toLowerCase();
          if (nome.includes('bebida') || nome.includes('drink')) {
            c.page = 2; p2Prod += c.produtos.length;
          }
        });
        if (p2Prod === 0) {
          const meta = totalProd * 0.4; let acc = 0;
          for (let i = allCats.length - 1; i >= 0 && acc < meta; i--) {
            allCats[i].page = 2; acc += allCats[i].produtos.length;
          }
        }
      }

      // Aplicar form settings do BD (se em share mode ou se BD tem dados)
      if (dbState && dbState.form) {
        Object.entries(dbState.form).forEach(([id, val]) => {
          const el = document.getElementById(id);
          if (!el) return;
          if (typeof val === 'boolean') el.checked = val;
          else el.value = val;
        });
        // Dados de estado (preços, nomes, ocultos, quebras)
        if (dbState.precosEdit)     precosEdit     = dbState.precosEdit;
        if (dbState.prodNomes)      prodNomes      = dbState.prodNomes;
        if (dbState.prodHidden)     prodHidden     = new Set(dbState.prodHidden);
        if (dbState.colBreakBefore) colBreakBefore = new Set(dbState.colBreakBefore);
        if (dbState.colBreakProd)   colBreakProd   = new Set(dbState.colBreakProd);
        // Logos dos patrocinadores
        if (dbState.p1Logo) p1LogoDataUrl = dbState.p1Logo;
        if (dbState.p2Logo) p2LogoDataUrl = dbState.p2Logo;
      }

      // Salvar preços originais
      allCats.forEach(c => c.produtos.forEach(p => {
        precosOrig[p.id] = {
          normal: parseFloat(p.preco_normal),
          mini:   p.preco_mini ? parseFloat(p.preco_mini) : null
        };
      }));

      if (!dbState) loadDataState(); // fallback: restaurar do localStorage
      buildCatList();
      render();
    })
    .catch(() => alert('Falha ao carregar produtos.'));
}

// ── CAT LIST ──────────────────────────────────────────
function buildCatList() {
  const el = document.getElementById('cat-list');
  el.innerHTML = allCats.map((c,i) => `
    <div class="cat-item" draggable="true" data-idx="${i}"
      ondragstart="catDragStart(event,${i})"
      ondragover="catDragOver(event,this)"
      ondragleave="catDragLeave(this)"
      ondrop="catDrop(event,${i})">
      <span class="drag-handle" title="Arrastar para reordenar">⠿</span>
      <input type="checkbox" class="vis-chk" ${c.visible?'checked':''} onchange="toggleCat(${c.id},this)">
      <label title="${c.nome}">${c.nome}</label>
      <button class="pg-btn p1 ${c.page===1?'on':''}" onclick="setCatPage(${c.id},1,this)">P1</button>
      <button class="pg-btn p2 ${c.page===2?'on':''}" onclick="setCatPage(${c.id},2,this)">P2</button>
      <button class="pg-btn brk ${colBreakBefore.has(c.id)?'on':''}" onclick="toggleCatBreak(${c.id},this)" title="Quebrar coluna antes desta categoria">⇥</button>
    </div>`).join('');
}

function toggleCat(id, el) {
  const c = allCats.find(c=>c.id==id);
  if(c) { pushHistory(); c.visible = el.checked; lsSave(); render(); }
}
function setCatPage(id, pg, btn) {
  const c = allCats.find(c=>c.id==id);
  if(!c) return;
  pushHistory();
  c.page = pg;
  btn.closest('.cat-item').querySelectorAll('.pg-btn').forEach(b => b.classList.remove('on'));
  btn.classList.add('on');
  lsSave();
  render();
}

// ── PAGE SWITCH ───────────────────────────────────────
function mudarPagina(p) {
  activePage = p;
  document.getElementById('btn-p1').classList.toggle('active', p===1);
  document.getElementById('btn-p2').classList.toggle('active', p===2);
  render();
}

// ── QR CODE ───────────────────────────────────────────
function makeQrSvg(text) {
  try {
    const qr = qrcode(0, 'M');
    qr.addData(text);
    qr.make();
    return qr.createSvgTag({scalable: true});
  } catch(e) { return ''; }
}

// ── SPONSOR LOGOS ─────────────────────────────────────
function handleSponsorLogo(num, input) {
  if (!input.files[0]) return;
  const reader = new FileReader();
  reader.onload = e => {
    if (num === 1) p1LogoDataUrl = e.target.result;
    else           p2LogoDataUrl = e.target.result;
    render();
  };
  reader.readAsDataURL(input.files[0]);
}
function clearSponsorLogo(num) {
  if (num === 1) { p1LogoDataUrl = null; const el = document.getElementById('p1-logo-input'); if(el) el.value=''; }
  else           { p2LogoDataUrl = null; const el = document.getElementById('p2-logo-input'); if(el) el.value=''; }
  render();
}

// ── LOGO ──────────────────────────────────────────────
function loadLogo(inp) {
  if (!inp.files[0]) return;
  const reader = new FileReader();
  reader.onload = e => { logoDataUrl = e.target.result; render(); };
  reader.readAsDataURL(inp.files[0]);
}

// ── PRICES ────────────────────────────────────────────
function getPreco(pid, tipo, fallback) {
  return precosEdit[pid+'_'+tipo] ?? fallback;
}
function fmtR(v) {
  return 'R$ ' + parseFloat(v).toFixed(2).replace('.',',');
}
function applyPrices() {
  pushHistory();
  const pct   = parseFloat(document.getElementById('inp-pct').value)||0;
  const round = parseFloat(document.getElementById('sel-round').value)||0;
  Object.keys(precosOrig).forEach(pid => {
    ['normal','mini'].forEach(t => {
      if (precosOrig[pid][t] === null) return;
      let v = precosOrig[pid][t] * (1 + pct/100);
      if (round > 0) v = Math.round(v/round)*round;
      precosEdit[pid+'_'+t] = v;
    });
  });
  render();
  document.getElementById('exp-status').textContent = `Preços ${pct>=0?'+':''}${pct}% aplicados.`;
}
function resetPrices() {
  pushHistory();
  precosEdit = {};
  document.getElementById('inp-pct').value = 0;
  render();
  document.getElementById('exp-status').textContent = 'Preços restaurados.';
}

// ══════════════════════════════════════════════════════
// RENDER
// ══════════════════════════════════════════════════════
function render() {
  const tpl     = document.getElementById('sel-tpl').value;
  const showDesc= document.getElementById('chk-desc').checked;
  const cols    = activePage===1 ? parseInt(document.getElementById('sel-cols').value)||2
                                  : parseInt(document.getElementById('sel-cols2').value)||2;
  const tam     = SIZES[document.getElementById('sel-tam').value];

  const cats = allCats.filter(c => c.visible && c.page === activePage);

  const fontScale = parseFloat(document.getElementById('inp-font').value) || 1.3;

  const html = activePage === 1
    ? buildFrente(tpl, cats, cols, showDesc, tam, fontScale)
    : buildVerso(tpl, cats, cols, showDesc, tam, fontScale);

  const sangria = document.getElementById('chk-sangria')?.checked;
  const cw = document.getElementById('cw');
  cw.innerHTML = sangria
    ? `<div class="bleed-wrap show-bleed"><div class="crop-tl"></div><div class="crop-tr"></div><div class="crop-bl"></div><div class="crop-br"></div>${html}</div>`
    : html;

  // Three-pass: 1) render estimado → 2) mede alturas reais → 3) re-renderiza preciso
  if (!_bodyHOverride) {
    const bodyEl = cw.querySelector('.cp-body');
    if (bodyEl) {
      // Usar altura interna (sem padding) para coincidir com o que cp-cols recebe
      const padT = parseFloat(getComputedStyle(bodyEl).paddingTop) || 0;
      const padB = parseFloat(getComputedStyle(bodyEl).paddingBottom) || 0;
      const h = bodyEl.clientHeight - padT - padB;
      if (h > 20) {
        const itemH = {};

        // Medir cada cat-bloco por inteiro (offsetHeight + marginBottom)
        // para capturar bordas e margens que clientHeight não inclui.
        // O overhead do bloco é adicionado ao item título.
        cw.querySelectorAll('.cat-bloco').forEach(bloco => {
          const titleEl = bloco.querySelector('.secao-titulo-wrap[data-catid]');
          const mb      = parseFloat(getComputedStyle(bloco).marginBottom) || 0;
          const blocoH  = bloco.offsetHeight + mb; // altura real incluindo bordas + margem

          // Medir filhos individualmente
          let childSum = 0;
          if (titleEl) childSum += titleEl.clientHeight;
          bloco.querySelectorAll('.prod-row[data-pid]').forEach(el => {
            itemH['p_' + el.dataset.pid] = el.clientHeight;
            childSum += el.clientHeight;
          });

          // Distribuir o overhead do bloco no item título
          if (titleEl) {
            const overhead = Math.max(0, blocoH - childSum);
            itemH['t_' + titleEl.dataset.catid] = titleEl.clientHeight + overhead;
          }
        });

        // Medir prod-rows que não têm título (cat-blocos de continuação sem secao-titulo-wrap)
        cw.querySelectorAll('.prod-row[data-pid]').forEach(el => {
          if (!itemH['p_' + el.dataset.pid]) itemH['p_' + el.dataset.pid] = el.clientHeight;
        });

        _bodyHOverride   = h;
        _measuredHeights = itemH;
        render();          // segundo render com alturas e bodyH reais
        _bodyHOverride   = null;
        _measuredHeights = null;
        return; // inner render already called saveState
      }
    }
  }
  saveState(); // persiste configurações após render final
}

// ── CORES ─────────────────────────────────────────────
function coresStyle() {
  const cp = document.getElementById('cor-principal').value;
  const ca = document.getElementById('cor-destaque').value;
  const cf = document.getElementById('cor-fundo').value;
  const ct = document.getElementById('cor-texto').value;
  const cd = document.getElementById('cor-desc').value;
  return `--cp:${cp};--ca:${ca};--cf:${cf};--ct:${ct};--cd:${cd};--cpr:${ca};--ouro:${ca};--verde:${cp};--creme:${cf};`;
}
function aplicarPreset(cp, ca, cf, ct, cd) {
  document.getElementById('cor-principal').value = cp;
  document.getElementById('cor-destaque').value  = ca;
  document.getElementById('cor-fundo').value     = cf;
  document.getElementById('cor-texto').value     = ct;
  document.getElementById('cor-desc').value      = cd || '#777777';
  render();
}

// ── LOGO BADGE HTML ────────────────────────────────────
function logoBadgeHtml() {
  const sub = document.getElementById('inp-logo-sub').value || 'LANCHES';
  const nome = '<?= addslashes(htmlspecialchars($nomeEstab)) ?>'.split(' ')[0];
  const ls = parseFloat(document.getElementById('inp-logo-size').value) || 5;
  const sz = `width:${ls}em;height:${ls}em;`;
  if (logoDataUrl) {
    return `<div class="logo-badge" style="${sz}"><img src="${logoDataUrl}"><div class="logo-ring"></div></div>`;
  }
  return `<div class="logo-badge" style="${sz}">
    <div class="logo-text">
      <div class="lt-nome">${nome}</div>
      <div class="lt-icon">🍔</div>
      <div class="lt-sub">${sub}</div>
    </div>
    <div class="logo-ring"></div>
  </div>`;
}

// ── HEADER ────────────────────────────────────────────
function headerHtml(titulo) {
  const tel = document.getElementById('inp-tel').value;
  const ig  = document.getElementById('inp-ig').value;
  return `<div class="cp-header">
    ${logoBadgeHtml()}
    <div class="cp-header-center">
      <div class="cp-titulo">${titulo}</div>
      <div class="cp-tagline-wrap">
        <div class="cp-tagline-line"></div>
        <div class="cp-tagline">SABOR QUE CONQUISTA, QUALIDADE QUE FICA!</div>
        <div class="cp-tagline-line"></div>
      </div>
    </div>
    <div class="cp-header-right">
      ${tel?`<div><i class="fab fa-whatsapp"></i> Telefone / WhatsApp</div><div class="tel">${tel}</div>`:''}
      ${ig?`<div style="margin-top:4px;font-size:9px;"><i class="fab fa-instagram"></i> ${ig}</div>`:''}
    </div>
  </div>`;
}

// ── FOOTER ────────────────────────────────────────────
function footerHtml() {
  const tel = document.getElementById('inp-tel').value;
  const ig  = document.getElementById('inp-ig').value;
  return `<div class="cp-footer">
    <div class="f-item">${tel?`<i class="fab fa-whatsapp"></i><span>${tel}</span>`:''}</div>
    <div class="f-center"><span class="obrigado">Obrigado pela preferência!</span><br><span style="font-size:9px;letter-spacing:2px;">VOLTE SEMPRE!</span></div>
    <div class="f-item">${ig?`<i class="fab fa-instagram"></i><span>${ig}</span>`:''}</div>
  </div>`;
}

// ── CATEGORIA BLOCO ────────────────────────────────────
// prodsArr: lista de produtos a renderizar (null = todos visíveis da categoria)
// showTitle: boolean (default true) — mostra cabeçalho da seção
function catBlocoHtml(cat, showDesc, prodsArr, showTitle) {
  const prodsLista = prodsArr ?? cat.produtos.filter(p => !prodHidden.has(p.id));
  const mostrarTit = showTitle !== false;
  const breakBefore = (mostrarTit && colBreakBefore.has(cat.id)) ? 'break-before:column;' : '';

  const prods = prodsLista
    .map(p => {
      const pn      = getPreco(p.id, 'normal', parseFloat(p.preco_normal));
      const pm      = precosOrig[p.id]?.mini != null ? getPreco(p.id, 'mini', parseFloat(p.preco_mini)) : null;
      const pNome   = prodNomes[p.id] ?? p.nome;
      const nomeEsc = p.nome.replace(/\\/g,'\\\\').replace(/'/g,"\\'");
      const hasBrk  = colBreakProd.has(p.id);
      const brkStyle= hasBrk ? 'break-before:column;' : '';
      return `<div class="prod-row${hasBrk?' has-col-break':''}" draggable="true" data-pid="${p.id}" data-catid="${cat.id}"
        style="${brkStyle}"
        ondragstart="prodDragStart(event,${p.id},${cat.id})"
        ondragover="prodDragOver(event,this)"
        ondragleave="prodDragLeave(this)"
        ondrop="prodDrop(event,${p.id},${cat.id})">
        <button class="btn-ocultar-prod no-print" onclick="ocultarProd(${p.id})" title="Remover do cardápio">✕</button>
        <button class="btn-col-break no-print ${hasBrk?'active':''}" onclick="toggleColBreakProd(${p.id})" title="${hasBrk?'Remover':'Inserir'} quebra de coluna aqui">⇥</button>
        <div class="prod-info">
          <div class="prod-nome" onclick="renomearProd(${p.id},'${nomeEsc}')" title="Clique para renomear" style="cursor:text;">${pNome}</div>
          ${showDesc && p.descricao ? `<div class="prod-desc">${p.descricao}</div>` : ''}
        </div>
        <div class="prod-precos">
          <span class="prod-preco" onclick="editarPreco(${p.id},'normal',${parseFloat(p.preco_normal)})">${fmtR(pn)}</span>
          ${pm != null ? `<span class="prod-preco-mini" onclick="editarPreco(${p.id},'mini',${parseFloat(p.preco_mini)})">${fmtR(pm)} mini</span>` : ''}
        </div>
      </div>`;
    }).join('');

  if (!prods) return '';

  return `<div class="cat-bloco" style="${breakBefore}">
    ${mostrarTit ? `<div class="secao-titulo-wrap" data-catid="${cat.id}"><div class="secao-titulo"><span class="star">★</span>${cat.nome}<span class="star">★</span></div></div>` : ''}
    ${prods}
  </div>`;
}

// ── DISTRIBUIÇÃO JS POR COLUNAS ───────────────────────
// Distribui itens individualmente em N colunas baseado na altura estimada.
// Isso garante fluxo real — sem dependência de CSS column-count.
function buildColsContent(cats, n, showDesc, bodyH, fs) {
  const em      = (fs || 1.3) * 16;
  const defTIT  = em * 1.85;
  const defROW  = em * (showDesc ? 1.35 : 0.95);
  const mh      = _measuredHeights;

  // Achatar em itens individuais
  const items = [];
  cats.forEach(cat => {
    const vis = cat.produtos.filter(p => !prodHidden.has(p.id));
    if (!vis.length) return;
    const tH = (mh && mh['t_' + cat.id]) || defTIT;
    items.push({ type:'title', cat, h: tH });
    vis.forEach(p => {
      const rH = (mh && mh['p_' + p.id]) || defROW;
      items.push({ type:'prod', cat, prod: p, h: rH });
    });
  });

  // Overhead de bloco de continuação (border 2px + margin .35em ≈ 9px).
  // Aplicado quando um prod (sem título) inicia uma nova coluna.
  const CONT_OVERHEAD = mh ? 10 : 0; // só aplica quando alturas foram medidas

  // Distribuir em colunas
  const cols = Array.from({length: n}, () => []);
  let ci = 0, used = 0;

  // Distribui uniformemente: usa totalH/n como alvo, limitado a bodyH
  const totalH = items.reduce((s, it) => s + it.h, 0);
  const targetColH = n > 1 ? Math.min(bodyH, Math.ceil(totalH / n)) : bodyH;

  items.forEach(item => {
    // Quebras forçadas
    if (item.type === 'title' && colBreakBefore.has(item.cat.id) && ci < n-1) {
      ci++; used = item.type === 'prod' ? CONT_OVERHEAD : 0;
    }
    if (item.type === 'prod'  && colBreakProd.has(item.prod.id)  && ci < n-1) {
      ci++; used = CONT_OVERHEAD; // prod começa continuação
    }
    // Quebra automática: respeita targetColH (distribuição uniforme) mas nunca excede bodyH
    if (used > 0 && used + item.h > targetColH && ci < n-1) {
      ci++;
      used = item.type === 'prod' ? CONT_OVERHEAD : 0;
    }
    cols[ci].push(item);
    used += item.h;
  });

  // Renderizar cada coluna
  return cols.map(colItems => {
    let html = '';
    let curCat = null, curProds = [], isCont = false;

    const flush = () => {
      if (curCat && curProds.length) {
        html += catBlocoHtml(curCat, showDesc, curProds, !isCont);
        isCont = true; curProds = [];
      }
    };

    colItems.forEach(item => {
      if (item.type === 'title') {
        flush(); curCat = item.cat; isCont = false;
      } else {
        if (!curCat) {
          // Continuação de categoria da coluna anterior (sem título nesta coluna)
          curCat = item.cat; isCont = true;
        } else if (curCat.id !== item.cat.id) {
          flush(); curCat = item.cat; isCont = true;
        }
        curProds.push(item.prod);
      }
    });
    flush();

    return `<div style="flex:1;min-width:0;overflow:hidden;">${html}</div>`;
  }).join('');
}

// ── FRENTE ────────────────────────────────────────────
function buildFrente(tpl, cats, cols, showDesc, tam, fontScale) {
  const fs       = fontScale || parseFloat(document.getElementById('inp-font')?.value) || 1.3;
  const ff       = document.getElementById('sel-font')?.value || 'Georgia, serif';
  const tamSel   = document.getElementById('sel-tam');
  const tamLabel = tamSel ? (tamSel.options[tamSel.selectedIndex].text.split('(')[1] || '').replace(')','') : '';
  const bodyH    = _bodyHOverride || Math.round(tam.h - fs*16*9);
  const colsHtml = buildColsContent(cats, cols, showDesc, bodyH, fs);

  return `<div class="cardapio-page tpl-${tpl}" style="width:${tam.w}px;height:${tam.h}px;display:flex;flex-direction:column;font-size:${fs}em;font-family:${ff};${coresStyle()}">
    <div class="page-boundary no-print" style="top:${tam.h}px;" data-label="Limite ${tamLabel}"></div>
    ${headerHtml('CARDÁPIO')}
    <div class="cp-body" style="flex:1;min-height:0;overflow:hidden;">
      <div class="cp-cols" style="display:flex;gap:.4em;height:100%;">${colsHtml}</div>
    </div>
    ${footerHtml()}
  </div>`;
}

// ── VERSO ─────────────────────────────────────────────
function buildVerso(tpl, cats, cols, showDesc, tam, fontScale) {
  const ig      = document.getElementById('inp-ig').value;
  const disc    = parseInt(document.getElementById('inp-disc').value) || 0;
  const tel     = document.getElementById('inp-tel').value;
  const p1n     = document.getElementById('p1-nome').value;
  const p1s     = (document.getElementById('p1-site')?.value) || '';
  const p1f     = (document.getElementById('p1-fone')?.value) || '';
  const p2n     = document.getElementById('p2-nome').value;
  const p2s     = (document.getElementById('p2-site')?.value) || '';
  const p2f     = (document.getElementById('p2-fone')?.value) || '';
  const feitoNm = document.getElementById('feito-nome').value;

  const fs       = fontScale || parseFloat(document.getElementById('inp-font')?.value) || 1.3;
  const ff       = document.getElementById('sel-font')?.value || 'Georgia, serif';
  const tamSel   = document.getElementById('sel-tam');
  const tamLabel = tamSel ? (tamSel.options[tamSel.selectedIndex].text.split('(')[1] || '').replace(')','') : '';
  const bodyH    = _bodyHOverride || Math.round(tam.h - fs*16*9);
  const colsHtml = buildColsContent(cats, cols, showDesc, bodyH, fs);

  // ── Social / Instagram block ──────────────────────
  let socialPart = '';
  if (ig) {
    const igHandle = ig.startsWith('@') ? ig : '@' + ig;
    const igUser   = ig.replace(/^@/, '');
    const igUrl    = 'https://instagram.com/' + igUser;
    const qrSvg    = makeQrSvg(igUrl);
    socialPart = `<div class="vb-social">
      ${qrSvg ? `<div class="vb-qr">${qrSvg}</div>` : ''}
      <div class="vb-social-text">
        <div style="font-size:.55em;text-transform:uppercase;letter-spacing:.1em;opacity:.8;">Siga-nos!</div>
        <div class="vb-ig-handle">${igHandle}</div>
        ${disc > 0 ? `<div class="vb-disc-box">
          📸 Siga, compartilhe e mostre:<br>
          <span class="vb-disc-pct">${disc}% OFF</span>
          na próxima compra
        </div>` : ''}
        ${tel ? `<div style="font-size:.58em;margin-top:.2em;"><i class="fab fa-whatsapp"></i> ${tel}</div>` : ''}
      </div>
    </div>`;
  }

  // ── Sponsors block ────────────────────────────────
  let patrocPart = '';
  if (p1n || p2n) {
    const gridCols = (p1n && p2n) ? 2 : 1;
    const p1Html = p1n ? `<div class="vb-patroc-item">
      ${p1LogoDataUrl ? `<img class="vb-patroc-logo" src="${p1LogoDataUrl}">` : ''}
      <div class="vb-p-nome">${p1n}</div>
      ${p1s ? `<div class="vb-p-sub">${p1s}</div>` : ''}
      ${p1f ? `<div class="vb-p-tel">${p1f}</div>` : ''}
    </div>` : '';
    const p2Html = p2n ? `<div class="vb-patroc-item">
      ${p2LogoDataUrl ? `<img class="vb-patroc-logo" src="${p2LogoDataUrl}">` : ''}
      <div class="vb-p-nome">${p2n}</div>
      ${p2s ? `<div class="vb-p-sub">${p2s}</div>` : ''}
      ${p2f ? `<div class="vb-p-tel">${p2f}</div>` : ''}
    </div>` : '';
    patrocPart = `<div class="vb-patroc">
      <div class="vb-patroc-header">⭐ Apoio ⭐</div>
      <div class="vb-patroc-grid" style="grid-template-columns:repeat(${gridCols},1fr)">
        ${p1Html}${p2Html}
      </div>
    </div>`;
  }

  // verso-bottom é FORA do cp-body para não ser cortado pelo overflow:hidden
  const versoBottomHtml = (socialPart || patrocPart)
    ? `<div class="verso-bottom">${socialPart}${patrocPart}</div>` : '';

  const feitoPart = feitoNm
    ? `<div class="vb-feito">Feito por: <b>${feitoNm}</b></div>` : '';

  return `<div class="cardapio-page tpl-${tpl}" style="width:${tam.w}px;height:${tam.h}px;display:flex;flex-direction:column;font-size:${fs}em;font-family:${ff};${coresStyle()}">
    <div class="page-boundary no-print" style="top:${tam.h}px;" data-label="Limite ${tamLabel}"></div>
    ${headerHtml('BEBIDAS')}
    <div class="cp-body" style="flex:1;min-height:0;overflow:hidden;">
      <div class="cp-cols" style="display:flex;gap:.4em;height:100%;">${colsHtml}</div>
    </div>
    ${versoBottomHtml}
    ${feitoPart}
    ${footerHtml()}
  </div>`;
}

// ── DISTRIBUIR COLUNAS ────────────────────────────────
function distribuirColunas(cats, n) {
  // Balanceia pelo número de produtos
  const cols = Array.from({length:n}, ()=>[]);
  const totais = Array(n).fill(0);
  cats.forEach(c => {
    const menor = totais.indexOf(Math.min(...totais));
    cols[menor].push(c);
    totais[menor] += c.produtos.length + 1;
  });
  return cols;
}

// ── EDIÇÃO DE PREÇO (via prompt) ─────────────────────
function editarPreco(pid, tipo, orig) {
  const atual = getPreco(pid, tipo, orig);
  const resp  = prompt(
    `Novo valor para este item (${tipo === 'mini' ? 'tamanho mini' : 'normal'}):\n(deixe em branco para usar o original)`,
    atual.toFixed(2).replace('.',',')
  );
  if (resp === null) return; // cancelou
  pushHistory();
  const v = parseFloat(resp.replace(',','.'));
  if (!isNaN(v) && v >= 0) {
    precosEdit[pid+'_'+tipo] = v;
  } else if (resp.trim() === '') {
    delete precosEdit[pid+'_'+tipo];
  }
  render();
}

// ── RENOMEAR PRODUTO ──────────────────────────────────
function renomearProd(pid, nomeOrig) {
  const atual = prodNomes[pid] ?? nomeOrig;
  const novo  = prompt('Novo nome para este item (só no cardápio impresso):', atual);
  if (novo === null) return;
  pushHistory();
  if (novo.trim() === '' || novo.trim() === nomeOrig) {
    delete prodNomes[pid];
  } else {
    prodNomes[pid] = novo.trim();
  }
  render();
}

// ── OCULTAR / RESTAURAR PRODUTOS ─────────────────────
function ocultarProd(pid) {
  pushHistory();
  prodHidden.add(pid);
  render();
}
function restaurarProdutos() {
  pushHistory();
  prodHidden.clear();
  prodNomes = {};
  render();
  document.getElementById('exp-status').textContent = 'Todos os produtos restaurados.';
}

// ── QUEBRA DE COLUNA ─────────────────────────────────
function toggleCatBreak(id, btn) {
  pushHistory();
  if (colBreakBefore.has(id)) colBreakBefore.delete(id);
  else colBreakBefore.add(id);
  btn.classList.toggle('on');
  render();
}
function toggleColBreakProd(pid) {
  pushHistory();
  if (colBreakProd.has(pid)) colBreakProd.delete(pid);
  else colBreakProd.add(pid);
  render();
}

// ── DRAG & DROP – CATEGORIAS ─────────────────────────
let catDragIdx = null;
function catDragStart(e, idx) {
  catDragIdx = idx;
  e.dataTransfer.effectAllowed = 'move';
}
function catDragOver(e, el) {
  e.preventDefault();
  e.dataTransfer.dropEffect = 'move';
  el.classList.add('drag-over');
}
function catDragLeave(el) { el.classList.remove('drag-over'); }
function catDrop(e, idx) {
  e.preventDefault();
  document.querySelectorAll('.cat-item').forEach(el => el.classList.remove('drag-over'));
  if (catDragIdx === null || catDragIdx === idx) return;
  pushHistory();
  const [cat] = allCats.splice(catDragIdx, 1);
  allCats.splice(idx, 0, cat);
  catDragIdx = null;
  lsSave(); // persiste a nova ordem das categorias
  buildCatList();
  render();
}

// ── DRAG & DROP – PRODUTOS ───────────────────────────
let prodDrag = { pid: null, catId: null };
function prodDragStart(e, pid, catId) {
  prodDrag = { pid, catId };
  e.dataTransfer.effectAllowed = 'move';
  e.stopPropagation();
}
function prodDragOver(e, el) {
  e.preventDefault();
  e.stopPropagation();
  e.dataTransfer.dropEffect = 'move';
  el.classList.add('drag-over');
}
function prodDragLeave(el) { el.classList.remove('drag-over'); }
function prodDrop(e, targetPid, targetCatId) {
  e.preventDefault();
  e.stopPropagation();
  document.querySelectorAll('.prod-row').forEach(el => el.classList.remove('drag-over'));
  if (!prodDrag.pid) return;
  pushHistory();
  const srcCat = allCats.find(c => c.id == prodDrag.catId);
  const tgtCat = allCats.find(c => c.id == targetCatId);
  if (!srcCat || !tgtCat) return;
  const srcIdx = srcCat.produtos.findIndex(p => p.id == prodDrag.pid);
  const tgtIdx = tgtCat.produtos.findIndex(p => p.id == targetPid);
  if (srcIdx === -1 || tgtIdx === -1) return;
  if (srcCat.id === tgtCat.id) {
    const [item] = srcCat.produtos.splice(srcIdx, 1);
    srcCat.produtos.splice(tgtIdx, 0, item);
  } else {
    const [item] = srcCat.produtos.splice(srcIdx, 1);
    tgtCat.produtos.splice(tgtIdx, 0, item);
    if (srcCat.produtos.length === 0) srcCat.visible = false;
  }
  prodDrag = { pid: null, catId: null };
  lsSave(); // persiste a nova ordem dos produtos
  buildCatList();
  render();
}

// ── TAMANHO ───────────────────────────────────────────
function applySize() {
  const tam = SIZES[document.getElementById('sel-tam').value];
  document.getElementById('cw').style.width = tam.w + 'px';
  fitZoom();
}

// ── ZOOM ──────────────────────────────────────────────
function ajZoom(d) { zoomV = Math.min(2, Math.max(0.15, zoomV+d)); applyZoom(); }
function fitZoom() {
  const area = document.getElementById('preview-area');
  const tam  = SIZES[document.getElementById('sel-tam').value];
  zoomV = Math.min((area.clientWidth-32)/tam.w, (area.clientHeight-32)/tam.h, 1);
  zoomV = Math.max(0.15, zoomV);
  applyZoom();
}
function applyZoom() {
  const tam = SIZES[document.getElementById('sel-tam').value];
  const cw  = document.getElementById('cw');
  cw.style.transform = `scale(${zoomV})`;
  cw.style.transformOrigin = 'top center';
  cw.style.marginBottom = ((tam.h * zoomV) - tam.h) + 'px';
  document.getElementById('zoom-lbl').textContent = Math.round(zoomV*100) + '%';
}

// ── PRINT PDF (html2canvas → jsPDF, usa #cw igual ao PNG) ──
async function printPDF() {
  const btn = document.querySelector('[onclick="printPDF()"]');
  const origLabel = btn ? btn.innerHTML : '';
  if (btn) { btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Gerando PDF...'; btn.disabled = true; }

  try {
    const { jsPDF } = window.jspdf;
    const tpl          = document.getElementById('sel-tpl').value;
    const showDesc     = document.getElementById('chk-desc').checked;
    const tam          = SIZES[document.getElementById('sel-tam').value];
    const cats1        = allCats.filter(c => c.visible && c.page===1);
    const cats2        = allCats.filter(c => c.visible && c.page===2);
    const cols1        = parseInt(document.getElementById('sel-cols').value)||2;
    const cols2        = parseInt(document.getElementById('sel-cols2').value)||2;
    const sangria      = document.getElementById('chk-sangria')?.checked;
    const fontScalePdf = parseFloat(document.getElementById('inp-font')?.value) || 1.3;

    const wMm = parseFloat(tam.wmm);
    const hMm = parseFloat(tam.hmm);
    // orientation explícita + format sem swap — jsPDF 2.x inverte dims com orientation
    const isLandscape = tam.w > tam.h;
    const orientation = isLandscape ? 'landscape' : 'portrait';
    // Para evitar o bug de double-swap do jsPDF, sempre passa [curto, longo] e deixa orientation resolver
    const fmtShort = Math.min(wMm, hMm);
    const fmtLong  = Math.max(wMm, hMm);

    // Renderiza em container fixo diretamente no body (sem constraint do #preview-area)
    const render = document.createElement('div');
    render.style.cssText = `position:fixed;top:0;left:0;width:${tam.w}px;height:${tam.h}px;z-index:999999;background:white;overflow:hidden;`;
    document.body.appendChild(render);

    // windowWidth/Height: faz o html2canvas "ver" o viewport como o tamanho da página
    const h2cOpts = { scale:2, useCORS:true, backgroundColor:'#ffffff', logging:false,
                      windowWidth:tam.w, windowHeight:tam.h };

    const capturePage = async (html) => {
      let pageHtml = html;
      if (sangria) pageHtml = `<div class="bleed-wrap show-bleed"><div class="crop-tl"></div><div class="crop-tr"></div><div class="crop-bl"></div><div class="crop-br"></div>${html}</div>`;
      render.innerHTML = pageHtml;
      // Oculta elementos marcados como no-print (html2canvas não respeita @media print)
      render.querySelectorAll('.no-print').forEach(el => el.style.display = 'none');
      await new Promise(r => setTimeout(r, 700));
      return html2canvas(render.firstElementChild, h2cOpts);
    };

    const pdf = new jsPDF({ orientation, unit:'mm', format:[fmtShort, fmtLong] });

    const c1 = await capturePage(buildFrente(tpl, cats1, cols1, showDesc, tam, fontScalePdf));
    pdf.addImage(c1.toDataURL('image/jpeg', 0.93), 'JPEG', 0, 0, wMm, hMm);

    const c2 = await capturePage(buildVerso(tpl, cats2, cols2, showDesc, tam, fontScalePdf));
    pdf.addPage([fmtShort, fmtLong], orientation);
    pdf.addImage(c2.toDataURL('image/jpeg', 0.93), 'JPEG', 0, 0, wMm, hMm);

    pdf.save('cardapio.pdf');
    document.body.removeChild(render);
  } catch(e) {
    console.error('printPDF error', e);
    alert('Erro ao gerar PDF: ' + e.message);
    if (document.body.contains(render)) document.body.removeChild(render);
  } finally {
    if (btn) { btn.innerHTML = origLabel; btn.disabled = false; }
  }
}

// ── EXPORT PNG ────────────────────────────────────────
async function exportImg() {
  const status = document.getElementById('exp-status');
  status.textContent = 'Gerando imagem...';
  const cw = document.getElementById('cw');
  const origT = cw.style.transform;
  const origM = cw.style.marginBottom;
  cw.style.transform = 'scale(1)';
  cw.style.marginBottom = '0';
  try {
    const canvas = await html2canvas(cw, {scale:2,useCORS:true,backgroundColor:'#ffffff',logging:false});
    const a = document.createElement('a');
    a.download = `cardapio-pag${activePage}.png`;
    a.href = canvas.toDataURL('image/png');
    a.click();
    status.textContent = 'Imagem salva!';
  } catch(e) {
    status.textContent = 'Erro ao gerar imagem.';
    console.error(e);
  } finally {
    cw.style.transform = origT;
    cw.style.marginBottom = origM;
  }
}
</script>
</body>
</html>
