<?php
/**
 * Controller for Fiscal Information Management
 * Handles fiscal information for establishments and filiais
 * 
 * IMPORTANTE: Este controller assume que Database.php e AsaasFiscalInfo.php
 * já foram carregados pelo arquivo AJAX que o chama.
 */

class FiscalInfoController {
    private $asaasFiscalInfo;
    private $sefazService;
    private $conn;
    
    public function __construct() {
        try {
            // Verificar se Database está disponível ANTES de instanciar AsaasFiscalInfo
            if (!class_exists('System\\Database')) {
                throw new \Exception('System\\Database class not found. Database.php must be loaded before FiscalInfoController.');
            }
            
            // Verificar se AsaasFiscalInfo está disponível
            if (!class_exists('AsaasFiscalInfo')) {
                throw new \Exception('AsaasFiscalInfo class not found. AsaasFiscalInfo.php must be loaded before FiscalInfoController.');
            }
            
            // Agora instanciar (o construtor do AsaasFiscalInfo precisa do Database)
            $this->asaasFiscalInfo = new AsaasFiscalInfo();
            
            // Instanciar SefazService
            require_once __DIR__ . '/../model/SefazService.php';
            $this->sefazService = new SefazService();
            
            $this->conn = \System\Database::getInstance()->getConnection();
        } catch (\Exception $e) {
            error_log('FiscalInfoController constructor error: ' . $e->getMessage());
            error_log('Stack trace: ' . $e->getTraceAsString());
            throw $e;
        } catch (\Error $e) {
            error_log('FiscalInfoController constructor fatal error: ' . $e->getMessage());
            error_log('Stack trace: ' . $e->getTraceAsString());
            throw $e;
        }
    }
    
