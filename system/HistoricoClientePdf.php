<?php

namespace System;

require_once __DIR__ . '/PdfSimples.php';
require_once __DIR__ . '/HistoricoClienteService.php';

/** Monta o PDF "Histórico do cliente" (com a logo e a cor do estabelecimento). */
class HistoricoClientePdf
{
    private const ESQ = 36.0;
    private const DIR = 559.28;
    private const FIM = 796.0; // limite do conteúdo; abaixo fica o rodapé

    private PdfSimples $pdf;
    private float $y = 36;
    private string $marca = '#d9480f';
    private array $cliente = [];

    private static function din($v): string
    {
        return 'R$ ' . number_format((float)$v, 2, ',', '.');
    }

    private static function data($v, string $f = 'd/m/Y'): string
    {
        return $v ? date($f, strtotime((string)$v)) : '';
    }

    /**
     * Bytes da logo. Só lê do próprio sistema: arquivo dentro da pasta do app, ou endereço do armazenamento/domínio do sistema
     * (nunca um endereço qualquer, para o servidor não ser usado para acessar a rede interna).
     */
    public static function carregarLogo(?string $url, array $hostsPermitidos, string $raiz): ?string
    {
        $url = trim((string)$url);
        if ($url === '' || preg_match('~^(javascript|data):~i', $url)) {
            return null;
        }
        if (preg_match('~^https?://~i', $url)) {
            $host = strtolower((string)parse_url($url, PHP_URL_HOST));
            if (!in_array($host, array_filter(array_map('strtolower', $hostsPermitidos)), true)) {
                return null;
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
            $dados = curl_exec($ch);
            $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
            curl_close($ch);
            return ($ok && is_string($dados) && strlen($dados) <= 5 * 1024 * 1024) ? $dados : null;
        }
        $caminho = realpath(rtrim($raiz, '/') . '/' . ltrim(strtok($url, '?'), '/'));
        $base = realpath($raiz);
        if (!$caminho || !$base || !str_starts_with($caminho, $base . '/') || !preg_match('/\.(png|jpe?g|gif|webp)$/i', $caminho) || filesize($caminho) > 5 * 1024 * 1024) {
            return null;
        }
        return file_get_contents($caminho) ?: null;
    }

    /**
     * @param array $h       resultado de HistoricoClienteService::montar()
     * @param array $empresa ['nome','endereco','telefone','logo' => bytes|null, 'cor' => '#rrggbb']
     */
    public function gerar(array $h, array $empresa, string $periodo): string
    {
        $this->pdf = new PdfSimples();
        $this->marca = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($empresa['cor'] ?? '')) ? $empresa['cor'] : '#d9480f';
        $this->cliente = $h['cliente'];
        $this->pdf->novaPagina();
        $this->cabecalho($empresa, $periodo);
        $this->resumo($h);

        if (!$h['pedidos']) {
            $this->pdf->texto((self::ESQ + self::DIR) / 2, $this->y + 30, 'Nenhum pedido encontrado para este período.', 11, false, '#6f655d', 'c');
            $this->y += 60;
        }
        foreach ($h['pedidos'] as $p) {
            $this->pedido($p);
        }

        $this->garantir(40);
        $this->y += 6;
        $this->pdf->retangulo(self::ESQ, $this->y, self::DIR - self::ESQ, 28, $this->marca);
        $this->pdf->texto(self::ESQ + 12, $this->y + 8, 'TOTAL EM ABERTO', 12, true, '#ffffff');
        $this->pdf->texto(self::DIR - 12, $this->y + 7, self::din($h['resumo']['em_aberto']), 14, true, '#ffffff', 'd');

        $total = $this->pdf->totalPaginas();
        for ($i = 0; $i < $total; $i++) {
            $this->pdf->irParaPagina($i);
            $this->pdf->linha(self::ESQ, 810, self::DIR, 810);
            $this->pdf->texto(self::ESQ, 816, $empresa['nome'] . ' · Histórico de ' . $this->cliente['nome'], 7.5, false, '#6f655d');
            $this->pdf->texto(self::DIR, 816, 'Página ' . ($i + 1) . ' de ' . $total, 7.5, false, '#6f655d', 'd');
        }
        return $this->pdf->gerar('Histórico de ' . $this->cliente['nome']);
    }

