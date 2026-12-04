<?php
/**
 * Service for Direct SEFAZ Integration
 * Handles digital certificates and government server communication
 */

class SefazService {
    private $conn;
    
    public function __construct() {
        if (class_exists('System\\Database')) {
            $this->conn = \System\Database::getInstance()->getConnection();
        }
    }
    
    /**
     * Extracts data from a PFX/P12 certificate
     */
    public function extrairDadosCertificado($pfxContent, $password, $tenantId) {
        $certs = [];
        if (!openssl_pkcs12_read($pfxContent, $certs, $password)) {
            // Certificados ICP-Brasil usam SHA1/RC2 que o OpenSSL 3.x desabilitou por padrão.
            // Fallback: tenta via CLI com a flag -legacy.
            $tmpPfx = tempnam(sys_get_temp_dir(), 'pfx_');
            file_put_contents($tmpPfx, $pfxContent);
            $tmpPem = tempnam(sys_get_temp_dir(), 'pem_');

            exec('openssl pkcs12 -legacy -in ' . escapeshellarg($tmpPfx)
                . ' -passin pass:' . escapeshellarg($password)
                . ' -out ' . escapeshellarg($tmpPem)
                . ' -nodes 2>/dev/null', $out, $rc);

            @unlink($tmpPfx);

            if ($rc !== 0) {
                @unlink($tmpPem);
                throw new \Exception('Senha do certificado incorreta ou arquivo inválido.');
            }

            $pemContent = file_get_contents($tmpPem);
            @unlink($tmpPem);

            if (!preg_match('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pemContent, $m)) {
                throw new \Exception('Não foi possível extrair o certificado do arquivo PFX.');
            }
            $certs['cert'] = $m[0];
        }

        $certData = openssl_x509_parse($certs['cert']);
        
        // Save file locally
        $storageDir = __DIR__ . '/../../storage/certs';
        if (!is_dir($storageDir)) {
            mkdir($storageDir, 0777, true);
        }
        
        $fileName = "tenant_{$tenantId}.pfx";
        $filePath = "{$storageDir}/{$fileName}";
        file_put_contents($filePath, $pfxContent);
        chmod($filePath, 0666);
        
        // Extract CN (Common Name) which usually contains "NAME:CNPJ"
        $commonName = $certData['subject']['CN'] ?? '';
        $cnpj = '';
        $razaoSocial = '';
        
        if (strpos($commonName, ':') !== false) {
            $parts = explode(':', $commonName);
            $razaoSocial = trim($parts[0]);
            $cnpj = preg_replace('/\D/', '', $parts[1]);
        } else {
            $razaoSocial = $commonName;
            $cnpj = $certData['subject']['serialNumber'] ?? ''; // Some certificates have it here
        }
        
        // If still no CNPJ, check OU (Organizational Unit)
        if (empty($cnpj) && isset($certData['subject']['OU'])) {
            $ou = is_array($certData['subject']['OU']) ? implode(' ', $certData['subject']['OU']) : $certData['subject']['OU'];
            if (preg_match('/\d{14}/', $ou, $matches)) {
                $cnpj = $matches[0];
            }
        }
        
        $vencimento = date('d/m/Y H:i:s', $certData['validTo_time_t']);
        $vencimentoDb = date('Y-m-d H:i:s', $certData['validTo_time_t']);
        
        // Try to fetch more data using BrasilAPI
        $empresaData = $this->buscarDadosCnpj($cnpj);
        
        // Update DB with certificate info (?::jsonb cast required — PDO binds as text)
        $q = "UPDATE tenants SET asaas_fiscal_info = COALESCE(asaas_fiscal_info, '{}'::jsonb) || ?::jsonb WHERE id = ?";
        $st = $this->conn->prepare($q);
        $st->execute([json_encode([
            'certificado_path' => $fileName,
            'certificado_senha' => $password,
            'certificado_vencimento' => $vencimento
        ]), $tenantId]);
        
        return [
            'cnpj' => $cnpj,
            'razao_social' => $razaoSocial,
            'nome_fantasia' => $empresaData['nome_fantasia'] ?? '',
            'vencimento' => $vencimento,
            'vencimento_timestamp' => $certData['validTo_time_t'],
            'endereco' => $empresaData['endereco'] ?? null,
            'inscricao_estadual' => $empresaData['inscricao_estadual'] ?? null
        ];
    }
    
    /**
     * Fetch company data from BrasilAPI
     */
    public function buscarDadosCnpj($cnpj) {
        $cnpj = preg_replace('/\D/', '', $cnpj);
        if (strlen($cnpj) !== 14) return [];
        
        $url = "https://brasilapi.com.br/api/cnpj/v1/{$cnpj}";
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode === 200) {
            $data = json_decode($response, true);
            return [
                'nome_fantasia' => $data['nome_fantasia'] ?? '',
                'razao_social' => $data['razao_social'] ?? '',
                'endereco' => [
                    'logradouro' => $data['logradouro'] ?? '',
                    'numero' => $data['numero'] ?? '',
                    'complemento' => $data['complemento'] ?? '',
                    'bairro' => $data['bairro'] ?? '',
                    'cidade' => $data['municipio'] ?? '',
                    'uf' => $data['uf'] ?? '',
                    'cep' => $data['cep'] ?? '',
                    'codigo_ibge' => $data['codigo_municipio'] ?? ''
                ]
            ];
        }
        
        return [];
    }
    