    /**
     * Create or update fiscal information
     */
    public function createOrUpdateFiscalInfo() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }
        
        $data = json_decode(file_get_contents('php://input'), true);
        
        $required_fields = ['tenant_id', 'cnpj', 'razao_social', 'endereco', 'municipal_service_id', 'municipal_service_code'];
        foreach ($required_fields as $field) {
            if (!isset($data[$field])) {
                http_response_code(400);
                echo json_encode(['error' => "Field '{$field}' is required"]);
                return;
            }
        }
        
        // Validate CNPJ
        if (!$this->asaasFiscalInfo->validateCNPJ($data['cnpj'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid CNPJ format']);
            return;
        }
        
        $tenant_id = $data['tenant_id'];
        $filial_id = $data['filial_id'] ?? null;
        
        // Prepare fiscal data
        $fiscal_data = [
            'cnpj' => $data['cnpj'],
            'razao_social' => $data['razao_social'],
            'nome_fantasia' => $data['nome_fantasia'] ?? null,
            'inscricao_estadual' => $data['inscricao_estadual'] ?? null,
            'inscricao_municipal' => $data['inscricao_municipal'] ?? null,
            'endereco' => $data['endereco'],
            'contato' => $data['contato'] ?? [],
            'regime_tributario' => $data['regime_tributario'] ?? null,
            'optante_simples_nacional' => $data['optante_simples_nacional'] ?? false,
            'municipal_service_id' => $data['municipal_service_id'],
            'municipal_service_code' => $data['municipal_service_code'],
            'municipal_service_name' => $data['municipal_service_name'] ?? null,
            'nbs_codes' => $data['nbs_codes'] ?? []
        ];
        
        $result = $this->asaasFiscalInfo->createOrUpdateFiscalInfo($tenant_id, $filial_id, $fiscal_data);
        
        header('Content-Type: application/json');
        echo json_encode($result);
    }
    
    /**
     * Get fiscal information
     */
    public function getFiscalInfo() {
        $tenant_id = $_GET['tenant_id'] ?? null;
        $filial_id = $_GET['filial_id'] ?? null;
        $source = $_GET['source'] ?? 'db'; // 'db' or 'asaas'
        
        if (!$tenant_id) {
            http_response_code(400);
            echo json_encode(['error' => 'tenant_id is required']);
            return;
        }
        
        if ($source === 'asaas') {
            $result = $this->asaasFiscalInfo->getFiscalInfo($tenant_id, $filial_id);
        } else {
            $fiscal_info = $this->asaasFiscalInfo->getFiscalInfoFromDb($tenant_id, $filial_id);

            // Mescla campos SEFAZ (csc, ambiente, proxima_nota, certificado...) na resposta
            $sefaz_config = $this->sefazService->getSefazConfig((int)$tenant_id, $filial_id ? (int)$filial_id : null);
            if ($sefaz_config) {
                $sefaz_fields = [
                    'ambiente'                => $sefaz_config['ambiente']                ?? null,
                    'regime_tributario'       => $sefaz_config['regime_tributario']       ?? null,
                    'csc'                     => $sefaz_config['csc']                     ?? null,
                    'csc_id'                  => $sefaz_config['csc_id']                  ?? null,
                    'proxima_nota'            => $sefaz_config['proxima_nota']            ?? null,
                    'serie'                   => $sefaz_config['serie']                   ?? null,
                    'certificado_vencimento'  => $sefaz_config['certificado_vencimento']  ?? null,
                    'contador_email'          => $sefaz_config['contador_email']          ?? null,
                    'contador_frequencia'     => $sefaz_config['contador_frequencia']     ?? null,
                    'smtp_host'               => $sefaz_config['smtp_host']               ?? null,
                    'smtp_port'               => $sefaz_config['smtp_port']               ?? null,
                    'smtp_user'               => $sefaz_config['smtp_user']               ?? null,
                    'smtp_pass'               => $sefaz_config['smtp_pass']               ?? null,
                    'smtp_from'               => $sefaz_config['smtp_from']               ?? null,
                    'smtp_from_name'          => $sefaz_config['smtp_from_name']          ?? null,
                ];
                $fiscal_info = array_merge($fiscal_info ?? [], array_filter($sefaz_fields, fn($v) => $v !== null));
            }

            if ($fiscal_info) {
                $result = [
                    'success' => true,
                    'data' => $fiscal_info
                ];
            } else {
                $result = [
                    'success' => false,
                    'error' => 'Fiscal information not found'
                ];
            }
        }
        
        header('Content-Type: application/json');
        echo json_encode($result);
    }
    
    /**
     * List municipal options
     */
    public function listMunicipalOptions() {
        $tenant_id = $_GET['tenant_id'] ?? null;
        $filial_id = $_GET['filial_id'] ?? null;
        
        if (!$tenant_id) {
            http_response_code(400);
            echo json_encode(['error' => 'tenant_id is required']);
            return;
        }
        
        $result = $this->asaasFiscalInfo->listMunicipalOptions($tenant_id, $filial_id);
        
        header('Content-Type: application/json');
        echo json_encode($result);
    }
    
    /**
     * List municipal services
     */
    public function listMunicipalServices() {
        $tenant_id = $_GET['tenant_id'] ?? null;
        $filial_id = $_GET['filial_id'] ?? null;
        $municipality_id = $_GET['municipality_id'] ?? null;
        
        if (!$tenant_id) {
            http_response_code(400);
            echo json_encode(['error' => 'tenant_id is required']);
            return;
        }
        
        $result = $this->asaasFiscalInfo->listMunicipalServices($tenant_id, $filial_id, $municipality_id);
        
        header('Content-Type: application/json');
        echo json_encode($result);
    }
    
    /**
     * List NBS codes
     */
    public function listNBSCodes() {
        $tenant_id = $_GET['tenant_id'] ?? null;
        $filial_id = $_GET['filial_id'] ?? null;
        
        if (!$tenant_id) {
            http_response_code(400);
            echo json_encode(['error' => 'tenant_id is required']);
            return;
        }
        
        $result = $this->asaasFiscalInfo->listNBSCodes($tenant_id, $filial_id);
        
        header('Content-Type: application/json');
        echo json_encode($result);
    }
    
    /**
     * Configure invoice issuer portal
     */
    public function configureIssuerPortal() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }
        
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (!isset($data['tenant_id']) || !isset($data['municipal_service_id']) || !isset($data['municipal_service_code'])) {
            http_response_code(400);
            echo json_encode(['error' => 'tenant_id, municipal_service_id and municipal_service_code are required']);
            return;
        }
        
        $tenant_id = $data['tenant_id'];
        $filial_id = $data['filial_id'] ?? null;
        
        $portal_data = [
            'municipal_service_id' => $data['municipal_service_id'],
            'municipal_service_code' => $data['municipal_service_code'],
            'municipal_service_name' => $data['municipal_service_name'] ?? null,
            'nbs_codes' => $data['nbs_codes'] ?? []
        ];
        
        $result = $this->asaasFiscalInfo->configureIssuerPortal($tenant_id, $filial_id, $portal_data);
        
        header('Content-Type: application/json');
        echo json_encode($result);
    }
    
    /**
     * Validate CNPJ
     */
    public function validateCNPJ() {
        $cnpj = $_GET['cnpj'] ?? null;
        
        if (!$cnpj) {
            http_response_code(400);
            echo json_encode(['error' => 'cnpj is required']);
            return;
        }
        
        $is_valid = $this->asaasFiscalInfo->validateCNPJ($cnpj);
        
        echo json_encode([
            'success' => true,
            'valid' => $is_valid,
            'cnpj' => $cnpj
        ]);
    }
    
    /**
     * Get fiscal information statistics
     */
    public function getFiscalStats() {
        $tenant_id = $_GET['tenant_id'] ?? null;
        
        if (!$tenant_id) {
            http_response_code(400);
            echo json_encode(['error' => 'tenant_id is required']);
            return;
        }
        
        $query = "SELECT 
                    COUNT(*) as total_fiscal_info,
                    COUNT(CASE WHEN asaas_sync_status = 'synced' THEN 1 END) as synced,
                    COUNT(CASE WHEN asaas_sync_status = 'pending' THEN 1 END) as pending,
                    COUNT(CASE WHEN asaas_sync_status = 'error' THEN 1 END) as error,
                    COUNT(CASE WHEN active = true THEN 1 END) as active
                  FROM informacoes_fiscais 
                  WHERE tenant_id = ?";
        
        $stmt = $this->conn->prepare($query);
        $stmt->execute([$tenant_id]);
        $stats = $stmt->fetch(\PDO::FETCH_ASSOC);
        
        if ($stats) {
            echo json_encode([
                'success' => true,
                'data' => $stats
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'error' => 'Failed to get statistics'
            ]);
        }
    }
    
    /**
     * Deactivate fiscal information
     */
    public function deactivateFiscalInfo() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }
        
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (!isset($data['tenant_id']) || !isset($data['fiscal_info_id'])) {
            http_response_code(400);
            echo json_encode(['error' => 'tenant_id and fiscal_info_id are required']);
            return;
        }
        
        $tenant_id = $data['tenant_id'];
        $fiscal_info_id = $data['fiscal_info_id'];
        
        $query = "UPDATE informacoes_fiscais 
                  SET active = false, updated_at = CURRENT_TIMESTAMP 
                  WHERE id = ? AND tenant_id = ?";
        
        $stmt = $this->conn->prepare($query);
        $result = $stmt->execute([$fiscal_info_id, $tenant_id]);
        
        if ($result) {
            echo json_encode([
                'success' => true,
                'message' => 'Fiscal information deactivated successfully'
            ]);
        } else {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error' => 'Failed to deactivate fiscal information'
            ]);
        }
    }
    
    /**
     * Process digital certificate upload
     */
    public function processarCertificado() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            return;
        }
        
        if (!isset($_FILES['certificado']) || !isset($_POST['senha'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Certificado e senha são obrigatórios']);
            return;
        }
        
        try {
            $pfxContent = file_get_contents($_FILES['certificado']['tmp_name']);
            $password = $_POST['senha'];
            $tenantId = $_POST['tenant_id'];
            
            $dados = $this->sefazService->extrairDadosCertificado($pfxContent, $password, $tenantId);
            
            echo json_encode([
                'success' => true,
                'dados' => $dados
            ]);
        } catch (\Exception $e) {
            echo json_encode([
                'success' => false,
                'error' => $e->getMessage()
            ]);
        }
    }
    
    /**
     * Save SEFAZ configuration
     */
    public function salvarConfigSefaz() {
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (!$data || !isset($data['tenant_id']) || !isset($data['cnpj'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Dados inválidos']);
            return;
        }
        
        try {
            $result = $this->sefazService->salvarConfigSefaz($data);
            echo json_encode(['success' => true]);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }
    
    /**
     * Test connection to SEFAZ
     */
    public function testarStatusSefaz() {
        $tenant_id = $_GET['tenant_id'] ?? null;
        
        if (!$tenant_id) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'tenant_id is required']);
            return;
        }
        
        try {
            $result = $this->sefazService->testarStatusSefaz($tenant_id);
            echo json_encode($result);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }
    
    /**
     * Retorna itens do pedido para preview no modal NFC-e
     */
    public function getItensPedido() {
        $pedido_id = $_GET['pedido_id'] ?? null;
        $tenant_id = $_SESSION['tenant_id'] ?? null;
        $modo      = $_GET['modo'] ?? 'detalhado';
        $descricao = $_GET['descricao'] ?? '';

        if (!$pedido_id || !$tenant_id) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'pedido_id obrigatório']);
            return;
        }

        try {
            $itens = $this->sefazService->getItensPedido($pedido_id, $tenant_id, $modo, $descricao);
            echo json_encode(['success' => true, 'itens' => $itens]);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * List NFC-e notes for the current tenant (used in financeiro tab)
     */
    public function listarNotas() {
        $tenantId = $_SESSION['tenant_id'] ?? null;
        if (!$tenantId) { echo json_encode(['success'=>false,'error'=>'Sessão inválida']); return; }

        $stmt = $this->conn->prepare(
            "SELECT id, pedido_id, numero_nota, serie_nota, chave_acesso, status,
                    valor_total, data_emissao, documento_destinatario,
                    xml_content IS NOT NULL as tem_xml
             FROM notas_fiscais WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 100"
        );
        $stmt->execute([$tenantId]);
        $notas = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $stmtRes = $this->conn->prepare(
            "SELECT status, COUNT(*) as qtd, COALESCE(SUM(valor_total),0) as total
             FROM notas_fiscais WHERE tenant_id = ? GROUP BY status"
        );
        $stmtRes->execute([$tenantId]);
        $resumo = [];
        $totalGeral = 0;
        foreach ($stmtRes->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $resumo[$r['status']] = ['qtd' => (int)$r['qtd'], 'total' => (float)$r['total']];
            $totalGeral += (int)$r['qtd'];
        }

        // 'total' é o total real de notas (todos os status), não o tamanho da amostra de 100 exibida na tela
        echo json_encode(['success'=>true, 'notas'=>$notas, 'resumo'=>$resumo, 'total'=>$totalGeral]);
    }

    /**
     * Monta a cláusula WHERE + params a partir dos filtros de período recebidos por GET.
     * Aceita tanto um mês único (mes=YYYY-MM) quanto um intervalo livre (data_inicio/data_fim=YYYY-MM-DD).
     */
    private function filtrosPeriodoNotas($tenantId) {
        $mes        = $_GET['mes']         ?? null;
        $status     = $_GET['status']      ?? 'all';
        $dataInicio = $_GET['data_inicio'] ?? null;
        $dataFim    = $_GET['data_fim']    ?? null;

        $where  = "tenant_id = ?";
        $params = [$tenantId];

        if ($status !== 'all') {
            $where   .= " AND status = ?";
            $params[] = $status;
        }
        if ($dataInicio && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataInicio)) {
            $where   .= " AND data_emissao >= ?";
            $params[] = $dataInicio . ' 00:00:00';
        }
        if ($dataFim && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataFim)) {
            $where   .= " AND data_emissao <= ?";
            $params[] = $dataFim . ' 23:59:59';
        }
        if (!$dataInicio && !$dataFim && $mes && preg_match('/^\d{4}-\d{2}$/', $mes)) {
            $where   .= " AND TO_CHAR(data_emissao, 'YYYY-MM') = ?";
            $params[] = $mes;
        }

        return [$where, $params];
    }

    /**
     * Exporta TODAS as notas do período filtrado em CSV (sem se limitar
     * ao que está carregado/paginado na tela).
     */
    public function exportCsv() {
        $tenantId = $_SESSION['tenant_id'] ?? null;
        if (!$tenantId) { http_response_code(401); echo 'Sessão inválida'; return; }

        [$where, $params] = $this->filtrosPeriodoNotas($tenantId);

        $stmt = $this->conn->prepare(
            "SELECT numero_nota, serie_nota, pedido_id, documento_destinatario,
                    valor_total, status, data_emissao, chave_acesso
             FROM notas_fiscais WHERE {$where} ORDER BY data_emissao ASC"
        );
        $stmt->execute($params);
        $notas = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $lines = ['"Nº Nota";"Série";"Pedido";"Doc. Destinatário";"Valor (R$)";"Status";"Data Emissão";"Chave de Acesso"'];
        foreach ($notas as $n) {
            $statusLabel = $n['status'] === 'issued' ? 'Autorizada' : ($n['status'] === 'cancelled' ? 'Cancelada' : $n['status']);
            $valor = number_format((float)$n['valor_total'], 2, ',', '.');
            $data  = $n['data_emissao'] ? date('d/m/Y H:i', strtotime($n['data_emissao'])) : '';
            $lines[] = implode(';', array_map(
                fn($v) => '"' . str_replace('"', '""', (string)$v) . '"',
                [$n['numero_nota']??'', $n['serie_nota']??'1', $n['pedido_id']??'',
                 $n['documento_destinatario']??'', $valor, $statusLabel, $data, $n['chave_acesso']??'']
            ));
        }
        $csv = "\xEF\xBB\xBF" . implode("\r\n", $lines);

        $filename = 'notas_fiscais_nfce_' . date('Ymd') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($csv));
        echo $csv;
    }

    /**
     * Download XML of a NFC-e note
     */
    public function downloadXml() {
        $tenantId = $_SESSION['tenant_id'] ?? null;
        $notaId   = $_GET['nota_id'] ?? null;
        if (!$tenantId || !$notaId) { http_response_code(400); echo 'Parâmetros inválidos'; return; }

        $stmt = $this->conn->prepare(
            "SELECT xml_content, numero_nota, chave_acesso FROM notas_fiscais WHERE id = ? AND tenant_id = ?"
        );
        $stmt->execute([$notaId, $tenantId]);
        $nota = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$nota || !$nota['xml_content']) { http_response_code(404); echo 'XML não encontrado'; return; }

        $filename = 'nfce_' . ($nota['numero_nota'] ?? $notaId) . '.xml';
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $nota['xml_content'];
    }

    /**
     * Download all XMLs as a ZIP file (for accountant)
     */
    public function downloadXmlsZip() {
        $tenantId = $_SESSION['tenant_id'] ?? null;
        if (!$tenantId) { http_response_code(401); echo 'Sessão inválida'; return; }

        // Filtros aceitos: mes=YYYY-MM (mês único), ou data_inicio/data_fim=YYYY-MM-DD (período livre),
        // além de status=issued|cancelled|all
        [$where, $params] = $this->filtrosPeriodoNotas($tenantId);
        $where .= " AND xml_content IS NOT NULL";
        $mes = $_GET['mes'] ?? null;

        $stmt = $this->conn->prepare(
            "SELECT numero_nota, serie_nota, chave_acesso, xml_content, data_emissao
             FROM notas_fiscais WHERE {$where} ORDER BY data_emissao ASC"
        );
        $stmt->execute($params);
        $notas = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (!$notas) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Nenhum XML encontrado para os filtros informados.']);
            return;
        }

        $tmpZip  = tempnam(sys_get_temp_dir(), 'nfce_') . '.zip';
        $zip     = new \ZipArchive();
        $zip->open($tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        foreach ($notas as $nota) {
            $num   = str_pad($nota['numero_nota'] ?? '0', 9, '0', STR_PAD_LEFT);
            $serie = str_pad($nota['serie_nota'] ?? '1', 3, '0', STR_PAD_LEFT);
            $chave = $nota['chave_acesso'] ?? 'sem_chave';
            $name  = "nfce_serie{$serie}_num{$num}_{$chave}.xml";
            $zip->addFromString($name, $nota['xml_content']);
        }

        $zip->close();

        $label    = $mes ? "_$mes" : '';
        $filename = "nfce_xmls{$label}_" . date('Ymd') . '.zip';

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($tmpZip));
        readfile($tmpZip);
        @unlink($tmpZip);
    }

    /**
     * List notes for a specific pedido (used in FecharPedido)
     */
    public function getNotasPedido() {
        $tenantId = $_SESSION['tenant_id'] ?? null;
        $pedidoId = $_GET['pedido_id'] ?? null;
        if (!$tenantId || !$pedidoId) { echo json_encode(['success'=>false,'error'=>'Parâmetros inválidos']); return; }

        $stmt = $this->conn->prepare(
            "SELECT id, numero_nota, serie_nota, chave_acesso, status, valor_total, data_emissao,
                    xml_content IS NOT NULL as tem_xml
             FROM notas_fiscais WHERE tenant_id = ? AND pedido_id = ? ORDER BY created_at DESC"
        );
        $stmt->execute([$tenantId, $pedidoId]);
        $notas = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        echo json_encode(['success'=>true, 'notas'=>$notas]);
    }

    /**
     * Envia relatório NFC-e para o contador manualmente (via POST ou cron)
     */
    public function enviarRelatorioContador() {
        $data     = json_decode(file_get_contents('php://input'), true) ?? [];
        $tenantId = (int)($_SESSION['tenant_id'] ?? $data['tenant_id'] ?? 0);
        if (!$tenantId) { echo json_encode(['success'=>false,'error'=>'tenant_id inválido']); return; }

        try {
            // Inclui e executa o script de cron apontando para este tenant
            ob_start();
            $_GET['tenant_id_override'] = $tenantId;
            $_GET['modo_manual']        = '1';
            // Período livre selecionado na tela (opcional): envia exatamente o
            // intervalo escolhido pelo usuário, em vez do período automático mensal/semanal.
            if (!empty($data['data_inicio']) && !empty($data['data_fim'])) {
                $_GET['data_inicio'] = $data['data_inicio'];
                $_GET['data_fim']    = $data['data_fim'];
            }
            require __DIR__ . '/../cron/enviar_relatorio_contador.php';
            $output = ob_get_clean();

            if (str_contains($output, '[OK]')) {
                echo json_encode(['success'=>true, 'message'=>'Relatório enviado com sucesso!']);
            } elseif (str_contains($output, 'sem notas') || str_contains($output, 'Pulando')) {
                echo json_encode(['success'=>false, 'error'=>'Nenhuma nota encontrada no período ou e-mail já enviado para este período.']);
            } elseif (str_contains($output, 'Nenhum tenant') || str_contains($output, 'sem e-mail') || str_contains($output, 'sem email')) {
                echo json_encode(['success'=>false, 'error'=>'E-mail do contador não configurado. Salve a configuração SEFAZ antes de enviar.']);
            } else {
                echo json_encode(['success'=>false, 'error'=>trim($output) ?: 'Verifique as configurações de SMTP.']);
            }
        } catch (\Throwable $e) {
            echo json_encode(['success'=>false, 'error'=>$e->getMessage()]);
        }
    }

    /**
     * Cancela NFC-e
     */
    public function cancelarNfce() {
        $tenantId = $_SESSION['tenant_id'] ?? null;
        $data     = json_decode(file_get_contents('php://input'), true) ?? [];
        $notaId   = (int)($data['nota_id'] ?? 0);
        $xJust    = trim($data['xJust'] ?? '');

        if (!$tenantId || !$notaId) {
            echo json_encode(['success' => false, 'error' => 'Parâmetros inválidos']); return;
        }

        try {
            $result = $this->sefazService->cancelarNfce($notaId, $tenantId, $xJust);
            echo json_encode($result);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Print NFC-e DANFE (returns HTML)
     */
    public function imprimirNfce() {
        $tenantId = $_SESSION['tenant_id'] ?? null;
        $notaId   = $_GET['nota_id'] ?? null;

        if (!$tenantId || !$notaId) {
            header('Content-Type: text/html; charset=UTF-8');
            echo '<p>Parâmetros inválidos.</p>';
            exit;
        }

        $stmt = $this->conn->prepare(
            "SELECT id, numero_nota, serie_nota, chave_acesso, status, valor_total,
                    data_emissao, documento_destinatario, xml_content
             FROM notas_fiscais WHERE id = ? AND tenant_id = ? AND xml_content IS NOT NULL"
        );
        $stmt->execute([$notaId, $tenantId]);
        $nota = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$nota) {
            header('Content-Type: text/html; charset=UTF-8');
            echo '<p>Nota não encontrada ou sem XML.</p>';
            exit;
        }

        // Parse XML (strip namespace to simplify xpath)
        $xmlStr = preg_replace('/\s+xmlns[^"]*"[^"]*"/', '', $nota['xml_content']);
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlStr);
        if (!$xml) {
            header('Content-Type: text/html; charset=UTF-8');
            echo '<p>XML inválido.</p>';
            exit;
        }

        // Navigate to nfeProc or directly to NFe
        $nfe  = $xml->NFe ?? $xml;
        $inf  = $nfe->infNFe ?? new \SimpleXMLElement('<empty/>');
        $prot = $xml->protNFe->infProt ?? null;
        $supl = $nfe->infNFeSupl ?? null;

        // Emitente
        $emit    = $inf->emit ?? new \SimpleXMLElement('<e/>');
        $ender   = $emit->enderEmit ?? new \SimpleXMLElement('<e/>');
        $emitNome = (string)($emit->xNome ?? '');
        $emitFant = (string)($emit->xFant ?? '');
        $emitCnpj = (string)($emit->CNPJ ?? '');
        $emitCnpjFmt = preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $emitCnpj);
        $enderStr = trim(implode(', ', array_filter([
            (string)($ender->xLgr ?? ''), (string)($ender->nro ?? ''),
            (string)($ender->xBairro ?? ''), (string)($ender->xMun ?? ''),
            (string)($ender->UF ?? ''),
        ])));

        // Destinatário (opcional)
        $dest    = $inf->dest ?? null;
        $destDoc = $dest ? ((string)($dest->CPF ?? '') ?: (string)($dest->CNPJ ?? '')) : '';
        $destNome= $dest ? (string)($dest->xNome ?? '') : '';

        // Itens
        $itens = [];
        foreach ($inf->det ?? [] as $det) {
            $prod = $det->prod ?? new \SimpleXMLElement('<p/>');
            $itens[] = [
                'xProd'   => (string)($prod->xProd ?? ''),
                'qCom'    => (float)($prod->qCom ?? 0),
                'vUnCom'  => (float)($prod->vUnCom ?? 0),
                'vProd'   => (float)($prod->vProd ?? 0),
            ];
        }

        // Totais
        $icmsTot  = $inf->total->ICMSTot ?? new \SimpleXMLElement('<t/>');
        $vNF      = (float)($icmsTot->vNF ?? $nota['valor_total']);

        // Forma de pagamento
        $pagDet = $inf->pag->detPag ?? null;
        $pagDesc = '';
        if ($pagDet) {
            $tPag = (string)($pagDet->tPag ?? '');
            $tPagMap = ['01'=>'Dinheiro','02'=>'Cheque','03'=>'Cartão Crédito','04'=>'Cartão Débito',
                        '05'=>'Crédito Loja','10'=>'Vale Alimentação','11'=>'Vale Refeição',
                        '12'=>'Vale Presente','13'=>'Vale Combustível','15'=>'Boleto','99'=>'Outros'];
            $pagDesc = $tPagMap[$tPag] ?? $tPag;
        }

        // QR Code e protocolo
        $qrUrl   = (string)($supl->qrCode ?? '');
        $nProt   = $prot ? (string)($prot->nProt ?? '') : '';
        $dhRec   = $prot ? (string)($prot->dhRecbto ?? '') : '';
        $chave   = $nota['chave_acesso'] ?? '';
        $nNF     = $nota['numero_nota'] ?? '';
        $serie   = $nota['serie_nota'] ?? '1';
        $dhEmi   = $nota['data_emissao']
            ? (new \DateTime($nota['data_emissao']))->format('d/m/Y H:i:s')
            : '';

        // Generate QR code image
        $qrDataUri = '';
        if ($qrUrl && class_exists('\Endroid\QrCode\QrCode')) {
            try {
                @ini_set('display_errors', '0');
                $qrCode = new \Endroid\QrCode\QrCode($qrUrl);
                $qrCode->setSize(160);
                $qrCode->setMargin(4);
                $writer = new \Endroid\QrCode\Writer\PngWriter();
                $qrDataUri = @$writer->writeDataUri($qrCode);
            } catch (\Throwable $e) {
                error_log('QR code gen error: ' . $e->getMessage());
            }
        }

        // Output HTML
        header('Content-Type: text/html; charset=UTF-8');
        ob_end_clean();
        ?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<title>DANFE NFC-e Nº <?= htmlspecialchars($nNF) ?></title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Courier New', monospace; font-size: 10px; color: #000; background: #fff; }
