<?php
namespace System;

/**
 * Camada visual e de SEO aplicada a TODAS as telas em um único lugar.
 *
 * - Telas internas (sistema logado): injeta fontes + tema.css, define a cor da marca, marca como "noindex".
 * - Telas de acesso (home, login, cadastro): injeta tema-publico.css e as tags de SEO (descrição, canonical, Open Graph, JSON-LD).
 * - Cardápio online: mantém o visual próprio e recebe só as tags de SEO enviadas pela própria tela via Tema::seo().
 */
class Tema
{
    /** Cores "de fábrica" antigas: se o estabelecimento nunca escolheu outra, usa o verde novo da marca. */
    private const CORES_PADRAO_ANTIGAS = ['#007bff', '#667eea', '#6f42c1', '#0d6efd', '#764ba2', ''];
    public const MARCA_PADRAO = '#d9480f';

    /** Telas sem login que usam o visual de "acesso" (fundo claro, cartão central). */
    private const TELAS_ACESSO = ['home', 'restaurantes', 'login', 'login_admin', 'register', 'onboarding', 'subscription_expired'];
    /** Telas públicas que NÃO recebem o tema do sistema (têm visual próprio). */
    private const TELAS_PROPRIAS = ['cardapio_online', 'central_impressao', 'cardapio_impresso', 'logout', 'notas_fiscais', '404'];
    /** Telas internas que NÃO recebem a camada "app" do celular (têm interface própria de celular ou são de impressão). */
    private const SEM_CAMADA_APP = ['central_impressao', 'gerar_pedido'];
    /** Telas de acesso que não devem aparecer no Google. */
    private const NAO_INDEXAR = ['login', 'login_admin', 'subscription_expired', 'onboarding'];

    private static array $seo = [];

    /** Chamado pelas telas para informar título, descrição, imagem e dados estruturados (JSON-LD). */
    public static function seo(array $dados): void
    {
        self::$seo = array_merge(self::$seo, $dados);
    }

    /** Liga o filtro de saída para a tela atual. */
    public static function iniciar(string $view): void
    {
        if (!in_array($view, self::TELAS_ACESSO, true) && !in_array($view, self::TELAS_PROPRIAS, true)) {
            // sistema logado: nada disso é para buscador
            if (!headers_sent()) {
                header('X-Robots-Tag: noindex, nofollow, noarchive');
            }
        } elseif (in_array($view, self::NAO_INDEXAR, true) && !headers_sent()) {
            header('X-Robots-Tag: noindex, follow');
        }
        ob_start(function ($html) use ($view) {
            try {
                return self::filtrar((string)$html, $view);
            } catch (\Throwable $e) {
                error_log('Tema: ' . $e->getMessage());
                return $html;
            }
        });
    }

