<?php

namespace System;

/**
 * Cliente central de IA (chat completions, formato OpenAI).
 *
 * - Se o superadmin cadastrou a chave da OpenRouter: usa a lista de modelos configurada
 *   (principal + até 2 de reserva), passando para o próximo se um falhar.
 * - Senão, se existir OPENAI_API_KEY no servidor: comportamento antigo (OpenAI direto).
 * - Sem nenhuma das duas: lança "OpenAI API key not configured".
 *
 * Os erros usam o texto "IA API Error (HTTP nnn)", que mensagemChaveIA() sabe traduzir.
 */
class LLMClient
{
    const OPENROUTER_URL = 'https://openrouter.ai/api/v1';

    /** Endereço da OpenRouter (OPENROUTER_BASE_URL permite passar por um proxy/gateway). */
    public static function baseUrl(): string { return rtrim(getenv('OPENROUTER_BASE_URL') ?: self::OPENROUTER_URL, '/'); }
    const OPENAI_URL = 'https://api.openai.com/v1/chat/completions';
    const MODELO_REGEX = '/^[a-z0-9][a-z0-9._\-]*\/[a-z0-9][a-z0-9._:\-]*$/i';

    /** O modelo serve para chat? (":batch" é só processamento em lote e a OpenRouter o rejeita no chat) */
    public static function modeloUsavel(string $id): bool
    {
        return (bool) preg_match(self::MODELO_REGEX, $id) && !preg_match('/:batch$/i', $id);
    }

    /** @var array|null cache da configuração dentro da requisição */
    private static $cfg = null;

    private static function chaveDe(?string $blob): ?string
    {
        if (!$blob) return null;
        require_once __DIR__ . '/../mvc/model/GolPayClient.php';
        try { return \GolPayClient::decrypt($blob); } catch (\Throwable $e) { return null; }
    }

    /** Configuração da plataforma (chave decifrada só em memória). */
    public static function config(bool $recarregar = false): array
    {
        if (self::$cfg !== null && !$recarregar) return self::$cfg;
        $row = null;
        try { $row = Database::getInstance()->fetch("SELECT * FROM ia_config WHERE id = 1"); } catch (\Throwable $e) { /* tabela ainda não existe */ }
        $modelos = [];
        foreach (['modelo_principal', 'modelo_fallback1', 'modelo_fallback2'] as $c) {
            $m = trim((string) ($row[$c] ?? ''));
            if ($m !== '' && self::modeloUsavel($m) && !in_array($m, $modelos, true)) $modelos[] = $m;
        }
        return self::$cfg = [
            'chave' => self::chaveDe($row['api_key_enc'] ?? null),
            'tem_chave' => !empty($row['api_key_enc']),
            'modelos' => $modelos,
            'atualizado_em' => $row['atualizado_em'] ?? null,
        ];
    }

    public static function limparCache(): void { self::$cfg = null; }

