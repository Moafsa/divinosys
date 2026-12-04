<?php

namespace System\WhatsApp;

class DeliveryFeeHelper
{
    public static function getConfig($db, int $tenantId, int $filialId): array
    {
        $filial = $db->fetch(
            'SELECT taxa_delivery_fixa, usar_calculo_distancia FROM filiais WHERE id = ? AND tenant_id = ?',
            [$filialId, $tenantId]
        );

        $bairros = $db->fetchAll(
            'SELECT bairro, taxa FROM taxa_entrega_bairros
             WHERE tenant_id = ? AND filial_id = ? AND ativo = true
             ORDER BY bairro ASC',
            [$tenantId, $filialId]
        ) ?: [];

        return [
            'taxa_fixa' => (float) ($filial['taxa_delivery_fixa'] ?? 0),
            'usar_calculo_distancia' => !empty($filial['usar_calculo_distancia']),
            'bairros' => $bairros,
        ];
    }

    public static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text;

        return preg_replace('/[^a-z0-9\s]/', ' ', $text) ?? $text;
    }

    public static function matchBairro(string $endereco, array $bairros): ?array
    {
        $enderecoNorm = self::normalize($endereco);
        if ($enderecoNorm === '') {
            return null;
        }

        $best = null;
        $bestLen = 0;

        foreach ($bairros as $row) {
            $bairro = trim((string) ($row['bairro'] ?? ''));
            if ($bairro === '') {
                continue;
            }

            $bairroNorm = self::normalize($bairro);
            if ($bairroNorm === '') {
                continue;
            }

            if (str_contains($enderecoNorm, $bairroNorm) || str_contains($bairroNorm, $enderecoNorm)) {
                $len = strlen($bairroNorm);
                if ($len > $bestLen) {
                    $best = $row;
                    $bestLen = $len;
                }
            }
        }

        return $best;
    }

    public static function lookupBairro($db, int $tenantId, int $filialId, string $bairroOuEndereco): array
    {
        $config = self::getConfig($db, $tenantId, $filialId);
        $texto = trim($bairroOuEndereco);

        if ($texto === '') {
            return [
                'success' => false,
                'message' => 'Informe o bairro ou endereço para consultar a taxa.',
            ];
        }

        if (empty($config['bairros'])) {
            $taxa = (float) $config['taxa_fixa'];
            if ($taxa <= 0) {
                return [
                    'success' => false,
                    'needs_human' => true,
                    'message' => 'Taxa de entrega não configurada.',
                ];
            }

            return [
                'success' => true,
                'taxa' => round($taxa, 2),
                'bairro' => null,
                'message' => 'Taxa fixa de entrega: R$ ' . number_format($taxa, 2, ',', '.'),
            ];
        }

        $match = self::matchBairro($texto, $config['bairros']);
        if (!$match) {
            return [
                'success' => false,
                'needs_human' => true,
                'message' => 'Bairro não cadastrado. Bairros atendidos: ' . implode(', ', array_column($config['bairros'], 'bairro')),
                'bairros' => $config['bairros'],
            ];
        }

        $taxa = (float) ($match['taxa'] ?? 0);

        return [
            'success' => true,
            'taxa' => round($taxa, 2),
            'bairro' => $match['bairro'],
            'message' => 'Taxa para ' . $match['bairro'] . ': R$ ' . number_format($taxa, 2, ',', '.'),
        ];
    }

    public static function calculateFee($db, int $tenantId, int $filialId, string $endereco): array
    {
        $config = self::getConfig($db, $tenantId, $filialId);
        $endereco = trim($endereco);

        if ($endereco === '') {
            return [
                'success' => false,
                'message' => 'Endereço de entrega é obrigatório para delivery.',
            ];
        }

        if (empty($config['bairros'])) {
            $taxa = (float) $config['taxa_fixa'];
            if ($taxa <= 0) {
                return [
                    'success' => false,
                    'needs_human' => true,
                    'message' => 'Taxa de entrega não configurada para este estabelecimento.',
                ];
            }

            return [
                'success' => true,
                'taxa' => round($taxa, 2),
                'bairro' => null,
                'taxa_fixa' => $taxa,
                'bairros' => [],
            ];
        }

        $match = self::matchBairro($endereco, $config['bairros']);
        if (!$match) {
            return [
                'success' => false,
                'needs_human' => true,
                'message' => 'Não encontrei o bairro no endereço. Informe rua, número e bairro. Bairros atendidos: ' .
                    implode(', ', array_column($config['bairros'], 'bairro')),
                'bairros' => $config['bairros'],
            ];
        }

        $taxa = (float) ($match['taxa'] ?? 0);
        if ($taxa <= 0) {
            return [
                'success' => false,
                'needs_human' => true,
                'message' => 'Taxa de entrega não cadastrada para o bairro ' . $match['bairro'] . '.',
                'bairro' => $match['bairro'],
            ];
        }

        return [
            'success' => true,
            'taxa' => round($taxa, 2),
            'bairro' => $match['bairro'],
            'taxa_fixa' => (float) $config['taxa_fixa'],
            'bairros' => $config['bairros'],
        ];
    }

    public static function bairrosTexto($db, int $tenantId, int $filialId): string
    {
        $config = self::getConfig($db, $tenantId, $filialId);
        if (empty($config['bairros'])) {
            return 'Taxa fixa de entrega: R$ ' . number_format($config['taxa_fixa'], 2, ',', '.');
        }

        $lines = [];
        foreach ($config['bairros'] as $b) {
            $lines[] = $b['bairro'] . ' — R$ ' . number_format((float) $b['taxa'], 2, ',', '.');
        }

        return "Taxas por bairro:\n" . implode("\n", $lines);
    }
}
