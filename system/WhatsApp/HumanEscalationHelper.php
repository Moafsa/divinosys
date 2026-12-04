<?php

namespace System\WhatsApp;

class HumanEscalationHelper
{
    public static function getFirstAdminPhone($db, int $tenantId, int $filialId): ?string
    {
        $admin = $db->fetch(
            "SELECT telefone FROM whatsapp_admins
             WHERE tenant_id = ? AND filial_id = ? AND COALESCE(ativo, true) = true
             ORDER BY id ASC
             LIMIT 1",
            [$tenantId, $filialId]
        );

        $phone = trim((string) ($admin['telefone'] ?? ''));
        return $phone !== '' ? $phone : null;
    }

    public static function notifyAdmin(
        $db,
        int $tenantId,
        int $filialId,
        ?int $instanceDbId,
        string $mensagem
    ): bool {
        $adminPhone = self::getFirstAdminPhone($db, $tenantId, $filialId);
        if (!$adminPhone || !$instanceDbId) {
            error_log('HumanEscalationHelper: admin ou instancia WhatsApp nao configurados.');
            return false;
        }

        require_once __DIR__ . '/WuzAPIManager.php';
        $wuzapi = new WuzAPIManager();
        $result = $wuzapi->sendMessage($instanceDbId, $adminPhone, $mensagem);

        return !empty($result['success']);
    }

    public static function escalateMissingDeliveryFee(
        $db,
        int $tenantId,
        int $filialId,
        ?int $instanceDbId,
        string $customerName,
        string $customerPhone,
        string $enderecoOuBairro
    ): array {
        $mensagemAdmin = "*Atendimento humano necessario*\n\n"
            . "Cliente: " . ($customerName ?: 'Cliente WhatsApp') . "\n"
            . "WhatsApp: " . $customerPhone . "\n"
            . "Endereco/bairro: " . $enderecoOuBairro . "\n"
            . "Motivo: taxa de entrega nao cadastrada para este bairro.\n\n"
            . "Entre em contato com o cliente para informar a taxa e concluir o pedido.";

        $notificado = self::notifyAdmin($db, $tenantId, $filialId, $instanceDbId, $mensagemAdmin);

        $msgCliente = 'Nao encontrei a taxa de entrega cadastrada para esse bairro/endereco. '
            . ($notificado
                ? 'Ja avisei nossa equipe — em instantes alguem vai te atender para confirmar o valor da entrega.'
                : 'Por favor, aguarde que nossa equipe vai te atender em breve para confirmar o valor da entrega.');

        return [
            'success' => false,
            'needs_human' => true,
            'admin_notified' => $notificado,
            'message' => $msgCliente,
            '_final_handoff_response' => $msgCliente,
        ];
    }
}