    /** Há como falar com uma IA? (OpenRouter configurada ou chave OpenAI no servidor) */
    public static function disponivel(): bool
    {
        $c = self::config();
        if ($c['chave'] && $c['modelos']) return true;
        return (bool) (getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? ''));
    }

    /**
     * Chamada de chat completions. Devolve o JSON decodificado no formato da OpenAI.
     * @param array $data   corpo OpenAI (messages, tools, temperature...); 'model' é ignorado na OpenRouter
     * @param array $opcoes timeout (s), tenant_id, chave_openai (legado)
     */
    public static function chat(array $data, array $opcoes = []): array
    {
        $timeout = (int) ($opcoes['timeout'] ?? 60);
        $cfg = self::config();

        if ($cfg['chave'] && $cfg['modelos']) {
            return self::viaOpenRouter($cfg, $data, $timeout, $opcoes['tenant_id'] ?? null);
        }

        $chaveOpenAI = ($opcoes['chave_openai'] ?? '') ?: (getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? ''));
        if (!$chaveOpenAI) throw new \Exception('OpenAI API key not configured');
        [$http, $resp, $erro] = self::post(self::OPENAI_URL, $chaveOpenAI, $data, $timeout);
        if ($erro) throw new \Exception('CURL Error: ' . $erro);
        if ($http !== 200) throw new \Exception('IA API Error (HTTP ' . $http . '): ' . $resp);
        $j = json_decode($resp, true);
        if (!is_array($j)) throw new \Exception('Resposta inválida da IA');
        return $j;
    }

    private static function viaOpenRouter(array $cfg, array $data, int $timeout, $tenantId): array
    {
        $ultimo = null;
        foreach ($cfg['modelos'] as $modelo) {
            $corpo = $data;
            $corpo['model'] = $modelo;
            $corpo['usage'] = ['include' => true];
            [$http, $resp, $erro] = self::post(self::baseUrl() . '/chat/completions', $cfg['chave'], $corpo, $timeout);

            if (!$erro && $http === 200) {
                $j = json_decode($resp, true);
                // A OpenRouter pode devolver 200 com {"error":...} quando o provedor falha no meio.
                if (is_array($j) && empty($j['error']) && !empty($j['choices'])) {
                    self::registrarUso($tenantId, $j['model'] ?? $modelo, $j['usage'] ?? []);
                    return $j;
                }
                $ultimo = 'IA API Error (HTTP 502): ' . mb_substr((string) $resp, 0, 300);
                error_log("LLMClient: modelo $modelo respondeu sem resultado, tentando o próximo");
                continue;
            }
            if ($erro) { $ultimo = 'CURL Error: ' . $erro; error_log("LLMClient: $modelo: $erro"); continue; }

            // 401/402/403: problema da chave ou dos créditos, vale para qualquer modelo: não adianta tentar o reserva.
            if (in_array($http, [401, 402, 403], true)) throw new \Exception('IA API Error (HTTP ' . $http . '): ' . $resp);

            $ultimo = 'IA API Error (HTTP ' . $http . '): ' . mb_substr((string) $resp, 0, 300);
            error_log("LLMClient: modelo $modelo falhou (HTTP $http), tentando o próximo");
        }
        throw new \Exception($ultimo ?? 'Nenhum modelo de IA configurado');
    }

    /** @return array [httpCode, corpo, erroCurl] */
    private static function post(string $url, string $chave, array $corpo, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($corpo),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $chave,
                'X-Title: Divino Delivery',
            ],
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erro = curl_error($ch);
        curl_close($ch);
        return [$http, (string) $resp, $erro];
    }

    private static function registrarUso($tenantId, string $modelo, array $usage): void
    {
        try {
            if ($tenantId === null) {
                $s = Session::getInstance();
                $tenantId = $s->isLoggedIn() ? $s->getTenantId() : null;
            }
            Database::getInstance()->query(
                "INSERT INTO ia_uso (tenant_id, modelo, tokens_entrada, tokens_saida, custo_usd) VALUES (?, ?, ?, ?, ?)",
                [$tenantId ? (int) $tenantId : null, mb_substr($modelo, 0, 120), (int) ($usage['prompt_tokens'] ?? 0), (int) ($usage['completion_tokens'] ?? 0), isset($usage['cost']) ? (float) $usage['cost'] : null]
            );
        } catch (\Throwable $e) { /* o registro de uso nunca derruba a resposta */ }
    }


    /**
     * Modelos da OpenRouter que servem para o sistema (aceitam function calling), do mais barato ao mais caro.
     * Preços em US$ por 1 milhão de tokens. Vem da lista pública da OpenRouter, com cache de 6 horas.
     */
    public static function catalogo(): array
    {
        $arq = sys_get_temp_dir() . '/divinosys_openrouter_models.json';
        $json = (is_file($arq) && time() - filemtime($arq) < 6 * 3600) ? file_get_contents($arq) : null;
        if (!$json) {
            $ch = curl_init(self::baseUrl() . '/models');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => true]);
            $json = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($http === 200 && $json) @file_put_contents($arq, $json);
            elseif (is_file($arq)) $json = file_get_contents($arq); // lista antiga é melhor que nada
            else throw new \Exception('Não foi possível carregar a lista de modelos da OpenRouter');
        }
        $lista = json_decode($json, true)['data'] ?? [];
        $out = [];
        foreach ($lista as $m) {
            $id = (string) ($m['id'] ?? '');
            // ":free" tem limite baixo demais para produção; ":batch" é só processamento em lote (não aceita chat).
            if ($id === '' || !preg_match(self::MODELO_REGEX, $id) || preg_match('/:(free|batch)$/', $id)) continue;
            if (!empty($m['expiration_date']) && strtotime((string) $m['expiration_date']) < time()) continue;
            if (!in_array('tools', $m['supported_parameters'] ?? [], true)) continue;
            $arq_ = $m['architecture'] ?? [];
            if (!in_array('text', $arq_['output_modalities'] ?? ['text'], true)) continue;
            $pe = (float) ($m['pricing']['prompt'] ?? -1); $ps = (float) ($m['pricing']['completion'] ?? -1);
            if ($pe < 0 || $ps < 0) continue; // roteadores automáticos (preço variável)
            $out[] = [
                'id' => $id,
                'nome' => (string) ($m['name'] ?? $id),
                'entrada' => round($pe * 1000000, 4),
                'saida' => round($ps * 1000000, 4),
                'contexto' => (int) ($m['context_length'] ?? 0),
                'visao' => in_array('image', $arq_['input_modalities'] ?? [], true),
            ];
        }
        usort($out, fn($a, $b) => ($a['entrada'] + $a['saida']) <=> ($b['entrada'] + $b['saida']));
        return $out;
    }

    /**
     * Mensagem amigável para falhas que o cliente (estabelecimento) não resolve sozinho; null para os demais erros.
     */
    public static function mensagemAmigavel(string $erro): ?string
    {
        if (preg_match('/IA API Error \(HTTP 402\)/i', $erro)) {
            return 'A IA está indisponível no momento. Avise o suporte da plataforma.';
        }
        if (preg_match('/API key not configured|invalid_api_key|Incorrect API key|IA API Error \(HTTP 40[13]\)|OpenAI API Error \(HTTP 401\)/i', $erro)) {
            return 'A IA ainda não está ativa na plataforma (falta uma chave de API válida). Avise o suporte.';
        }
        return null;
    }
}