    public static function filtrar(string $html, string $view): string
    {
        // o nome do app vem do ambiente com aspas literais ("Divino Delivery"): tira as aspas dos títulos e textos
        try {
            $bruto = (string)Config::getInstance()->get('app.name');
            $limpo = trim($bruto, " \t\n\r\0\x0B\"'");
            if ($bruto !== $limpo && $limpo !== '') {
                $html = str_replace([htmlspecialchars($bruto, ENT_QUOTES, 'UTF-8'), htmlspecialchars($bruto, ENT_COMPAT, 'UTF-8'), $bruto], $limpo, $html);
            }
        } catch (\Throwable $e) {
        }

        // só mexe em páginas HTML completas (nada de JSON, CSV, PDF...). Textos dentro de <script> (ex.: janela de impressão
        // montada em JavaScript) não contam: senão o tema seria injetado no meio de uma string do script.
        $mascara = self::mascarar($html);
        if (stripos($mascara, '</head>') === false || stripos($mascara, '<body') === false) {
            return $html;
        }
        if (in_array($view, ['logout', 'notas_fiscais', 'cardapio_impresso', '404'], true)) {
            return $html;
        }

        $acesso = in_array($view, self::TELAS_ACESSO, true);
        $propria = in_array($view, self::TELAS_PROPRIAS, true);
        $base = self::baseUrl();

        $injetar = '';
        if (!$propria) {
            $injetar .= self::fontes();
            $v = self::versao($acesso ? 'assets/css/tema-publico.css' : 'assets/css/tema.css');
            $injetar .= $acesso
                ? '<link rel="stylesheet" href="' . $base['raiz'] . 'assets/css/tema-publico.css?v=' . $v . '">' . "\n"
                : '<link rel="stylesheet" href="' . $base['raiz'] . 'assets/css/tema.css?v=' . $v . '">' . "\n";
            // a cor da marca vem DEPOIS do CSS do tema, senão a cor padrão do arquivo vence a escolhida em Configurações
            $injetar .= self::estiloMarca($view);
            // camada "app" do celular (barra de cima, abas, tabelas em cartões): só nas telas logadas
            if (!$acesso && !in_array($view, self::SEM_CAMADA_APP, true)) {
                $injetar .= '<link rel="stylesheet" href="' . $base['raiz'] . 'assets/css/app-mobile.css?v=' . self::versao('assets/css/app-mobile.css') . '">' . "\n"
                    . '<meta name="mobile-web-app-capable" content="yes">' . "\n"
                    . '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
                    . '<meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n"
                    . '<meta name="apple-mobile-web-app-title" content="' . self::e(self::nomeApp()) . '">' . "\n"
                    . '<script defer src="' . $base['raiz'] . 'assets/js/app-mobile.js?v=' . self::versao('assets/js/app-mobile.js') . '"></script>' . "\n";
            }
        }
        $injetar .= self::tagsSeo($view, $acesso, $propria, $html, $base);
        if (!$propria) {
            $injetar .= '<meta name="theme-color" content="' . ($acesso ? self::MARCA_PADRAO : self::marca()) . '">' . "\n";
        }

        if (!$propria && $view !== 'central_impressao') {
            $injetar .= '<script src="' . $base['raiz'] . 'assets/js/icones.js?v=' . self::versao('assets/js/icones.js') . '"></script>' . "\n";
        }
        $html = substr_replace($html, $injetar, stripos($mascara, '</head>'), 0);

        // área segura do celular (notch e barra de gestos): o app precisa de viewport-fit=cover
        if (!$propria && !$acesso && !in_array($view, self::SEM_CAMADA_APP, true)) {
            $html = preg_replace_callback('~<meta\s+name=(["\'])viewport\1\s+content=(["\'])([^"\']*)\2~i', function ($m) {
                return stripos($m[3], 'viewport-fit') === false ? '<meta name=' . $m[1] . 'viewport' . $m[1] . ' content=' . $m[2] . rtrim($m[3], ', ') . ', viewport-fit=cover' . $m[2] : $m[0];
            }, $html, 1);
        }

        // cores "de fábrica" antigas (roxo/azul) escritas direto no CSS das telas passam a usar a cor da marca.
        // Só mexe em <style> e style="..."; textos de JavaScript (gráficos etc.) ficam como estão.
        if (!$propria) {
            $html = self::recolorirCss($html);
        }

        // ícones Font Awesome -> Phosphor (o que já está no HTML sai pronto; o que o JS criar depois é trocado por assets/js/icones.js)
        if (!$propria && !in_array($view, ['central_impressao'], true)) {
            $html = self::trocarIcones($html);
        }

        // imagens das telas internas carregam só quando chegam perto da tela (listas com dezenas de fotos pesavam MBs no celular).
        // Só tags <img> reais: o que está dentro de <script>/<style> fica como está.
        if (!$propria && $view !== 'central_impressao') {
            $m2 = self::mascarar($html);
            if (preg_match_all('~<img\b[^>]*>~i', $m2, $imgs, PREG_OFFSET_CAPTURE) && !empty($imgs[0])) {
                foreach (array_reverse($imgs[0]) as [$tag, $pos]) {
                    if (stripos($tag, 'loading=') === false) {
                        $html = substr_replace($html, '<img loading="lazy" decoding="async"', $pos, 4);
                    }
                }
            }
        }

        // CSS/JS locais ganham ?v=<data do arquivo>: o navegador nunca usa uma cópia antiga depois de uma atualização
        $html = preg_replace_callback('~\b(href|src)=(["\'])((?:\./|/)?assets/(?:css|js)/[A-Za-z0-9_./-]+\.(?:css|js))\2~', function ($m) {
            $arq = __DIR__ . '/../' . ltrim($m[3], './');
            $v = @filemtime($arq);
            return $v ? $m[1] . '=' . $m[2] . $m[3] . '?v=' . $v . $m[2] : $m[0];
        }, $html);

        // CSS antigo de "correção responsiva" que força larguras/margens e atrapalha o novo layout
        if (!$propria && !$acesso) {
            $html = preg_replace('~<link[^>]+responsive-fix\.css[^>]*>\s*~i', '', $html);
        }

        $mascara = self::mascarar($html);

        // título: a tela pode pedir um título melhor
        if (!empty(self::$seo['title'])) {
            $titulo = '<title>' . htmlspecialchars(self::$seo['title'], ENT_QUOTES, 'UTF-8') . '</title>';
            if (preg_match('~<title>.*?</title>~is', $mascara, $m, PREG_OFFSET_CAPTURE)) {
                $html = substr_replace($html, $titulo, $m[0][1], strlen($m[0][0]));
            } elseif (preg_match('~<head[^>]*>~i', $mascara, $m, PREG_OFFSET_CAPTURE)) {
                $html = substr_replace($html, $titulo, $m[0][1] + strlen($m[0][0]), 0);
            }
            $mascara = self::mascarar($html);
        }

        // classe no <body> para o CSS saber em que tipo de tela está
        if (!$propria && preg_match('~<body([^>]*)>~i', $mascara, $m, PREG_OFFSET_CAPTURE)) {
            $classe = ($acesso ? 'ds-auth' : 'ds-app') . ' ds-v-' . preg_replace('/[^A-Za-z0-9_-]/', '', $view);
            $atributos = $m[1][0];
            if (preg_match('~class=(["\'])(.*?)\1~i', $atributos, $c)) {
                $novoCorpo = '<body' . str_replace($c[0], 'class=' . $c[1] . trim($c[2] . ' ' . $classe) . $c[1], $atributos) . '>';
            } else {
                $novoCorpo = '<body' . $atributos . ' class="' . $classe . '">';
            }
            $html = substr_replace($html, $novoCorpo, $m[0][1], strlen($m[0][0]));
        }
        return $html;
    }

