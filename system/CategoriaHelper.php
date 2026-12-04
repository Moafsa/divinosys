<?php

namespace System;

class CategoriaHelper
{
    public static function garantirColunaOrdem($db): void
    {
        $existe = $db->fetch(
            "SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'categorias' AND column_name = 'ordem'"
        );
        if (!$existe) {
            $db->query("ALTER TABLE categorias ADD COLUMN IF NOT EXISTS ordem INTEGER");
        }
    }

    public static function garantirColunaOpcionais($db): void
    {
        $existe = $db->fetch(
            "SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'categorias' AND column_name = 'opcionais'"
        );
        if (!$existe) {
            $db->query("ALTER TABLE categorias ADD COLUMN IF NOT EXISTS opcionais JSONB");
        }
    }

    /**
     * Opcionais da categoria: NULL = automático (regra geral), [] = nenhum, [ids] = só estes.
     * @return array{modo: string, ids: int[]}
     */
    public static function lerOpcionais($valor): array
    {
        if ($valor === null || $valor === '') {
            return ['modo' => 'auto', 'ids' => []];
        }
        $lista = is_array($valor) ? $valor : json_decode((string)$valor, true);
        if (!is_array($lista)) {
            return ['modo' => 'auto', 'ids' => []];
        }
        $ids = array_values(array_unique(array_map('intval', $lista)));
        return $ids ? ['modo' => 'escolher', 'ids' => $ids] : ['modo' => 'nenhum', 'ids' => []];
    }

    /** Como lerOpcionais, mas categorias de bebida sem configuração vêm sem opcionais (ninguém quer bacon no refrigerante). */
    public static function opcionaisEfetivos($valor, $nomeCategoria): array
    {
        $cfg = self::lerOpcionais($valor);
        $cfg['padrao_bebida'] = false;
        if ($cfg['modo'] === 'auto' && preg_match('/bebida|refri|suco|cerveja|agua|água|drink/iu', (string)$nomeCategoria)) {
            $cfg['modo'] = 'nenhum';
            $cfg['padrao_bebida'] = true;
        }
        return $cfg;
    }

    /** Mapa nome => posição definida pelo dono (categorias da filial e as compartilhadas). Vazio se ninguém ordenou. */
    public static function ordensDoCardapio($db, $tenantId, $filialId): array
    {
        try {
            $linhas = $db->fetchAll(
                "SELECT nome, MIN(ordem) AS ordem FROM categorias
                 WHERE tenant_id = ? AND (filial_id = ? OR filial_id IS NULL) AND ordem IS NOT NULL
                 GROUP BY nome",
                [$tenantId, $filialId]
            );
        } catch (\Exception $e) {
            return [];
        }
        $mapa = [];
        foreach ($linhas as $l) {
            $mapa[$l['nome']] = (int)$l['ordem'];
        }
        return $mapa;
    }

    /** Ordena nomes: primeiro os com posição definida, depois os demais em ordem Z–A (comportamento anterior). */
    public static function ordenarNomes(array $nomes, array $ordens): array
    {
        usort($nomes, function ($a, $b) use ($ordens) {
            $oa = $ordens[$a] ?? null;
            $ob = $ordens[$b] ?? null;
            if ($oa !== null && $ob !== null) {
                return $oa <=> $ob;
            }
            if ($oa !== null) {
                return -1;
            }
            if ($ob !== null) {
                return 1;
            }
            return strcmp($b, $a);
        });
        return $nomes;
    }
}
