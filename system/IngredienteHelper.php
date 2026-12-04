<?php

namespace System;

class IngredienteHelper
{
    public static function garantirColuna($db): void
    {
        $db->query("ALTER TABLE ingredientes ADD COLUMN IF NOT EXISTS oferecer_adicional BOOLEAN");
    }

    /**
     * Valor explícito (marcado pelo dono) tem prioridade. Sem marcação (NULL), vale a regra automática:
     * ingrediente com preço de adicional, ou de um tipo que não seja "complemento" (itens de estoque).
     */
    public static function oferecidoComoAdicional(array $ingrediente): bool
    {
        $explicito = $ingrediente['oferecer_adicional'] ?? null;
        if ($explicito !== null && $explicito !== '') {
            return in_array($explicito, [true, 1, '1', 't', 'true', 'on'], true);
        }
        $preco = (float)($ingrediente['preco_adicional'] ?? 0);
        $tipo = strtolower((string)($ingrediente['tipo'] ?? ''));
        return $preco > 0 || $tipo !== 'complemento';
    }
}