    /** Cópia do HTML com o conteúdo de <script> e <style> trocado por espaços (mesmo tamanho), para achar tags reais. */
    private static function mascarar(string $html): string
    {
        return preg_replace_callback('~(<(script|style)\b[^>]*>)(.*?)(</\2>)~is', function ($m) {
            return $m[1] . str_repeat(' ', strlen($m[3])) . $m[4];
        }, $html) ?? $html;
    }

    private static function trocarIcones(string $html): string
    {
        static $mapa = null;
        $mapa ??= require __DIR__ . '/IconeMapa.php';
        $mods = ['fa-2x' => 'ds-i2x', 'fa-3x' => 'ds-i3x', 'fa-4x' => 'ds-i4x', 'fa-5x' => 'ds-i5x', 'fa-lg' => 'ds-ilg', 'fa-sm' => 'ds-ism', 'fa-xs' => 'ds-ism', 'fa-spin' => 'ds-spin', 'fa-pulse' => 'ds-spin', 'fa-fw' => ''];
        $solta = ['fas', 'far', 'fa', 'fa-solid', 'fa-regular'];
        return preg_replace_callback('~<(i|span)\b([^>]*?)\bclass=(["\'])([^"\']*\bfa-[^"\']*)\3([^>]*)>~', function ($m) use ($mapa, $mods, $solta) {
            if (strpos($m[2] . $m[5], 'data-fa-keep') !== false) {
                return $m[0];
            }
            $saida = [];
            $icone = null;
            foreach (preg_split('/\s+/', trim($m[4])) as $t) {
                if ($t === '' || in_array($t, $solta, true)) { continue; }
                if (strpos($t, 'fa-') === 0) {
                    if (array_key_exists($t, $mods)) { if ($mods[$t] !== '') { $saida[] = $mods[$t]; } continue; }
                    if ($icone === null && isset($mapa[substr($t, 3)])) { $icone = $mapa[substr($t, 3)]; continue; }
                }
                $saida[] = $t;
            }
            if ($icone === null) {
                return $m[0];
            }
            $saida[] = 'ph-duotone ph-' . $icone;
            return '<' . $m[1] . $m[2] . 'class=' . $m[3] . implode(' ', $saida) . $m[3] . $m[5] . '>';
        }, $html);
    }