    /**
     * Save SEFAZ configuration to DB
     */
    public function salvarConfigSefaz($data) {
        // We will reuse the informacoes_fiscais table but ensure it has the necessary columns
        // Checking and adding columns if needed (simplified for this task)
        
        $query = "INSERT INTO informacoes_fiscais 
                  (tenant_id, filial_id, cnpj, razao_social, nome_fantasia, 
                   inscricao_estadual, regime_tributario, endereco, asaas_sync_status, created_at) 
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'synced', CURRENT_TIMESTAMP)
                  ON CONFLICT (tenant_id, filial_id, cnpj) DO UPDATE SET
                  razao_social = EXCLUDED.razao_social,
                  nome_fantasia = EXCLUDED.nome_fantasia,
                  inscricao_estadual = EXCLUDED.inscricao_estadual,
                  regime_tributario = EXCLUDED.regime_tributario,
                  endereco = EXCLUDED.endereco,
                  updated_at = CURRENT_TIMESTAMP";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([
            $data['tenant_id'],
            $data['filial_id'] ?? null,
            preg_replace('/\D/', '', $data['cnpj']), // normaliza CNPJ
            $data['razao_social'],
            $data['nome_fantasia'],
            $data['inscricao_estadual'],
            $data['regime_tributario'],
            json_encode($data['endereco'] ?? [])
        ]);
        
        // Save advanced SEFAZ fields to a JSON or specific columns
        // For now, let's assume we use a 'sefaz_config' column or similar
        // Since I can't easily add columns to the DB right now, I'll use the asaas_fiscal_info column in tenants/filiais
        
        // Atualiza apenas os campos sefaz individualmente para não sobrescrever certificado_path/senha
        $fields = [
            'ambiente'           => $data['ambiente'],
            'csc'                => $data['csc'],
            'csc_id'             => $data['csc_id'],
            'proxima_nota'       => (int)$data['proxima_nota'],
            'serie'              => $data['serie'],
            'contador_email'     => $data['contador_email']     ?? '',
            'contador_frequencia'=> $data['contador_frequencia'] ?? '',
            'smtp_host'          => $data['smtp_host']          ?? '',
            'smtp_port'          => $data['smtp_port']          ?? '',
            'smtp_user'          => $data['smtp_user']          ?? '',
            'smtp_pass'          => $data['smtp_pass']          ?? '',
            'smtp_from'          => $data['smtp_from']          ?? '',
            'smtp_from_name'     => $data['smtp_from_name']     ?? '',
            'auto_emitir_nfce'   => isset($data['auto_emitir_nfce']) ? (bool)$data['auto_emitir_nfce'] : true,
        ];

        $tableCol = $data['filial_id'] ? ['filiais', 'id', $data['filial_id']] : ['tenants', 'id', $data['tenant_id']];
        [$table, $col, $id] = $tableCol;

        // Garante que o objeto sefaz exista e atualiza cada campo individualmente
        $q = "UPDATE {$table} SET asaas_fiscal_info =
              COALESCE(asaas_fiscal_info, '{}'::jsonb) || '{\"sefaz\": {}}'::jsonb
              WHERE asaas_fiscal_info->'sefaz' IS NULL AND {$col} = ?";
        $this->conn->prepare($q)->execute([$id]);

        foreach ($fields as $key => $val) {
            $q2 = "UPDATE {$table} SET asaas_fiscal_info =
                   jsonb_set(COALESCE(asaas_fiscal_info, '{}'::jsonb), '{sefaz,{$key}}', ?::jsonb, true)
                   WHERE {$col} = ?";
            $this->conn->prepare($q2)->execute([json_encode($val), $id]);
        }
        
        return true;
    }
    
    /**
     * Get SEFAZ config for tenant (or filial when filialId provided)
     */
    public function getSefazConfig($tenantId, $filialId = null) {
        if ($filialId) {
            // Lê asaas_fiscal_info da filial específica
            $query = "SELECT f.asaas_fiscal_info, i.razao_social, i.cnpj, i.nome_fantasia, i.inscricao_estadual, i.endereco, i.regime_tributario
                      FROM filiais f
                      LEFT JOIN informacoes_fiscais i ON i.tenant_id = f.tenant_id AND i.active = true
                      WHERE f.id = ?
                      ORDER BY i.created_at DESC LIMIT 1";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([$filialId]);
        } else {
            $query = "SELECT t.asaas_fiscal_info, i.razao_social, i.cnpj, i.nome_fantasia, i.inscricao_estadual, i.endereco, i.regime_tributario
                      FROM tenants t
                      LEFT JOIN informacoes_fiscais i ON t.id = i.tenant_id AND i.active = true
                      WHERE t.id = ?
                      ORDER BY i.created_at DESC LIMIT 1";
            $stmt = $this->conn->prepare($query);
            $stmt->execute([$tenantId]);
        }

        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return null;

        $fiscal_json = json_decode($row['asaas_fiscal_info'], true);
        $sefaz = $fiscal_json['sefaz'] ?? [];

        $endereco = json_decode($row['endereco'], true);

        return array_merge($row, $sefaz, [
            'uf'                    => $endereco['uf'] ?? $sefaz['uf'] ?? 'SP',
            'certificado_path'      => $fiscal_json['certificado_path']      ?? null,
            'certificado_senha'     => $fiscal_json['certificado_senha']     ?? null,
            'certificado_vencimento'=> $fiscal_json['certificado_vencimento'] ?? null,
        ]);
    }
    
    /**
     * Test connection to SEFAZ
     */
    public function testarStatusSefaz($tenantId) {
        $config = $this->getSefazConfig($tenantId);
        
        if (!$config || empty($config['certificado_path'])) {
            throw new \Exception('Configuração ou certificado não encontrados.');
        }
        
        $pfxPath = __DIR__ . '/../../storage/certs/' . $config['certificado_path'];
        if (!file_exists($pfxPath)) {
            throw new \Exception('Arquivo do certificado não encontrado no servidor.');
        }
        
        $pfxContent = file_get_contents($pfxPath);
        $password = $config['certificado_senha'];
        
        $configJson = json_encode([
            "atualizacao" => date('Y-m-d H:i:s'),
            "tpAmb" => (int)$config['ambiente'],
            "razaosocial" => $config['razao_social'],
            "cnpj" => preg_replace('/\D/', '', $config['cnpj']),
            "siglaUF" => $config['uf'],
            "schemes" => "PL_009_V4",
            "versao" => "4.00",
            "tokenIBPT" => "",
            "CSC" => $config['csc'],
            "CSCid" => $config['csc_id']
        ]);
        
        try {
            $certificate = $this->loadCertificateCompat($pfxContent, $password);
            $tools = new \NFePHP\NFe\Tools($configJson, $certificate);
            $tools->model('65'); // NFC-e
            
            $response = $tools->sefazStatus();
            
            // Simple XML check
            if (strpos($response, 'cStat') !== false && strpos($response, '107') !== false) {
                return [
                    'success' => true,
                    'message' => 'SEFAZ Online (Serviço em Operação)'
                ];
            } else {
                // Parse error from XML
                preg_match('/<xMotivo>(.*?)<\/xMotivo>/', $response, $matches);
                $motivo = $matches[1] ?? 'Erro desconhecido';
                return [
                    'success' => false,
                    'error' => 'SEFAZ retornou: ' . $motivo
                ];
            }
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => 'Erro ao comunicar com SEFAZ: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Emit NFC-e (Cupom Fiscal) for a given order
     */
    /**
     * Returns items for preview in the NFC-e modal.
     * $modo: 'detalhado' | 'agrupado' | 'simplificado'
     */
    public function getItensPedido($pedidoId, $tenantId, $modo = 'detalhado', $descricao = '') {
        $queryPedido = "SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ?";
        $stmtP = $this->conn->prepare($queryPedido);
        $stmtP->execute([$pedidoId, $tenantId]);
        $pedido = $stmtP->fetch(\PDO::FETCH_ASSOC);
        if (!$pedido) throw new \Exception('Pedido não encontrado.');

        $rawItems = $this->fetchPedidoItens($pedidoId);
        return $this->buildItens($rawItems, (float)$pedido['valor_total'], $modo, $descricao);
    }

    private function fetchPedidoItens($pedidoId) {
        $q = "SELECT i.*, p.nome as produto_nome, p.ncm, p.cest, p.cfop, p.csosn, c.nome as categoria_nome
              FROM pedido_itens i
              JOIN produtos p ON i.produto_id = p.id
              LEFT JOIN categorias c ON p.categoria_id = c.id
              WHERE i.pedido_id = ?";
        $st = $this->conn->prepare($q);
        $st->execute([$pedidoId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function buildItens(array $rawItems, float $totalPedido, string $modo, string $descricao = '') {
        if ($modo === 'simplificado') {
            $desc = trim($descricao) ?: 'Consumo';
            return [[
                'cProd'   => '9999',
                'xProd'   => strtoupper($desc),
                'NCM'     => '21069090',
                'CFOP'    => '5102',
                'uCom'    => 'UN',
                'qCom'    => 1,
                'vUnCom'  => $totalPedido,
                'vProd'   => $totalPedido,
                'CSOSN'   => '102',
            ]];
        }

        if ($modo === 'agrupado') {
            $grupos = [];
            foreach ($rawItems as $item) {
                $catNome = strtolower($item['categoria_nome'] ?? '');
                $isBebida = preg_match('/bebida|cerveja|refrigerante|suco|drink|agua|vinho|chop|chope|cachaça/i', $catNome . ' ' . $item['produto_nome']);
                $grupo = $isBebida ? 'BEBIDAS' : 'ALIMENTOS';
                if (!isset($grupos[$grupo])) {
                    $grupos[$grupo] = ['total' => 0, 'qtd' => 0, 'ncm' => $isBebida ? '22029000' : '21069090'];
                }
                $grupos[$grupo]['total'] += (float)$item['valor_total'];
                $grupos[$grupo]['qtd']   += (int)$item['quantidade'];
            }
            $result = [];
            $i = 1;
            foreach ($grupos as $nome => $g) {
                $result[] = [
                    'cProd'  => (string)$i,
                    'xProd'  => $nome . ' (' . $g['qtd'] . ' ' . ($g['qtd'] == 1 ? 'item' : 'itens') . ')',
                    'NCM'    => $g['ncm'],
                    'CFOP'   => '5102',
                    'uCom'   => 'UN',
                    'qCom'   => 1,
                    'vUnCom' => $g['total'],
                    'vProd'  => $g['total'],
                    'CSOSN'  => '102',
                ];
                $i++;
            }
            return $result;
        }

        // detalhado (default)
        $result = [];
        foreach ($rawItems as $item) {
            $result[] = [
                'cProd'  => (string)$item['produto_id'],
                'xProd'  => strtoupper($item['produto_nome']),
                'NCM'    => $item['ncm'] ?: '21069090',
                'CFOP'   => $item['cfop'] ?: '5102',
                'uCom'   => 'UN',
                'qCom'   => (int)$item['quantidade'],
                'vUnCom' => (float)$item['valor_unitario'],
                'vProd'  => (float)$item['valor_total'],
                'CSOSN'  => $item['csosn'] ?: '102',
            ];
        }
        return $result;
    }

    public function emitirNfce($pedidoId, $tenantId, array $opcoes = []) {
        $config = $this->getSefazConfig($tenantId);
        if (!$config || empty($config['certificado_path'])) {
            throw new \Exception('Configuração ou certificado não encontrados.');
        }

        // 1. Fetch Order Data
        $queryPedido = "SELECT * FROM pedido WHERE idpedido = ? AND tenant_id = ?";
        $stmtP = $this->conn->prepare($queryPedido);
        $stmtP->execute([$pedidoId, $tenantId]);
        $pedido = $stmtP->fetch(\PDO::FETCH_ASSOC);

        if (!$pedido) throw new \Exception('Pedido não encontrado.');

        // 2. Build items based on mode (or use override from frontend)
        $modo      = $opcoes['modo']      ?? 'detalhado';
        $descricao = $opcoes['descricao'] ?? '';
        if (!empty($opcoes['itens_override']) && is_array($opcoes['itens_override'])) {
            $items = $opcoes['itens_override'];
            // Re-number cProd sequentially
            foreach ($items as $k => $it) {
                $items[$k]['cProd'] = (string)($k + 1);
                // Ensure required fields have defaults
                $items[$k]['NCM']  = $it['NCM']  ?? '21069090';
                $items[$k]['CFOP'] = $it['CFOP']  ?? '5102';
                $items[$k]['uCom'] = $it['uCom']  ?? 'UN';
                $items[$k]['CSOSN']= $it['CSOSN'] ?? '102';
                $items[$k]['vProd']= round((float)($it['qCom'] ?? 1) * (float)($it['vUnCom'] ?? 0), 2);
            }
        } else {
            $rawItems = $this->fetchPedidoItens($pedidoId);
            $items    = $this->buildItens($rawItems, (float)$pedido['valor_total'], $modo, $descricao);
        }
        
        // 3. Configuration for NFePHP
        $configJson = json_encode([
            "atualizacao" => date('Y-m-d H:i:s'),
            "tpAmb" => (int)$config['ambiente'],
            "razaosocial" => $config['razao_social'],
            "cnpj" => preg_replace('/\D/', '', $config['cnpj']),
            "siglaUF" => $config['uf'],
            "schemes" => "PL_009_V4",
            "versao" => "4.00",
            "tokenIBPT" => "",
            "CSC" => $config['csc'],
            "CSCid" => $config['csc_id']
        ]);
        
        $pfxPath = __DIR__ . '/../../storage/certs/' . $config['certificado_path'];
        $certificate = $this->loadCertificateCompat(file_get_contents($pfxPath), $config['certificado_senha']);
        
        $make = new \NFePHP\NFe\Make();
        
        // Header
        $std = new \stdClass();
        $std->versao = '4.00';
        $make->taginfNFe($std);
        
        $std = new \stdClass();
        $ufCodes = ['AC'=>12,'AL'=>27,'AP'=>16,'AM'=>13,'BA'=>29,'CE'=>23,'DF'=>53,'ES'=>32,
                    'GO'=>52,'MA'=>21,'MT'=>51,'MS'=>50,'MG'=>31,'PA'=>15,'PB'=>25,'PR'=>41,
                    'PE'=>26,'PI'=>22,'RJ'=>33,'RN'=>24,'RS'=>43,'RO'=>11,'RR'=>14,'SC'=>42,
                    'SP'=>35,'SE'=>28,'TO'=>17];
        $std->cUF = $ufCodes[strtoupper($config['uf'])] ?? 35;
        $std->cNF = rand(10000000, 99999999);
        $std->natOp = 'VENDA';
        $std->mod = 65; // NFC-e
        $std->serie = $config['serie'];
        $std->nNF = $config['proxima_nota'];
        $std->dhEmi = date('Y-m-d\TH:i:sP');
        $std->tpNF = 1;
        $std->idDest = 1;
        $endereco = json_decode($config['endereco'], true);
        $std->cMunFG = $endereco['codigo_ibge'] ?? '3550308'; // Dynamic from address
        $std->tpImp = 4; // DANFE NFC-e
        $std->tpEmis = 1;
        $std->tpAmb = (int)$config['ambiente'];
        $std->finNFe = 1;
        $std->indFinal = 1;
        $std->indPres = 1;
        $std->procEmi = 0;
        $std->verProc = '3.10.31';
        $make->tagide($std);
        
        // Issuer
        $std = new \stdClass();
        $std->xNome = $config['razao_social'];
        // xFant é opcional: só inclui se diferente da razão social e com pelo menos 2 chars
        $xFant = trim($config['nome_fantasia'] ?? '');
        if (strlen($xFant) >= 2 && strtoupper($xFant) !== strtoupper($config['razao_social'])) {
            $std->xFant = $xFant;
        }
        $std->IE = preg_replace('/\D/', '', $config['inscricao_estadual']);
        $std->CRT = (int)($config['regime_tributario'] ?? 1); // 1=Simples Nacional
        $std->CNPJ = preg_replace('/\D/', '', $config['cnpj']);
        $make->tagemit($std);
        
        $endereco = json_decode($config['endereco'], true);
        $std = new \stdClass();
        $std->xLgr = $endereco['logradouro'] ?? '';
        $std->nro = $endereco['numero'] ?? 'SN';
        $std->xBairro = $endereco['bairro'] ?? '';
        $std->cMun = $endereco['codigo_ibge'] ?? '3550308'; // Dynamic
        $std->xMun = $endereco['cidade'] ?? '';
        $std->UF = $config['uf'];
        $std->CEP = preg_replace('/\D/', '', $endereco['cep'] ?? '');
        $std->cPais = '1058';
        $std->xPais = 'BRASIL';
        $make->tagenderEmit($std);
        
        // Destinatário (Consumer) - Optional for NFC-e under certain amount
        // If customer info is present, we could add it
        
        // Destinatário (CPF/CNPJ opcional)
        $cpfCnpj = preg_replace('/\D/', '', $opcoes['cpf_cnpj'] ?? '');
        if (!empty($cpfCnpj)) {
            $std = new \stdClass();
            if (strlen($cpfCnpj) === 14) {
                $std->CNPJ = $cpfCnpj;
            } else {
                $std->CPF = $cpfCnpj;
            }
            $std->indIEDest = 9;
            $make->tagdest($std);
        }

        // Products
        $count = 1;
        foreach ($items as $item) {
            $std = new \stdClass();
            $std->item = $count;
            $std->cProd = $item['cProd'];
            $std->cEAN = 'SEM GTIN';
            $std->xProd = $item['xProd'];
            $std->NCM = $item['NCM'];
            $std->CFOP = $item['CFOP'];
            $std->uCom = $item['uCom'];
            $std->qCom = $item['qCom'];
            $std->vUnCom = $item['vUnCom'];
            $std->vProd = $item['vProd'];
            $std->uTrib = $item['uCom'];
            $std->qTrib = $item['qCom'];
            $std->vUnTrib = $item['vUnCom'];
            $std->cEANTrib = 'SEM GTIN';
            $std->indTot = 1;
            $make->tagprod($std);

            $std = new \stdClass();
            $std->item = $count;
            $std->orig = 0;
            $std->CSOSN = $item['CSOSN'];
            $make->tagICMSSN($std);

            $std = new \stdClass();
            $std->item = $count;
            $std->CST = '07';
            $make->tagPIS($std);

            $std = new \stdClass();
            $std->item = $count;
            $std->CST = '07';
            $make->tagCOFINS($std);

            $count++;
        }
        
        // Total a partir dos itens (usa itens editados se override, senão valor do pedido)
        $totalNota = round(array_sum(array_column($items, 'vProd')), 2);
        if ($totalNota <= 0) $totalNota = (float)$pedido['valor_total'];

        // Totals
        $std = new \stdClass();
        $std->vBC = 0;
        $std->vICMS = 0;
        $std->vICMSDeson = 0;
        $std->vBCST = 0;
        $std->vST = 0;
        $std->vProd = $totalNota;
        $std->vFrete = 0;
        $std->vSeg = 0;
        $std->vDesc = 0;
        $std->vII = 0;
        $std->vIPI = 0;
        $std->vPIS = 0;
        $std->vCOFINS = 0;
        $std->vOutro = 0;
        $std->vNF = $totalNota;
        $make->tagICMSTot($std);

        // Transport
        $std = new \stdClass();
        $std->modFrete = 9; // Sem frete
        $make->tagtransp($std);

        // Payments
        $std = new \stdClass();
        $std->vTroco = 0;
        $make->tagpag($std);

        $std = new \stdClass();
        $std->tPag = '01'; // Money by default, should be dynamic
        $std->vPag = $totalNota;
        $std->indPag = 0; // Pagamento à vista
        $make->tagdetPag($std);
        
        // Response
        $xml = $make->getXML();
        
        // Sign
        $tools = new \NFePHP\NFe\Tools($configJson, $certificate);
        $tools->model(65); // NFC-e
        $signedXml = $tools->signNFe($xml);
        
        // Send
        $idLote = str_pad($config['proxima_nota'], 15, '0', STR_PAD_LEFT);
        $resp = $tools->sefazEnviaLote([$signedXml], $idLote, 1); // 1 = Síncrono

        $st = new \NFePHP\NFe\Common\Standardize();
        $stdRes = $st->toStd($resp);

        if ($stdRes->cStat != 103 && $stdRes->cStat != 104) {
            throw new \Exception("Erro ao enviar: " . $stdRes->xMotivo);
        }

        $prot = $stdRes->protNFe;
        $cStat = (int)$prot->infProt->cStat;

        $xMotivo = (string)($prot->infProt->xMotivo ?? '');

        // 100 = autorizado
        if ($cStat !== 100) {
            // 204/539 = duplicidade com chave diferente (tentativa anterior foi ao SEFAZ mas DB falhou)
            // Detectamos também por texto do xMotivo como fallback
            $isDuplicidade = in_array($cStat, [204, 539, 205, 206])
                || stripos($xMotivo, 'Duplicidade') !== false
                || stripos($xMotivo, 'diferença na Chave') !== false;

            if ($isDuplicidade) {
                $this->incrementarNumeroNota($tenantId, $config['filial_id'] ?? null);
                $newNum = (int)($config['proxima_nota'] ?? 1) + 1;
                throw new \Exception(
                    "A nota nº {$config['proxima_nota']} já foi enviada ao SEFAZ anteriormente. " .
                    "A numeração foi avançada para {$newNum}. " .
                    "Feche este modal e clique em 'Emitir NFC-e' novamente."
                );
            }

            throw new \Exception("Rejeição SEFAZ: " . $xMotivo);
        }

        // Nota autorizada — incrementa ANTES do DB save para garantir que avança
        // mesmo se o banco falhar
        $this->incrementarNumeroNota($tenantId, $config['filial_id'] ?? null);

        $chave  = (string)$prot->infProt->chNFe;
        $tpAmb  = (int)$config['ambiente'];

        // Extrai a URL do QR code diretamente do XML assinado (NFePHP já embute a URL correta por UF)
        $domQr = new \DOMDocument();
        $domQr->loadXML($signedXml);
        $qrNode = $domQr->getElementsByTagName('qrCode')->item(0);
        $qrUrl  = $qrNode ? $qrNode->nodeValue : '';

        // Estrutura da chave NFC-e: cUF(2)+AAMM(4)+CNPJ(14)+mod(2)+serie(3)+nNF(9)+...
        // posição 25 = início do nNF (9 dígitos)
        $nNF = ltrim(substr($chave, 25, 9), '0') ?: '0';

        // Save to Database (falha aqui não desfaz a nota no SEFAZ)
        try {
            $this->salvarNotaNoDb($pedidoId, $tenantId, $signedXml, $prot->infProt, $totalNota, $nNF, $cpfCnpj ?? '');
        } catch (\Exception $e) {
            error_log("SefazService: nota autorizada mas falhou ao salvar no banco: " . $e->getMessage());
        }

        return [
            'success'   => true,
            'chave'     => $chave,
            'numero'    => $nNF,
            'itens'     => $items,
            'qrcode'    => $qrUrl,
            'tpAmb'     => $tpAmb,
            'totalNota' => $totalNota,
            'emitente'  => [
                'xNome'  => $config['razao_social'],
                'xFant'  => $config['nome_fantasia'] ?? '',
                'CNPJ'   => preg_replace('/\D/', '', $config['cnpj']),
                'IE'     => $config['inscricao_estadual'] ?? '',
                'xLgr'   => $endereco['logradouro'] ?? '',
                'nro'    => $endereco['numero'] ?? '',
                'xBairro'=> $endereco['bairro'] ?? '',
                'xMun'   => $endereco['cidade'] ?? '',
                'UF'     => $config['uf'],
                'CEP'    => $endereco['cep'] ?? '',
            ],
        ];
    }
    
    /**
     * Carrega certificado PFX com compatibilidade para OpenSSL 3.x.
     * Certificados ICP-Brasil A1 usam SHA1/RC2 (desabilitados por padrão no OpenSSL 3.x).
     * Solução: converte para PKCS12 moderno via CLI -legacy antes de passar ao NFePHP.
     */
    private function loadCertificateCompat(string $pfxContent, string $password): \NFePHP\Common\Certificate {
        try {
            return \NFePHP\Common\Certificate::readPfx($pfxContent, $password);
        } catch (\Exception $e) {
            if (stripos($e->getMessage(), 'unsupported') === false
                && stripos($e->getMessage(), 'routines') === false
                && stripos($e->getMessage(), 'mac verify') === false) {
                throw $e;
            }
        }

        // Fallback: re-encoda o PFX com algoritmos modernos usando openssl CLI -legacy
        $tmpIn  = tempnam(sys_get_temp_dir(), 'pfxin_');
        $tmpPem = tempnam(sys_get_temp_dir(), 'pfxpem_');
        $tmpOut = tempnam(sys_get_temp_dir(), 'pfxout_');
        file_put_contents($tmpIn, $pfxContent);

        // 1) Exporta para PEM (suporta SHA1/RC2 via -legacy)
        exec('openssl pkcs12 -legacy -in ' . escapeshellarg($tmpIn)
            . ' -passin pass:' . escapeshellarg($password)
            . ' -out ' . escapeshellarg($tmpPem)
            . ' -nodes 2>/dev/null', $o1, $rc1);
        @unlink($tmpIn);

        if ($rc1 !== 0) {
            @unlink($tmpPem);
            throw new \Exception('Certificado inválido ou senha incorreta.');
        }

        // 2) Re-empacota como PKCS12 moderno (AES-256)
        $newPass = bin2hex(random_bytes(8));
        exec('openssl pkcs12 -export -in ' . escapeshellarg($tmpPem)
            . ' -passout pass:' . escapeshellarg($newPass)
            . ' -out ' . escapeshellarg($tmpOut)
            . ' 2>/dev/null', $o2, $rc2);
        @unlink($tmpPem);

        if ($rc2 !== 0) {
            @unlink($tmpOut);
            throw new \Exception('Falha ao converter certificado para formato compatível com OpenSSL 3.x.');
        }

        $newPfx = file_get_contents($tmpOut);
        @unlink($tmpOut);

        return \NFePHP\Common\Certificate::readPfx($newPfx, $newPass);
    }

    private function salvarNotaNoDb($pedidoId, $tenantId, $xml, $infProt, float $valorTotal = 0, string $nNF = '0', string $docDest = '') {
        $chave   = (string)($infProt->chNFe ?? '');
        $serie   = ltrim(substr($chave, 22, 3), '0') ?: '1';
        $nProt   = (string)($infProt->nProt ?? '');
        $dhRec   = (string)($infProt->dhRecbto ?? '');
        $resp    = json_encode(['nProt' => $nProt, 'dhRecbto' => $dhRec]);
        $docDest = preg_replace('/\D/', '', $docDest) ?: null;

        $query = "INSERT INTO notas_fiscais
                  (tenant_id, pedido_id, asaas_invoice_id, numero_nota, serie_nota,
                   chave_acesso, status, valor_total, xml_content, asaas_response,
                   documento_destinatario, data_emissao, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, 'issued', ?, ?, ?::jsonb, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                  ON CONFLICT (asaas_invoice_id) DO NOTHING";
        $stmt = $this->conn->prepare($query);
        $stmt->execute([
            $tenantId,
            $pedidoId,
            'nfce-' . $chave,
            $nNF,
            $serie,
            $chave,
            $valorTotal,
            $xml,
            $resp,
            $docDest,
        ]);
    }

    /**
     * Cancela uma NFC-e já autorizada no SEFAZ
     */
    public function cancelarNfce(int $notaId, int $tenantId, string $xJust): array {
        if (mb_strlen(trim($xJust)) < 15) {
            throw new \Exception('A justificativa precisa ter ao menos 15 caracteres.');
        }

        // Busca a nota no banco
        $stmt = $this->conn->prepare(
            "SELECT chave_acesso, xml_content, asaas_response FROM notas_fiscais WHERE id = ? AND tenant_id = ? AND status = 'issued'"
        );
        $stmt->execute([$notaId, $tenantId]);
        $nota = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$nota) throw new \Exception('Nota não encontrada ou já cancelada.');

        $chave = $nota['chave_acesso'];
        $resp  = json_decode($nota['asaas_response'], true);
        $nProt = $resp['nProt'] ?? '';

        // Fallback 1: extrai nProt do XML armazenado
        if (empty($nProt) && !empty($nota['xml_content'])) {
            if (preg_match('/<nProt>(\d+)<\/nProt>/', $nota['xml_content'], $m)) {
                $nProt = $m[1];
            }
        }

        $config = $this->getSefazConfig($tenantId);
        if (!$config || empty($config['certificado_path'])) {
            throw new \Exception('Configuração ou certificado não encontrados.');
        }

        $pfxPath     = __DIR__ . '/../../storage/certs/' . $config['certificado_path'];
        $certificate = $this->loadCertificateCompat(file_get_contents($pfxPath), $config['certificado_senha']);

        $configJson = json_encode([
            "atualizacao" => date('Y-m-d H:i:s'),
            "tpAmb"       => (int)$config['ambiente'],
            "razaosocial" => $config['razao_social'],
            "cnpj"        => preg_replace('/\D/', '', $config['cnpj']),
            "siglaUF"     => $config['uf'],
            "schemes"     => "PL_009_V4",
            "versao"      => "4.00",
            "tokenIBPT"   => "",
            "CSC"         => $config['csc'],
            "CSCid"       => $config['csc_id'],
        ]);

        // Fallback 2: consulta SEFAZ para obter o protocolo (notas sem nProt no banco)
        if (empty($nProt)) {
            try {
                $toolsConsulta = new \NFePHP\NFe\Tools($configJson, $certificate);
                $toolsConsulta->model(65);
                $respConsulta = $toolsConsulta->sefazConsultaChave($chave);
                $st = new \NFePHP\NFe\Common\Standardize();
                $stdC = $st->toStd($respConsulta);
                $nProt = (string)($stdC->protNFe->infProt->nProt
                                ?? $stdC->retConsSitNFe->protNFe->infProt->nProt
                                ?? '');
            } catch (\Exception $e) {
                error_log("SefazService cancelarNfce: consulta SEFAZ falhou: " . $e->getMessage());
            }
        }

        if (empty($nProt)) {
            throw new \Exception('Protocolo de autorização não encontrado. Verifique a situação da nota no SEFAZ.');
        }

        $tools = new \NFePHP\NFe\Tools($configJson, $certificate);
        $tools->model(65);

        $respXml = $tools->sefazCancela($chave, trim($xJust), $nProt);

        $st     = new \NFePHP\NFe\Common\Standardize();
        $stdRes = $st->toStd($respXml);

        // Pode vir dentro de retEvento ou retCancNFe
        $cStat   = (int)($stdRes->retEvento->infEvento->cStat
                      ?? $stdRes->cStat
                      ?? 0);
        $xMotivo = (string)($stdRes->retEvento->infEvento->xMotivo
                      ?? $stdRes->xMotivo
                      ?? 'Erro desconhecido');

        // 101 = cancelamento homologado; 155 = NF-e autorizada há mais de 24h (aceito em hom)
        if (!in_array($cStat, [101, 135, 155])) {
            throw new \Exception("SEFAZ: [{$cStat}] {$xMotivo}");
        }

        // Marca como cancelada no banco
        $upd = $this->conn->prepare(
            "UPDATE notas_fiscais SET status = 'cancelled', data_cancelamento = CURRENT_TIMESTAMP,
             observacoes = ? WHERE id = ? AND tenant_id = ?"
        );
        $upd->execute([trim($xJust), $notaId, $tenantId]);

        return ['success' => true, 'message' => $xMotivo];
    }
    
    private function incrementarNumeroNota($tenantId, $filialId) {
        if ($filialId) {
            $q = "UPDATE filiais SET asaas_fiscal_info = jsonb_set(asaas_fiscal_info, '{sefaz,proxima_nota}', 
                  (COALESCE((asaas_fiscal_info->'sefaz'->>'proxima_nota')::int, 0) + 1)::text::jsonb) 
                  WHERE id = ?";
            $st = $this->conn->prepare($q);
            $st->execute([$filialId]);
        } else {
            $q = "UPDATE tenants SET asaas_fiscal_info = jsonb_set(asaas_fiscal_info, '{sefaz,proxima_nota}', 
                  (COALESCE((asaas_fiscal_info->'sefaz'->>'proxima_nota')::int, 0) + 1)::text::jsonb) 
                  WHERE id = ?";
            $st = $this->conn->prepare($q);
            $st->execute([$tenantId]);
        }
    }
}