    private function cabecalho(array $empresa, string $periodo): void
    {
        $x = self::ESQ;
        $logo = !empty($empresa['logo']) ? $this->pdf->imagem($empresa['logo'], self::ESQ, 34, 110, 66) : null;
        if ($logo) {
            $x = self::ESQ + $logo[0] + 12;
        }
        $maxEmpresa = 330 - $x;
        $y = 38.0;
        foreach (array_slice($this->pdf->quebrar($empresa['nome'], $maxEmpresa, 13, true), 0, 2) as $l) {
            $this->pdf->texto($x, $y, $l, 13, true);
            $y += 16;
        }
        foreach (array_filter([$empresa['endereco'] ?? '', !empty($empresa['telefone']) ? 'Tel: ' . $empresa['telefone'] : '']) as $info) {
            foreach (array_slice($this->pdf->quebrar($info, $maxEmpresa, 8.5), 0, 2) as $l) {
                $this->pdf->texto($x, $y, $l, 8.5, false, '#6f655d');
                $y += 11;
            }
        }

        $yd = 38.0;
        $this->pdf->texto(self::DIR, $yd, 'HISTÓRICO DO CLIENTE', 13, true, $this->marca, 'd');
        $yd += 18;
        foreach (array_slice($this->pdf->quebrar($this->cliente['nome'], 215, 11, true), 0, 2) as $l) {
            $this->pdf->texto(self::DIR, $yd, $l, 11, true, '#1c1612', 'd');
            $yd += 14;
        }
        $contato = trim($this->cliente['telefone'] . ($this->cliente['documento'] ? ' · ' . $this->cliente['documento'] : ''));
        foreach (array_filter([$contato, $periodo, 'Emitido em ' . date('d/m/Y H:i')]) as $info) {
            foreach ($this->pdf->quebrar($info, 220, 8.5) as $l) {
                $this->pdf->texto(self::DIR, $yd, $l, 8.5, false, '#6f655d', 'd');
                $yd += 11;
            }
        }

        $this->y = max($y, $yd, $logo ? 34 + $logo[1] : 0) + 6;
        $this->pdf->retangulo(self::ESQ, $this->y, self::DIR - self::ESQ, 2.2, $this->marca);
        $this->y += 12;
    }

    private function resumo(array $h): void
    {
        $r = $h['resumo'];
        $caixas = [['PEDIDOS', (string)$r['pedidos']], ['TOTAL DOS PEDIDOS', self::din($r['total'])], ['PAGO', self::din($r['pago'])], ['EM ABERTO', self::din($r['em_aberto'])]];
        $w = (self::DIR - self::ESQ - 18) / 4;
        foreach ($caixas as $i => [$rotulo, $valor]) {
            $x = self::ESQ + $i * ($w + 6);
            $this->pdf->retangulo($x, $this->y, $w, 36, null, '#d9d1c6');
            $this->pdf->texto($x + 8, $this->y + 6, $rotulo, 7, false, '#6f655d');
            $this->pdf->texto($x + 8, $this->y + 18, $valor, 12, true, $i === 3 && $r['em_aberto'] > 0.01 ? '#a12a0a' : '#1c1612');
        }
        $this->y += 44;

        $notas = [];
        if ($r['formas']) {
            $partes = [];
            foreach ($r['formas'] as $f => $v) {
                $partes[] = $f . ' ' . self::din($v);
            }
            $notas[] = 'Pago por forma de pagamento: ' . implode('  ·  ', $partes) . ($r['descontos'] > 0 ? '  ·  Descontos ' . self::din($r['descontos']) : '');
        }
        if ($h['excluidos_outro_nome'] > 0) {
            $notas[] = $h['excluidos_outro_nome'] . ' pedido(s) feitos com este telefone, mas em nome de outra pessoa, não estão neste histórico.';
        }
        foreach ($notas as $nota) {
            foreach ($this->pdf->quebrar($nota, self::DIR - self::ESQ, 8.5) as $l) {
                $this->pdf->texto(self::ESQ, $this->y, $l, 8.5, false, '#6f655d');
                $this->y += 11.5;
            }
        }
        $this->y += 4;
    }

    private function garantir(float $altura): bool
    {
        if ($this->y + $altura <= self::FIM) {
            return false;
        }
        $this->pdf->novaPagina();
        $this->y = 36;
        return true;
    }

