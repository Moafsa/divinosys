<?php

namespace System\WhatsApp;

use System\Database;

require_once __DIR__ . '/AiPromptBuilder.php';

/**
 * WhatsApp Oficial (Meta Cloud API) via ConextBot.
 *
 * A instância guarda a API Key do ConextBot (cxk_...). O envio usa a API pública:
 *   POST {base}/messages   Authorization: Bearer cxk_...
 *   { "to": "5511999887766", "type": "text", "text": { "body": "Olá!" } }
 *
 * Regra da Meta: texto livre só dentro da janela de 24h depois da última mensagem do cliente. Para falar primeiro
 * (cobrança, aviso de pedido...) é preciso um template aprovado. Se a instância tem um "template padrão" (com UMA variável
 * {{1}} no corpo), o sistema usa o template quando o texto livre é recusado.
 */
class ConextBotManager
{
    public const BASE_URL_PADRAO = 'https://app.conext.click/api/v1';
    public const IDIOMA_PADRAO = 'pt_BR';

    private Database $db;
    private static bool $colunasOk = false;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->garantirColunas();
    }

    /** Colunas novas em whatsapp_instances (idempotente; as instâncias antigas continuam WuzAPI). */
    private function garantirColunas(): void
    {
        if (self::$colunasOk) {
            return;
        }
        try {
            $this->db->query("ALTER TABLE whatsapp_instances ADD COLUMN IF NOT EXISTS provider VARCHAR(20) NOT NULL DEFAULT 'wuzapi'");
            $this->db->query("ALTER TABLE whatsapp_instances ADD COLUMN IF NOT EXISTS conextbot_api_key TEXT DEFAULT NULL");
            $this->db->query("ALTER TABLE whatsapp_instances ADD COLUMN IF NOT EXISTS conextbot_config JSONB DEFAULT NULL");
        } catch (\Throwable $e) {
            error_log('ConextBotManager::garantirColunas - ' . $e->getMessage());
        }
        self::$colunasOk = true;
    }

    /** true se a instância usa o ConextBot (usado pelo WuzAPIManager para encaminhar os envios). */
    public static function instanciaUsaConextBot($instanceId): bool
    {
        try {
            $db = Database::getInstance();
            $linha = $db->query("SELECT provider FROM whatsapp_instances WHERE id = ?", [$instanceId])->fetch();
            return $linha && ($linha['provider'] ?? 'wuzapi') === 'conextbot';
        } catch (\Throwable $e) {
            return false; // coluna ainda não existe => WuzAPI
        }
    }

    protected function buscarInstancia($instanceId): ?array
    {
        $linha = $this->db->query("SELECT * FROM whatsapp_instances WHERE id = ?", [$instanceId])->fetch();
        return $linha ?: null;
    }

    private function config(array $instancia): array
    {
        $cfg = $instancia['conextbot_config'] ?? null;
        if (is_string($cfg)) {
            $cfg = json_decode($cfg, true);
        }
        $cfg = is_array($cfg) ? $cfg : [];
        $base = rtrim(trim((string)($cfg['base_url'] ?? '')), '/');
        return [
            'base_url' => $base !== '' ? $base : self::BASE_URL_PADRAO,
            'template_padrao' => trim((string)($cfg['template_padrao'] ?? '')),
            'idioma' => trim((string)($cfg['idioma'] ?? '')) ?: self::IDIOMA_PADRAO,
        ];
    }

    /** A chave viaja no cabeçalho e o servidor faz a chamada: só https e só domínios do ConextBot (evita apontar para rede interna). */
    protected function hostPermitido(string $host): bool
    {
        $host = strtolower($host);
        return $host === 'conext.click' || str_ends_with($host, '.conext.click');
    }

    private function normalizarBaseUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '') {
            return self::BASE_URL_PADRAO;
        }
        $partes = parse_url($url);
        $ok = $partes && ($partes['scheme'] ?? '') === 'https' && !empty($partes['host']) && !isset($partes['user'], $partes['pass'], $partes['query'], $partes['fragment'])
            && $this->hostPermitido($partes['host']) && preg_match('#^[A-Za-z0-9._~/-]*$#', $partes['path'] ?? '');
        if (!$ok) {
            throw new \Exception('A URL da API deve ser https do ConextBot (ex.: ' . self::BASE_URL_PADRAO . ').');
        }
        return $url;
    }

    private function validarChave(string $chave): string
    {
        $chave = trim($chave);
        if (!preg_match('~^cxk_[A-Za-z0-9_.-]{8,}$~', $chave)) {
            throw new \Exception('A chave da API deve começar com "cxk_". Gere uma em app.conext.click > API e templates (clique no número > aba API Keys > Nova Key).');
        }
        return $chave;
    }

    /** E.164 sem "+": 55 + DDD + número. */
    public function formatarTelefone(string $telefone): string
    {
        $n = preg_replace('/\D/', '', $telefone);
        $n = ltrim($n, '0');
        if (strlen($n) === 10 || strlen($n) === 11) {
            $n = '55' . $n; // sem código do país: assume Brasil
        }
        return $n;
    }

    // ------------------------------------------------------------------ cadastro

    public function criarInstancia(string $nome, string $telefone, int $tenantId, ?int $filialId, string $apiKey, string $baseUrl = '', string $templatePadrao = '', string $idioma = '', array $ai = []): array
    {
        $nome = trim($nome);
        if ($nome === '' || trim($telefone) === '') {
            throw new \Exception('Nome e número são obrigatórios');
        }
        $apiKey = $this->validarChave($apiKey);
        $baseUrl = $this->normalizarBaseUrl($baseUrl);
        $telefone = $this->formatarTelefone($telefone);

        $existe = $this->db->query("SELECT id FROM whatsapp_instances WHERE instance_name = ?", [$nome])->fetch();
        if ($existe) {
            throw new \Exception('Já existe uma instância com esse nome. Escolha outro nome.');
        }

        $config = [
            'base_url' => $baseUrl,
            'template_padrao' => trim($templatePadrao),
            'idioma' => trim($idioma) ?: self::IDIOMA_PADRAO,
        ];

        $aiConfig = \System\WhatsApp\AiPromptBuilder::normalizeConfig([
            'assistant_name' => trim((string)($ai['ai_assistant_name'] ?? '')),
            'business_name' => trim((string)($ai['ai_business_name'] ?? '')),
            'tone' => (string)($ai['ai_tone'] ?? 'amigavel'),
            'custom_instructions' => trim((string)($ai['ai_custom_instructions'] ?? '')),
            'ignore_stock' => filter_var($ai['ai_ignore_stock'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ], null);

        $this->db->query(
            "INSERT INTO whatsapp_instances (tenant_id, filial_id, instance_name, phone_number, status, provider, conextbot_api_key, conextbot_config, ai_config, ativo)
             VALUES (?, ?, ?, ?, 'disconnected', 'conextbot', ?, ?::jsonb, ?::jsonb, true)",
            [$tenantId, $filialId, $nome, '+' . $telefone, $apiKey, json_encode($config), json_encode($aiConfig)]
        );
        $id = (int)$this->db->lastInsertId();

        return ['success' => true, 'message' => 'Instância criada. Use "Testar" para confirmar que a chave funciona.', 'instance_id' => $id];
    }

    public function salvarConfig(int $instanceId, int $tenantId, string $apiKey, string $baseUrl, string $templatePadrao, string $idioma): array
    {
        $inst = $this->buscarInstancia($instanceId);
        if (!$inst || (int)$inst['tenant_id'] !== $tenantId || ($inst['provider'] ?? '') !== 'conextbot') {
            throw new \Exception('Instância não encontrada');
        }
        $cfg = $this->config($inst);
        $cfg['base_url'] = $this->normalizarBaseUrl($baseUrl);
        $cfg['template_padrao'] = trim($templatePadrao);
        $cfg['idioma'] = trim($idioma) ?: self::IDIOMA_PADRAO;

        if (trim($apiKey) !== '') {
            $apiKey = $this->validarChave($apiKey);
            $this->db->query("UPDATE whatsapp_instances SET conextbot_api_key = ?, conextbot_config = ?::jsonb, status = 'disconnected', updated_at = NOW() WHERE id = ?", [$apiKey, json_encode($cfg), $instanceId]);
        } else {
            $this->db->query("UPDATE whatsapp_instances SET conextbot_config = ?::jsonb, updated_at = NOW() WHERE id = ?", [json_encode($cfg), $instanceId]);
        }
        return ['success' => true, 'message' => 'Configuração salva.'];
    }

    /** Dados para a tela (nunca devolve a chave inteira). */
    public function dadosParaTela(array $instancia): array
    {
        $cfg = $this->config($instancia);
        $chave = (string)($instancia['conextbot_api_key'] ?? '');
        return [
            'base_url' => $cfg['base_url'],
            'template_padrao' => $cfg['template_padrao'],
            'idioma' => $cfg['idioma'],
            'chave_final' => $chave !== '' ? 'cxk_…' . substr($chave, -4) : '',
        ];
    }

    // ------------------------------------------------------------------ chamadas HTTP

    /** @return array{http:int, json:?array, erro:?string} */
    private function chamar(string $metodo, string $url, string $chave, ?array $corpo = null): array
    {
        $host = (string)parse_url($url, PHP_URL_HOST);
        if (!$this->hostPermitido($host)) {
            return ['http' => 0, 'json' => null, 'erro' => 'endereço da API não permitido (' . $host . ')'];
        }
        $ch = curl_init($url);
        $cab = ['Authorization: Bearer ' . $chave, 'Accept: application/json'];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if ($corpo !== null) {
            $cab[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($corpo, JSON_UNESCAPED_UNICODE);
        }
        $opts[CURLOPT_HTTPHEADER] = $cab;
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erro = $resp === false ? curl_error($ch) : null;
        curl_close($ch);
        $json = is_string($resp) ? json_decode($resp, true) : null;
        return ['http' => $http, 'json' => is_array($json) ? $json : null, 'erro' => $erro];
    }

    /** Código e texto do erro da Meta (o ConextBot repassa em "details"; também aceita os formatos mais simples). */
    private function detalheDoErro(array $r): array
    {
        $j = $r['json'] ?? [];
        $det = $j['details'] ?? $j['error'] ?? $j['message'] ?? null;
        $codigo = null;
        $texto = null;
        if (is_array($det)) {
            $e = $det['error'] ?? $det;
            $codigo = isset($e['code']) ? (int)$e['code'] : (isset($e['error_subcode']) ? (int)$e['error_subcode'] : null);
            $texto = $e['error_user_msg'] ?? $e['message'] ?? $e['error_data']['details'] ?? null;
            if ($texto === null) {
                $texto = json_encode($det, JSON_UNESCAPED_UNICODE);
            }
        } elseif (is_string($det)) {
            $texto = $det;
        }
        if ($texto === null && isset($j['message']) && is_string($j['message'])) {
            $texto = $j['message'];
        }
        return [$codigo, $texto];
    }

    private function mensagemDeErro(array $r): string
    {
        if ($r['erro']) {
            return 'Sem conexão com o ConextBot: ' . $r['erro'];
        }
        if ($r['http'] === 401 || $r['http'] === 403) {
            return 'Chave da API recusada pelo ConextBot (HTTP ' . $r['http'] . '): chave inválida ou desativada. Gere outra em app.conext.click > API e templates (aba API Keys do número).';
        }
        [$codigo, $texto] = $this->detalheDoErro($r);
        if ($codigo === 131042) {
            return 'A Meta bloqueou o envio: há uma pendência de pagamento na conta do WhatsApp Business. Regularize a forma de pagamento na Meta e o envio volta (erro 131042).';
        }
        if ($codigo === 131047) {
            return 'Fora da janela de 24h: o cliente não falou com você nas últimas 24 horas, então a Meta só aceita um template aprovado (erro 131047).';
        }
        if ($r['http'] === 400 && $codigo === null && $texto && preg_match('/conectad|connected|whatsapp/i', $texto)) {
            return 'Este número não está com o WhatsApp conectado no ConextBot. Conecte-o em app.conext.click > Números. (' . $texto . ')';
        }
        return 'ConextBot respondeu HTTP ' . $r['http'] . ($codigo ? ' (erro Meta ' . $codigo . ')' : '') . ($texto ? ': ' . $texto : '');
    }

    /** O texto livre foi recusado só por causa da janela de 24h? (então vale tentar o template) */
    private function foraDaJanela(array $r): bool
    {
        [$codigo, $texto] = $this->detalheDoErro($r);
        return $codigo === 131047 || ($texto && preg_match('/24\s*h|24 hour|re-?engage|janela|window/i', $texto));
    }

    // ------------------------------------------------------------------ envio

    public function enviarTexto($instanceId, string $telefone, string $mensagem): array
    {
        $inst = $this->buscarInstancia($instanceId);
        if (!$inst || ($inst['provider'] ?? '') !== 'conextbot' || empty($inst['conextbot_api_key'])) {
            return ['success' => false, 'message' => 'Instância ConextBot sem chave da API configurada'];
        }
        $cfg = $this->config($inst);
        $chave = (string)$inst['conextbot_api_key'];
        $para = $this->formatarTelefone($telefone);

        $r = $this->chamar('POST', $cfg['base_url'] . '/messages', $chave, [
            'to' => $para,
            'type' => 'text',
            'text' => ['body' => $mensagem],
        ]);
        if ($r['http'] >= 200 && $r['http'] < 300) {
            $this->marcarStatus($instanceId, 'connected');
            return ['success' => true, 'message' => 'Mensagem enviada com sucesso', 'message_id' => $this->extrairId($r['json']), 'formatted_phone' => $para, 'via' => 'texto'];
        }
        if ($r['http'] === 401 || $r['http'] === 403) {
            $this->marcarStatus($instanceId, 'disconnected');
            return ['success' => false, 'message' => $this->mensagemDeErro($r)];
        }

        // texto livre recusado por estar fora da janela de 24h: tenta o template padrão, se houver
        if ($cfg['template_padrao'] !== '' && !$r['erro'] && $this->foraDaJanela($r)) {
            $t = $this->enviarTemplate($instanceId, $para, $cfg['template_padrao'], [$mensagem], $cfg['idioma']);
            if ($t['success']) {
                $t['via'] = 'template';
            }
            return $t;
        }
        $dica = ($cfg['template_padrao'] === '' && $this->foraDaJanela($r)) ? ' Para falar primeiro com o cliente, use o botão "Template padrão" da instância.' : '';
        return ['success' => false, 'message' => $this->mensagemDeErro($r) . $dica];
    }

    /** Template aprovado na Meta. $variaveis preenchem {{1}}, {{2}}... do corpo, em ordem. */
    public function enviarTemplate($instanceId, string $telefone, string $nomeTemplate, array $variaveis = [], string $idioma = ''): array
    {
        $inst = $this->buscarInstancia($instanceId);
        if (!$inst || ($inst['provider'] ?? '') !== 'conextbot' || empty($inst['conextbot_api_key'])) {
            return ['success' => false, 'message' => 'Instância ConextBot sem chave da API configurada'];
        }
        $cfg = $this->config($inst);
        $template = ['name' => $nomeTemplate, 'language' => ['code' => $idioma !== '' ? $idioma : $cfg['idioma']]];
        if ($variaveis) {
            $parametros = [];
            foreach ($variaveis as $v) {
                // a Meta não aceita quebra de linha / 4+ espaços seguidos dentro de variável de template
                $texto = trim(preg_replace('/\s*[\r\n\t]+\s*/', ' | ', (string)$v));
                $texto = preg_replace('/ {4,}/', '   ', $texto);
                $parametros[] = ['type' => 'text', 'text' => mb_substr($texto, 0, 1024)];
            }
            $template['components'] = [['type' => 'body', 'parameters' => $parametros]];
        }
        $para = $this->formatarTelefone($telefone);
        $r = $this->chamar('POST', $cfg['base_url'] . '/messages', (string)$inst['conextbot_api_key'], [
            'to' => $para,
            'type' => 'template',
            'template' => $template,
        ]);
        if ($r['http'] >= 200 && $r['http'] < 300) {
            $this->marcarStatus($instanceId, 'connected');
            return ['success' => true, 'message' => 'Template enviado com sucesso', 'message_id' => $this->extrairId($r['json']), 'formatted_phone' => $para];
        }
        return ['success' => false, 'message' => $this->mensagemDeErro($r)];
    }

    /** Mídia por link (imagem/documento/áudio/vídeo), mesmo formato da Cloud API. */
    public function enviarArquivo($instanceId, string $telefone, string $url, string $nomeArquivo, string $legenda = ''): array
    {
        $inst = $this->buscarInstancia($instanceId);
        if (!$inst || ($inst['provider'] ?? '') !== 'conextbot' || empty($inst['conextbot_api_key'])) {
            return ['success' => false, 'message' => 'Instância ConextBot sem chave da API configurada'];
        }
        $cfg = $this->config($inst);
        $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: $nomeArquivo, PATHINFO_EXTENSION));
        $tipo = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) ? 'image'
            : (in_array($ext, ['mp4', '3gp'], true) ? 'video'
            : (in_array($ext, ['mp3', 'ogg', 'aac', 'amr', 'm4a'], true) ? 'audio' : 'document'));
        $midia = ['link' => $url];
        if ($legenda !== '' && $tipo !== 'audio') {
            $midia['caption'] = $legenda;
        }
        if ($tipo === 'document') {
            $midia['filename'] = $nomeArquivo;
        }
        $para = $this->formatarTelefone($telefone);
        $r = $this->chamar('POST', $cfg['base_url'] . '/messages', (string)$inst['conextbot_api_key'], ['to' => $para, 'type' => $tipo, $tipo => $midia]);
        if ($r['http'] >= 200 && $r['http'] < 300) {
            return ['success' => true, 'message' => 'Arquivo enviado com sucesso', 'message_id' => $this->extrairId($r['json']), 'formatted_phone' => $para];
        }
        return ['success' => false, 'message' => $this->mensagemDeErro($r)];
    }

    // ------------------------------------------------------------------ status

    /** Lista os templates do número (GET /api/v1/templates). @return array{ok:bool, http:int, lista:array, r:array} */
    private function listarTemplates(array $inst): array
    {
        $cfg = $this->config($inst);
        $r = $this->chamar('GET', $cfg['base_url'] . '/templates', (string)$inst['conextbot_api_key']);
        $lista = [];
        if ($r['http'] >= 200 && $r['http'] < 300 && is_array($r['json'])) {
            $lista = $r['json']['templates'] ?? $r['json']['data'] ?? (array_is_list($r['json']) ? $r['json'] : []);
        }
        return ['ok' => $r['http'] >= 200 && $r['http'] < 300, 'http' => $r['http'], 'lista' => is_array($lista) ? $lista : [], 'r' => $r];
    }

    /**
     * "Testar chave": consulta (só leitura) os templates do número. Não envia nenhuma mensagem.
     * Confirma que a chave vale, mostra quantos templates estão aprovados e a situação do template padrão.
     */
    public function verificar($instanceId): array
    {
        $inst = $this->buscarInstancia($instanceId);
        if (!$inst || ($inst['provider'] ?? '') !== 'conextbot') {
            return ['success' => false, 'message' => 'Instância não encontrada'];
        }
        if (empty($inst['conextbot_api_key'])) {
            return ['success' => false, 'message' => 'Sem chave da API. Clique em Configurar e cole a chave cxk_...'];
        }
        $cfg = $this->config($inst);
        $t = $this->listarTemplates($inst);

        if ($t['ok']) {
            $this->marcarStatus($instanceId, 'connected');
            $total = count($t['lista']);
            $aprovados = count(array_filter($t['lista'], fn($x) => strtoupper((string)($x['status'] ?? '')) === 'APPROVED'));
            $msg = 'Chave válida. ' . $total . ' template(s), ' . $aprovados . ' aprovado(s).';
            if ($cfg['template_padrao'] !== '') {
                $achado = null;
                foreach ($t['lista'] as $x) {
                    if (($x['name'] ?? '') === $cfg['template_padrao']) {
                        $achado = $x;
                        break;
                    }
                }
                $nomes = ['APPROVED' => 'aprovado', 'PENDING' => 'em análise na Meta', 'REJECTED' => 'REJEITADO pela Meta', 'PAUSED' => 'pausado pela Meta'];
                if (!$achado) {
                    $msg .= ' Atenção: o template padrão "' . $cfg['template_padrao'] . '" não existe nesse número. Use o botão "Template padrão" para criá-lo.';
                } else {
                    $st = strtoupper((string)($achado['status'] ?? ''));
                    $msg .= ' Template padrão "' . $cfg['template_padrao'] . '": ' . ($nomes[$st] ?? strtolower($st)) . '.';
                }
            } else {
                $msg .= ' Ainda não há template padrão: sem ele só dá para falar com quem escreveu nas últimas 24h.';
            }
            return ['success' => true, 'status' => 'connected', 'message' => $msg];
        }
        if ($t['http'] === 401 || $t['http'] === 403) {
            $this->marcarStatus($instanceId, 'disconnected');
            return ['success' => false, 'status' => 'disconnected', 'message' => $this->mensagemDeErro($t['r'])];
        }
        return ['success' => false, 'message' => $this->mensagemDeErro($t['r'])];
    }

    /**
     * Cria o template padrão do Divino no número (POST /api/v1/templates) e o envia para aprovação da Meta.
     * Corpo com UMA variável {{1}} entre dois trechos de texto (a Meta não aceita corpo que comece ou termine na variável).
     */
    public function criarTemplatePadrao(int $instanceId, int $tenantId, string $nome = 'aviso_geral'): array
    {
        $inst = $this->buscarInstancia($instanceId);
        if (!$inst || (int)$inst['tenant_id'] !== $tenantId || ($inst['provider'] ?? '') !== 'conextbot') {
            throw new \Exception('Instância não encontrada');
        }
        if (empty($inst['conextbot_api_key'])) {
            throw new \Exception('Sem chave da API. Clique em Configurar e cole a chave cxk_...');
        }
        $nome = trim($nome) !== '' ? trim($nome) : 'aviso_geral';
        if (!preg_match('/^[a-z0-9_]{1,512}$/', $nome)) {
            throw new \Exception('O nome do template só pode ter letras minúsculas, números e _ (ex.: aviso_geral).');
        }
        $cfg = $this->config($inst);

        // já existe? então não cria de novo, só informa a situação
        $t = $this->listarTemplates($inst);
        if (!$t['ok']) {
            return ['success' => false, 'message' => $this->mensagemDeErro($t['r'])];
        }
        foreach ($t['lista'] as $x) {
            if (($x['name'] ?? '') === $nome) {
                $this->guardarTemplatePadrao($instanceId, $inst, $nome);
                $st = strtoupper((string)($x['status'] ?? ''));
                $situacao = ['APPROVED' => 'aprovado', 'PENDING' => 'em análise na Meta', 'REJECTED' => 'rejeitado pela Meta', 'PAUSED' => 'pausado pela Meta'][$st] ?? 'situação desconhecida';
                return ['success' => true, 'criado' => false, 'status' => $st,
                    'message' => 'O template "' . $nome . '" já existe nesse número (' . $situacao . '). Ele foi definido como template padrão.'];
            }
        }

        $r = $this->chamar('POST', $cfg['base_url'] . '/templates', (string)$inst['conextbot_api_key'], [
            'name' => $nome,
            'category' => 'UTILITY',
            'language' => $cfg['idioma'],
            'components' => [[
                'type' => 'BODY',
                'text' => "Olá! Mensagem do nosso atendimento:\n\n{{1}}\n\nResponda esta mensagem para falar com a gente.",
                'example' => ['body_text' => [['Seu pedido saiu para entrega e chega em 20 minutos']]],
            ]],
        ]);
        if ($r['http'] >= 200 && $r['http'] < 300) {
            $this->guardarTemplatePadrao($instanceId, $inst, $nome);
            $status = strtoupper((string)($r['json']['status'] ?? 'PENDING'));
            return ['success' => true, 'criado' => true, 'status' => $status,
                'message' => 'Template "' . $nome . '" enviado para aprovação da Meta (situação: ' . ($status === 'PENDING' ? 'em análise' : strtolower($status)) . '). A análise leva de algumas horas a 72h, e a Meta pode mudar a categoria. Quando estiver aprovado, use "Testar chave" para conferir.'];
        }
        return ['success' => false, 'message' => $this->mensagemDeErro($r)];
    }

    protected function guardarTemplatePadrao(int $instanceId, array $inst, string $nome): void
    {
        $cfg = $this->config($inst);
        $cfg['template_padrao'] = $nome;
        $this->db->query("UPDATE whatsapp_instances SET conextbot_config = ?::jsonb, updated_at = NOW() WHERE id = ?", [json_encode($cfg), $instanceId]);
    }

    protected function marcarStatus($instanceId, string $status): void
    {
        try {
            $this->db->query("UPDATE whatsapp_instances SET status = ?, updated_at = NOW() WHERE id = ? AND status IS DISTINCT FROM ?", [$status, $instanceId, $status]);
        } catch (\Throwable $e) {
        }
    }

    private function extrairId(?array $json): ?string
    {
        if (!$json) {
            return null;
        }
        return $json['messages'][0]['id'] ?? $json['data']['id'] ?? $json['id'] ?? $json['message_id'] ?? null;
    }
}