    private static function recolorirCss(string $html): string
    {
        $trocar = function (string $css): string {
            $css = preg_replace('/#(667eea|6f42c1|007bff|0d6efd|5a67d8|7c3aed)\b/i', 'var(--ds-brand)', $css);
            $css = preg_replace('/#(764ba2|5a32a3|0056b3|4527a0)\b/i', 'var(--ds-brand-600)', $css);
            $css = preg_replace('/rgba\(\s*(102\s*,\s*126\s*,\s*234|111\s*,\s*66\s*,\s*193|0\s*,\s*123\s*,\s*255)\s*,/i', 'rgba(var(--ds-brand-rgb),', $css);
            return $css;
        };
        $html = preg_replace_callback('~(<style\b[^>]*>)(.*?)(</style>)~is', fn($m) => $m[1] . $trocar($m[2]) . $m[3], $html);
        // atributos style="..." (aspas duplas): usa só o que está dentro das aspas
        $html = preg_replace_callback('~(\sstyle=")([^"]*)(")~i', fn($m) => $m[1] . $trocar($m[2]) . $m[3], $html);
        return $html;
    }

    /* ---------------------------------------------------------------- marca */

    private static ?string $marcaCache = null;

    public static function marca(): string
    {
        if (self::$marcaCache !== null) {
            return self::$marcaCache;
        }
        $cor = '';
        $forcada = getenv('DS_MARCA_FORCADA');
        if ($forcada && preg_match('/^#[0-9a-fA-F]{6}$/', $forcada)) {
            return self::$marcaCache = strtolower($forcada);
        }
        try {
            $tenantId = $_SESSION['tenant_id'] ?? null;
            $filialId = $_SESSION['filial_id'] ?? null;
            if ($tenantId && $filialId) {
                // cor escolhida em Configurações > Aparência (gravada por filial)
                $linha = Database::getInstance()->fetch(
                    "SELECT setting_value FROM filial_settings WHERE tenant_id = ? AND filial_id = ? AND setting_key = 'cor_primaria'",
                    [$tenantId, $filialId]
                );
                if ($linha && !empty($linha['setting_value'])) {
                    $cor = strtolower(trim((string)$linha['setting_value']));
                }
            }
            // sem escolha da filial: usa a cor do cadastro do estabelecimento, desde que não seja a de fábrica
            if (!preg_match('/^#[0-9a-f]{6}$/', $cor)) {
                $cor = strtolower(trim((string)($_SESSION['tenant']['cor_primaria'] ?? '')));
                if (in_array($cor, self::CORES_PADRAO_ANTIGAS, true)) {
                    $cor = '';
                }
            }
        } catch (\Throwable $e) {
            $cor = '';
        }
        return self::$marcaCache = (preg_match('/^#[0-9a-f]{6}$/', $cor) ? $cor : self::MARCA_PADRAO);
    }

    private static function estiloMarca(string $view): string
    {
        // páginas de divulgação/acesso usam sempre a cor da plataforma; a cor escolhida vale dentro do sistema
        $hex = in_array($view, self::TELAS_ACESSO, true) ? self::MARCA_PADRAO : self::marca();
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        $mistura = function (float $t, int $alvo) use ($r, $g, $b) {
            return sprintf('#%02x%02x%02x', round($r + ($alvo - $r) * $t), round($g + ($alvo - $g) * $t), round($b + ($alvo - $b) * $t));
        };
        $css = ':root{'
            . '--ds-brand:' . $hex . ';--ds-brand-rgb:' . "$r,$g,$b" . ';'
            . '--ds-brand-600:' . $mistura(.18, 0) . ';--ds-brand-700:' . $mistura(.34, 0) . ';'
            . '--ds-brand-hi:' . $mistura(.22, 255) . ';--ds-brand-100:' . $mistura(.82, 255) . ';--ds-brand-50:' . $mistura(.92, 255) . ';'
            . '--primary-color:' . $hex . ' !important;--primary-light:' . $hex . '20 !important;'
            . '}';
        return '<style id="ds-marca">' . $css . '</style>' . "\n";
    }