    /** Linhas do corpo de um pedido: cada uma é [altura, função que desenha em $y]. */
    private function linhasDoPedido(array $p): array
    {
        $linhas = [];
        $texto = function (string $t, float $recuo, float $tam, string $cor, bool $negrito = false) use (&$linhas) {
            foreach ($this->pdf->quebrar($t, self::DIR - self::ESQ - $recuo - 12, $tam, $negrito) as $l) {
                $linhas[] = [$tam + 3, fn(float $y) => $this->pdf->texto(self::ESQ + $recuo, $y, $l, $tam, $negrito, $cor)];
            }
        };

        if ($p['itens']) {
            $linhas[] = [13, function (float $y) {
                $this->pdf->texto(self::ESQ + 8, $y + 2, 'ITEM', 7, false, '#6f655d');
                $this->pdf->texto(372, $y + 2, 'QTD', 7, false, '#6f655d', 'd');
                $this->pdf->texto(462, $y + 2, 'UNITÁRIO', 7, false, '#6f655d', 'd');
                $this->pdf->texto(self::DIR - 8, $y + 2, 'VALOR', 7, false, '#6f655d', 'd');
                $this->pdf->linha(self::ESQ + 8, $y + 11.5, self::DIR - 8, $y + 11.5);
            }];
            foreach ($p['itens'] as $i) {
                $nome = $i['nome'] . ($i['tamanho'] ? ' (' . $i['tamanho'] . ')' : '');
                foreach ($this->pdf->quebrar($nome, 300, 9) as $n => $l) {
                    $linhas[] = [12.5, function (float $y) use ($i, $l, $n) {
                        $this->pdf->texto(self::ESQ + 8, $y + 1.5, $l, 9);
                        if ($n === 0) {
                            $this->pdf->texto(372, $y + 1.5, (string)$i['qtd'], 9, false, '#1c1612', 'd');
                            $this->pdf->texto(462, $y + 1.5, self::din($i['unitario']), 9, false, '#1c1612', 'd');
                            $this->pdf->texto(self::DIR - 8, $y + 1.5, self::din($i['total']), 9, false, '#1c1612', 'd');
                        }
                    }];
                }
                if ($i['com']) {
                    $texto('+ ' . implode(', ', $i['com']), 18, 8, '#14663f');
                }
                if ($i['sem']) {
                    $texto('Sem: ' . implode(', ', $i['sem']), 18, 8, '#a12a0a');
                }
                if ($i['obs'] !== '') {
                    $texto('Obs: ' . $i['obs'], 18, 8, '#6f655d');
                }
            }
        } else {
            $texto('Sem itens registrados.', 8, 8.5, '#6f655d');
        }
        if ($p['observacao'] !== '') {
            $texto('Observação do pedido: ' . $p['observacao'], 8, 8, '#6f655d');
        }

        $linhas[] = [4, fn(float $y) => $this->pdf->linha(self::ESQ + 8, $y + 2, self::DIR - 8, $y + 2)];
        $texto('FORMA DE PAGAMENTO', 8, 7, '#6f655d', true);
        foreach ($p['pagamentos'] as $pg) {
            $texto($pg['forma'] . ' · ' . self::din($pg['valor']) . ' · ' . self::data($pg['data'], 'd/m/Y H:i') . ($pg['tipo'] === 'Recebimento de fiado' ? ' · recebimento de fiado' : ''), 8, 8.5, '#1c1612');
        }
        if ($p['desconto'] > 0) {
            $texto('Desconto · ' . self::din($p['desconto']), 8, 8.5, '#1c1612');
        }
        if ($p['em_aberto'] > 0.01) {
            $texto(($p['fiado'] > 0 ? 'Fiado' : 'A receber') . ' · falta ' . self::din($p['em_aberto']), 8, 8.5, '#a12a0a', true);
        } elseif (!$p['pagamentos'] && !$p['cancelado']) {
            $texto('Baixado sem forma de pagamento registrada.', 8, 8.5, '#6f655d');
        }
        return $linhas;
    }

    private function tituloPedido(array $p, bool $continua = false): void
    {
        $this->pdf->retangulo(self::ESQ, $this->y, self::DIR - self::ESQ, 19, '#f3eee7');
        $this->pdf->retangulo(self::ESQ, $this->y, 3, 19, $this->marca);
        $titulo = $p['id'] ? 'Pedido #' . $p['id'] : $p['origem'];
        $this->pdf->texto(self::ESQ + 10, $this->y + 5, $titulo . ($continua ? ' (continuação)' : ''), 9.5, true);
        $x = self::ESQ + 10 + $this->pdf->largura($titulo . ($continua ? ' (continuação)' : ''), 9.5, true) + 8;
        $extra = self::data($p['data']) . ' ' . $p['hora'] . ($p['id'] ? ' · ' . $p['origem'] : '');
        if (!HistoricoClienteService::nomeGenerico($p['nome_no_pedido']) && mb_strtolower(trim($p['nome_no_pedido'])) !== mb_strtolower(trim($this->cliente['nome']))) {
            $extra .= ' · em nome de ' . $p['nome_no_pedido'];
        }
        if ($p['dividido']) {
            $extra .= ' · conta dividida';
        }
        $direita = $p['situacao'] . '   ' . self::din($p['total']);
        $max = self::DIR - 8 - $this->pdf->largura($direita, 9.5, true) - 10 - $x;
        $this->pdf->texto($x, $this->y + 5.5, $this->pdf->quebrar($extra, max(40, $max), 8.5)[0], 8.5, false, '#6f655d');
        $cor = ['Pago' => '#14663f', 'Parcial' => '#7a5a00', 'Em aberto' => '#a12a0a'][$p['situacao']] ?? '#5e564e';
        $this->pdf->texto(self::DIR - 8, $this->y + 5, $direita, 9.5, true, $cor, 'd');
        $this->y += 21;
    }

    private function pedido(array $p): void
    {
        $linhas = $this->linhasDoPedido($p);
        $altura = 21 + array_sum(array_column($linhas, 0)) + 8;
        // mantém o pedido inteiro na mesma página; só divide se for maior que uma página
        $this->garantir($altura <= self::FIM - 36 ? $altura : 80);
        $this->tituloPedido($p);
        foreach ($linhas as [$h, $desenhar]) {
            if ($this->garantir($h)) {
                $this->tituloPedido($p, true);
            }
            $desenhar($this->y);
            $this->y += $h;
        }
        $this->y += 8;
    }
}
