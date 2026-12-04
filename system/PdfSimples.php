<?php

namespace System;

/**
 * Gerador de PDF enxuto (A4 retrato), sem bibliotecas externas: texto em Helvetica (fontes padrão do PDF, acentos do
 * português via Windows-1252), retângulos, linhas e imagens (qualquer formato lido pela GD, gravado como JPEG).
 * Coordenadas em pontos, com a origem no CANTO SUPERIOR ESQUERDO.
 */
class PdfSimples
{
    public const LARGURA = 595.28;
    public const ALTURA = 841.89;

    private array $paginas = [];
    private int $atual = -1;
    private array $imagens = [];

    // larguras (milésimos de em) dos caracteres 32..126
    private const NORMAL = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584];
    private const NEGRITO = [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584];

    public function novaPagina(): void
    {
        $this->paginas[] = '';
        $this->atual = count($this->paginas) - 1;
    }

    public function totalPaginas(): int
    {
        return count($this->paginas);
    }

    /** Volta a escrever numa página já criada (usado no rodapé "Página X de Y"). */
    public function irParaPagina(int $indice): void
    {
        $this->atual = $indice;
    }

    private static function codificar(string $t): string
    {
        $t = str_replace(["\u{2212}", "\t", "\r", "\n"], ['-', ' ', ' ', ' '], $t);
        $c = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $t);
        return $c === false ? preg_replace('/[^\x20-\x7E]/', '?', $t) : $c;
    }

    private static function larguraBytes(string $b, bool $negrito): int
    {
        $tabela = $negrito ? self::NEGRITO : self::NORMAL;
        $soma = 0;
        $n = strlen($b);
        for ($i = 0; $i < $n; $i++) {
            $o = ord($b[$i]);
            if ($o >= 32 && $o <= 126) {
                $soma += $tabela[$o - 32];
                continue;
            }
            // letra acentuada tem a largura da letra sem acento
            $base = @iconv('Windows-1252', 'ASCII//TRANSLIT', $b[$i]);
            $ob = ($base !== false && $base !== '') ? ord($base[0]) : 0;
            if ($o === 0xB7) {
                $soma += 278;
            } else {
                $soma += ($ob >= 32 && $ob <= 126 && ctype_alpha($base[0])) ? $tabela[$ob - 32] : 556;
            }
        }
        return $soma;
    }

    public function largura(string $texto, float $tam, bool $negrito = false): float
    {
        return self::larguraBytes(self::codificar($texto), $negrito) * $tam / 1000;
    }

    /** Quebra o texto em linhas que cabem em $max pontos (palavras gigantes são cortadas). */
    public function quebrar(string $texto, float $max, float $tam, bool $negrito = false): array
    {
        $linhas = [];
        $linha = '';
        foreach (preg_split('/\s+/u', trim($texto)) ?: [] as $palavra) {
            $tentativa = $linha === '' ? $palavra : $linha . ' ' . $palavra;
            if ($this->largura($tentativa, $tam, $negrito) <= $max) {
                $linha = $tentativa;
                continue;
            }
            if ($linha !== '') {
                $linhas[] = $linha;
            }
            while ($this->largura($palavra, $tam, $negrito) > $max && mb_strlen($palavra) > 1) {
                $corte = mb_strlen($palavra) - 1;
                while ($corte > 1 && $this->largura(mb_substr($palavra, 0, $corte), $tam, $negrito) > $max) {
                    $corte--;
                }
                $linhas[] = mb_substr($palavra, 0, $corte);
                $palavra = mb_substr($palavra, $corte);
            }
            $linha = $palavra;
        }
        if ($linha !== '') {
            $linhas[] = $linha;
        }
        return $linhas ?: [''];
    }

    private static function cor(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = '000000';
        }
        return sprintf('%.3F %.3F %.3F', hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255);
    }

    /** $y é o topo da linha de texto. $alinhar: 'e' (esquerda em $x), 'd' (termina em $x), 'c' (centro em $x). */
    public function texto(float $x, float $y, string $texto, float $tam = 9, bool $negrito = false, string $cor = '#1c1612', string $alinhar = 'e'): void
    {
        $b = self::codificar($texto);
        if ($alinhar !== 'e') {
            $w = self::larguraBytes($b, $negrito) * $tam / 1000;
            $x -= $alinhar === 'd' ? $w : $w / 2;
        }
        $b = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $b);
        $this->paginas[$this->atual] .= sprintf("BT /%s %.2F Tf %s rg %.2F %.2F Td (%s) Tj ET\n", $negrito ? 'F2' : 'F1', $tam, self::cor($cor), $x, self::ALTURA - $y - $tam * 0.8, $b);
    }

    public function retangulo(float $x, float $y, float $w, float $h, ?string $preencher = null, ?string $borda = null, float $espessura = 0.6): void
    {
        $op = $preencher && $borda ? 'B' : ($preencher ? 'f' : 'S');
        $s = 'q ';
        if ($preencher) {
            $s .= self::cor($preencher) . ' rg ';
        }
        if ($borda) {
            $s .= self::cor($borda) . ' RG ' . sprintf('%.2F w ', $espessura);
        }
        $this->paginas[$this->atual] .= $s . sprintf("%.2F %.2F %.2F %.2F re %s Q\n", $x, self::ALTURA - $y - $h, $w, $h, $op);
    }

    public function linha(float $x1, float $y1, float $x2, float $y2, string $cor = '#e2dbd1', float $espessura = 0.6): void
    {
        $this->paginas[$this->atual] .= sprintf("q %s RG %.2F w %.2F %.2F m %.2F %.2F l S Q\n", self::cor($cor), $espessura, $x1, self::ALTURA - $y1, $x2, self::ALTURA - $y2);
    }

    /**
     * Desenha uma imagem (bytes de PNG/JPG/GIF/WEBP) dentro da caixa, mantendo a proporção.
     * @return array{0:float,1:float}|null largura e altura desenhadas, ou null se a imagem não puder ser lida
     */
    public function imagem(string $bytes, float $x, float $y, float $maxW, float $maxH): ?array
    {
        $chave = md5($bytes);
        if (!isset($this->imagens[$chave])) {
            $dim = @getimagesizefromstring($bytes);
            if (!$dim || $dim[0] < 1 || $dim[1] < 1 || $dim[0] * $dim[1] > 25000000) {
                return null;
            }
            $orig = @imagecreatefromstring($bytes);
            if (!$orig) {
                return null;
            }
            $escala = min(1, 500 / max($dim[0], $dim[1]));
            $w = max(1, (int)round($dim[0] * $escala));
            $h = max(1, (int)round($dim[1] * $escala));
            $tela = imagecreatetruecolor($w, $h);
            imagefill($tela, 0, 0, imagecolorallocate($tela, 255, 255, 255)); // fundo branco para PNG transparente
            imagecopyresampled($tela, $orig, 0, 0, 0, 0, $w, $h, $dim[0], $dim[1]);
            ob_start();
            imagejpeg($tela, null, 90);
            $jpg = ob_get_clean();
            imagedestroy($orig);
            imagedestroy($tela);
            $this->imagens[$chave] = ['nome' => 'Im' . (count($this->imagens) + 1), 'w' => $w, 'h' => $h, 'dados' => $jpg];
        }
        $im = $this->imagens[$chave];
        $f = min($maxW / $im['w'], $maxH / $im['h']);
        $dw = $im['w'] * $f;
        $dh = $im['h'] * $f;
        $this->paginas[$this->atual] .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $dw, $dh, $x, self::ALTURA - $y - $dh, $im['nome']);
        return [$dw, $dh];
    }

    public function gerar(string $titulo = ''): string
    {
        $obj = [];
        $obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $obj[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $obj[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $obj[5] = '<< /Title (' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::codificar($titulo)) . ') /Producer (Divino Delivery) /CreationDate (D:' . date('YmdHis') . ') >>';
        $n = 6;
        $xobj = '';
        foreach ($this->imagens as $im) {
            $obj[$n] = "<< /Type /XObject /Subtype /Image /Width {$im['w']} /Height {$im['h']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($im['dados']) . " >>\nstream\n" . $im['dados'] . "\nendstream";
            $xobj .= "/{$im['nome']} $n 0 R ";
            $n++;
        }
        $filhos = [];
        foreach ($this->paginas as $conteudo) {
            $z = gzcompress($conteudo);
            $obj[$n] = '<< /Filter /FlateDecode /Length ' . strlen($z) . " >>\nstream\n" . $z . "\nendstream";
            $obj[$n + 1] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::LARGURA . ' ' . self::ALTURA . '] /Contents ' . $n . ' 0 R /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /XObject << ' . $xobj . '>> >> >>';
            $filhos[] = ($n + 1) . ' 0 R';
            $n += 2;
        }
        $obj[2] = '<< /Type /Pages /Count ' . count($filhos) . ' /Kids [' . implode(' ', $filhos) . '] >>';
        ksort($obj);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $pos = [];
        foreach ($obj as $id => $corpo) {
            $pos[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$corpo\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($obj) + 1) . "\n0000000000 65535 f \n";
        foreach ($obj as $id => $corpo) {
            $pdf .= sprintf("%010d 00000 n \n", $pos[$id]);
        }
        return $pdf . 'trailer << /Size ' . (count($obj) + 1) . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n$xref\n%%EOF";
    }
}