    private static function fontes(): string
    {
        return '<link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
            . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"
            . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,600;9..144,700&family=Manrope:wght@400;500;600;700;800&display=swap">' . "\n"
            . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.1/src/duotone/style.css">' . "\n"
            . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.1/src/bold/style.css">' . "\n";
    }

    /* ------------------------------------------------------------------ SEO */

    public static function baseUrl(): array
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost');
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
        $origem = ($https ? 'https' : 'http') . '://' . $host;
        return ['origem' => $origem, 'raiz' => $dir, 'url' => $origem . $dir];
    }

    private static ?array $logoCache = null;

    /** Logo do estabelecimento logado: da filial, ou do cadastro do estabelecimento. Só aceita caminho local ou http(s). */
    public static function logoDoEstabelecimento(): ?string
    {
        if (self::$logoCache !== null) {
            return self::$logoCache['url'];
        }
        self::$logoCache = ['url' => null];
        try {
            $tenantId = $_SESSION['tenant_id'] ?? null;
            if ($tenantId) {
                $filialId = $_SESSION['filial_id'] ?? null;
                $linha = Database::getInstance()->fetch(
                    "SELECT f.logo_url AS filial_logo, t.logo_url AS tenant_logo
                     FROM tenants t LEFT JOIN filiais f ON f.id = ? AND f.tenant_id = t.id
                     WHERE t.id = ?",
                    [$filialId, $tenantId]
                );
                $url = trim((string)($linha['filial_logo'] ?? '')) ?: trim((string)($linha['tenant_logo'] ?? ''));
                self::$logoCache['url'] = self::logoValida($url);
            }
        } catch (\Throwable $e) {
        }
        return self::$logoCache['url'];
    }

    public static function logoValida(?string $url): ?string
    {
        $url = trim((string)$url);
        if ($url === '' || preg_match('~^(javascript|data):~i', $url) || preg_match('/[\s"\'<>]/', $url)) {
            return null;
        }
        return $url;
    }

    public static function urlAbsoluta(string $u): string
    {
        if (preg_match('~^https?://~i', $u)) {
            return $u;
        }
        return self::baseUrl()['origem'] . '/' . ltrim($u, '/');
    }

    public static function nomeApp(): string
    {
        $nome = '';
        try {
            $nome = (string)Config::getInstance()->get('app.name');
        } catch (\Throwable $e) {
        }
        $nome = trim($nome, " \t\n\r\0\x0B\"'");
        return $nome !== '' ? $nome : 'Divino Delivery';
    }

    private static function tagsSeo(string $view, bool $acesso, bool $propria, string $html, array $base): string
    {
        $seo = self::$seo;
        $nomeApp = self::nomeApp();
        $padrao = [
            'home' => [
                'title' => $nomeApp . ' · Sistema de gestão para restaurantes, lanchonetes e delivery',
                'description' => 'Sistema completo para restaurante, lanchonete e delivery: pedidos por mesa e comanda, cardápio online, impressão automática na cozinha, financeiro, estoque e relatórios. Funciona também sem internet. Teste grátis.',
                'canonical' => $base['url'],
                'robots' => 'index, follow, max-image-preview:large',
            ],
            'register' => [
                'title' => 'Criar conta grátis · ' . $nomeApp,
                'description' => 'Cadastre seu restaurante, lanchonete ou delivery em poucos minutos e comece a receber pedidos, imprimir na cozinha e controlar o caixa.',
                'canonical' => $base['url'] . 'index.php?view=register',
                'robots' => 'index, follow',
            ],
            'login' => [
                'title' => 'Entrar · ' . $nomeApp,
                'description' => 'Acesse o sistema de gestão do seu estabelecimento.',
                'canonical' => $base['url'] . 'index.php?view=login',
                'robots' => 'noindex, follow',
            ],
        ];
        $d = array_merge($padrao[$view] ?? [], $seo);
        $out = '';

        // nada de duplicar o que a tela já tem
        $tem = fn(string $padraoBusca) => (bool)preg_match($padraoBusca, $html);

        if (!$acesso && !$propria) {
            $logo = self::logoDoEstabelecimento();
            $icone = $logo ? self::urlAbsoluta($logo) : $base['url'] . 'assets/img/pwa/icon-192.png';
            $favicon = $tem('~rel=["\'](shortcut )?icon["\']~i') ? '' : '<link rel="icon" href="' . self::e($icone) . '">' . "\n" . '<link rel="apple-touch-icon" href="' . self::e($icone) . '">' . "\n";
            return '<meta name="robots" content="noindex, nofollow, noarchive">' . "\n" . $favicon;
        }
        if (!$propria || !empty($seo)) {
            if (!empty($d['description']) && !$tem('~<meta[^>]+name=["\']description["\']~i')) {
                $out .= '<meta name="description" content="' . self::e($d['description']) . '">' . "\n";
            }
            if (!empty($d['robots']) && !$tem('~<meta[^>]+name=["\']robots["\']~i')) {
                $out .= '<meta name="robots" content="' . self::e($d['robots']) . '">' . "\n";
            }
            if (!empty($d['canonical']) && !$tem('~<link[^>]+rel=["\']canonical["\']~i')) {
                $out .= '<link rel="canonical" href="' . self::e($d['canonical']) . '">' . "\n";
            }
            $titulo = $d['title'] ?? null;
            if (!$titulo && preg_match('~<title>(.*?)</title>~is', $html, $m)) {
                $titulo = trim(html_entity_decode(strip_tags($m[1])));
            }
            $imagem = $d['image'] ?? ($base['url'] . 'assets/img/pwa/og-image.png');
            if ($titulo && !$tem('~property=["\']og:title["\']~i')) {
                $out .= '<meta property="og:locale" content="pt_BR">' . "\n"
                    . '<meta property="og:site_name" content="' . self::e($d['site_name'] ?? $nomeApp) . '">' . "\n"
                    . '<meta property="og:type" content="' . self::e($d['type'] ?? 'website') . '">' . "\n"
                    . '<meta property="og:title" content="' . self::e($titulo) . '">' . "\n"
                    . (!empty($d['description']) ? '<meta property="og:description" content="' . self::e($d['description']) . '">' . "\n" : '')
                    . (!empty($d['canonical']) ? '<meta property="og:url" content="' . self::e($d['canonical']) . '">' . "\n" : '')
                    . '<meta property="og:image" content="' . self::e($imagem) . '">' . "\n"
                    . '<meta name="twitter:card" content="summary_large_image">' . "\n"
                    . '<meta name="twitter:title" content="' . self::e($titulo) . '">' . "\n"
                    . (!empty($d['description']) ? '<meta name="twitter:description" content="' . self::e($d['description']) . '">' . "\n" : '')
                    . '<meta name="twitter:image" content="' . self::e($imagem) . '">' . "\n";
            }
        }
        foreach ((array)($seo['jsonld'] ?? []) as $bloco) {
            $out .= '<script type="application/ld+json">' . json_encode($bloco, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
        }
        if (!$tem('~rel=["\'](shortcut )?icon["\']~i')) {
            $iconePedido = !empty($seo['icone']) ? self::logoValida($seo['icone']) : null;
            if ($iconePedido) {
                $out .= '<link rel="icon" href="' . self::e(self::urlAbsoluta($iconePedido)) . '">' . "\n"
                    . '<link rel="apple-touch-icon" href="' . self::e(self::urlAbsoluta($iconePedido)) . '">' . "\n";
            } else {
                $out .= '<link rel="icon" type="image/png" sizes="192x192" href="' . $base['raiz'] . 'assets/img/pwa/icon-192.png">' . "\n"
                    . '<link rel="apple-touch-icon" href="' . $base['raiz'] . 'assets/img/pwa/icon-192.png">' . "\n";
            }
        }
        return $out;
    }

    private static function e(string $t): string
    {
        return htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
    }

    private static function versao(string $arquivo): int
    {
        return (int)@filemtime(__DIR__ . '/../' . $arquivo) ?: time();
    }
}
