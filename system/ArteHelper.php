<?php
namespace System;

/**
 * Escolhe a ilustração (assets/img/arte/*.svg) para produtos que ainda não têm foto,
 * a partir do nome e da categoria. A mesma regra existe em JavaScript no cardápio online.
 */
class ArteHelper
{
    private const REGRAS = [
        'pizza' => ['pizza'],
        'drink' => ['suco', 'refri', 'coca', 'guarana', 'fanta', 'sprite', 'agua', 'cerveja', 'chopp', 'vinho', 'drink', 'bebida', 'limonada', 'energetico', 'cafe', 'shake', 'vitamina', 'long neck', 'lata', 'heineken', 'brahma', 'skol', 'antarctica', 'itaipava', 'pepsi', 'cha ', 'h2o', 'soda', 'caipirinha', 'batida', 'whisky', 'vodka', 'gin'],
        'cake' => ['sobremesa', 'doce', 'sorvete', 'bolo', 'pudim', 'brownie', 'acai', 'torta', 'chocolate', 'mousse', 'picole', 'alfajor', 'bombom', 'trufa', 'petit gateau', 'milkshake'],
        'fries' => ['batata', 'porcao', 'porcoes', 'frita', 'isca', 'onion', 'pastel', 'coxinha', 'salgado', 'nuggets', 'mandioca', 'polenta', 'adicional', 'acompanhamento'],
        'burger' => ['lanche', 'burger', 'hamburg', 'x-', 'xis', 'hot dog', 'hotdog', 'cachorro', 'sanduiche', 'combo', 'bauru', 'misto', 'pao', 'bacon', 'frango', 'chicken'],
    ];
    private const ARQUIVO = ['pizza' => 'pizza', 'drink' => 'drink', 'cake' => 'cake', 'fries' => 'fries', 'burger' => 'burger'];

    public static function paraProduto(?string $nome, ?string $categoria = null): string
    {
        $texto = ' ' . self::semAcento(mb_strtolower(trim((string)$categoria . ' ' . (string)$nome))) . ' ';
        foreach (self::REGRAS as $tipo => $palavras) {
            foreach ($palavras as $p) {
                if (strpos($texto, $p) !== false) {
                    return 'assets/img/arte/' . self::ARQUIVO[$tipo] . '.svg';
                }
            }
        }
        return 'assets/img/arte/prato.svg';
    }

    private static function semAcento(string $t): string
    {
        return strtr($t, ['á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c']);
    }
}