.receipt { width: 80mm; margin: 0 auto; padding: 4mm; }
h1 { font-size: 13px; font-weight: bold; text-align: center; }
h2 { font-size: 11px; font-weight: bold; text-align: center; }
.center { text-align: center; }
.right { text-align: right; }
hr { border: none; border-top: 1px dashed #000; margin: 3px 0; }
table { width: 100%; border-collapse: collapse; }
th { font-size: 9px; text-align: left; font-weight: bold; border-bottom: 1px solid #000; padding: 1px 0; }
td { font-size: 9px; padding: 1px 0; vertical-align: top; }
.td-right { text-align: right; }
.total-row td { font-weight: bold; font-size: 11px; border-top: 1px solid #000; padding-top: 2px; }
.chave { font-size: 7.5px; word-break: break-all; text-align: center; letter-spacing: 0.5px; }
.qr { text-align: center; margin: 4px 0; }
.qr img { width: 120px; height: 120px; }
.section-title { font-weight: bold; font-size: 9px; margin: 3px 0 1px; }
@media print {
    body { margin: 0; }
    .no-print { display: none; }
    @page { margin: 0; size: 80mm auto; }
}
</style>
</head>
<body>
<div class="receipt">
    <h1><?= htmlspecialchars($emitNome) ?></h1>
    <?php if ($emitFant && $emitFant !== $emitNome): ?>
    <div class="center"><?= htmlspecialchars($emitFant) ?></div>
    <?php endif; ?>
    <div class="center">CNPJ: <?= htmlspecialchars($emitCnpjFmt) ?></div>
    <div class="center"><?= htmlspecialchars($enderStr) ?></div>
    <hr>
    <h2>NOTA FISCAL DO CONSUMIDOR ELETRÔNICA</h2>
    <div class="center">Nº <?= str_pad($nNF, 9, '0', STR_PAD_LEFT) ?> &bull; Série <?= htmlspecialchars($serie) ?></div>
    <div class="center"><?= htmlspecialchars($dhEmi) ?></div>
    <hr>

    <?php if ($itens): ?>
    <div class="section-title">ITENS</div>
    <table>
        <thead><tr><th style="width:50%">DESCRIÇÃO</th><th class="td-right">QTD</th><th class="td-right">UNIT</th><th class="td-right">TOTAL</th></tr></thead>
        <tbody>
        <?php foreach ($itens as $item): ?>
        <tr>
            <td><?= htmlspecialchars(strtoupper($item['xProd'])) ?></td>
            <td class="td-right"><?= number_format($item['qCom'], 0) ?></td>
            <td class="td-right"><?= number_format($item['vUnCom'], 2, ',', '.') ?></td>
            <td class="td-right"><?= number_format($item['vProd'], 2, ',', '.') ?></td>
        </tr>
        <?php endforeach; ?>
        <tr class="total-row"><td colspan="3">TOTAL</td><td class="td-right">R$&nbsp;<?= number_format($vNF, 2, ',', '.') ?></td></tr>
        </tbody>
    </table>
    <hr>
    <?php endif; ?>

    <?php if ($pagDesc): ?>
    <div><strong>Forma de Pag.:</strong> <?= htmlspecialchars($pagDesc) ?></div>
    <?php endif; ?>

    <?php if ($destNome || $destDoc): ?>
    <hr>
    <div class="section-title">CONSUMIDOR</div>
    <?php if ($destNome): ?><div><?= htmlspecialchars($destNome) ?></div><?php endif; ?>
    <?php if ($destDoc): ?><div>Doc: <?= htmlspecialchars($destDoc) ?></div><?php endif; ?>
    <?php endif; ?>

    <hr>
    <?php if ($qrDataUri): ?>
    <div class="qr"><img src="<?= $qrDataUri ?>" alt="QR Code NFC-e"></div>
    <div class="chave"><?= chunk_split($chave, 11, ' ') ?></div>
    <?php else: ?>
    <div class="chave"><?= chunk_split($chave, 11, ' ') ?></div>
    <?php endif; ?>

    <?php if ($nProt): ?>
    <hr>
    <div class="center"><strong>AUTORIZAÇÃO DE USO</strong></div>
    <div class="center">Protocolo: <?= htmlspecialchars($nProt) ?></div>
    <?php if ($dhRec): ?>
    <div class="center"><?= htmlspecialchars((new \DateTime($dhRec))->format('d/m/Y H:i:s')) ?></div>
    <?php endif; ?>
    <?php endif; ?>

    <hr>
    <div class="center no-print" style="margin-top:6px">
        <button onclick="window.print()" style="padding:4px 12px;cursor:pointer">🖨️ Imprimir</button>
        <button onclick="window.close()" style="padding:4px 12px;cursor:pointer;margin-left:6px">✕ Fechar</button>
    </div>
</div>
<script>
window.addEventListener('load', function() {
    // Small delay to ensure images (QR) load before print
    setTimeout(function() { window.print(); }, 600);
});
</script>
</body>
</html>
<?php
        exit;
    }

    /**
     * Emit NFC-e
     */
    public function emitirNfce() {
        $tenant_id = $_SESSION['tenant_id'] ?? null;

        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $pedido_id = $data['pedido_id'] ?? ($_GET['pedido_id'] ?? null);

        if (!$pedido_id || !$tenant_id) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'pedido_id e sessão obrigatórios']);
            return;
        }

        $opcoes = [
            'cpf_cnpj'       => $data['cpf_cnpj']       ?? null,
            'modo'           => $data['modo']            ?? 'detalhado',
            'descricao'      => $data['descricao']       ?? '',
            'itens_override' => $data['itens_override']  ?? null,
        ];

        try {
            $result = $this->sefazService->emitirNfce($pedido_id, $tenant_id, $opcoes);
            echo json_encode($result);
        } catch (\Exception $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }
}
