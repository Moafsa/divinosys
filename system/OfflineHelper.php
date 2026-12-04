<?php

namespace System;

/**
 * Pedidos criados sem internet no desktop: cada pedido leva um identificador único (client_uuid),
 * assim reenviar o mesmo pedido nunca cria duplicado.
 */
class OfflineHelper
{
    private static $ok = false;

    public static function garantirColunaClientUuid($db): void
    {
        if (self::$ok) {
            return;
        }
        $existe = $db->fetch(
            "SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'pedido' AND column_name = 'client_uuid'"
        );
        if (!$existe) {
            $db->query("ALTER TABLE pedido ADD COLUMN IF NOT EXISTS client_uuid VARCHAR(64)");
            $db->query("CREATE UNIQUE INDEX IF NOT EXISTS idx_pedido_client_uuid ON pedido (tenant_id, client_uuid) WHERE client_uuid IS NOT NULL");
        }
        self::$ok = true;
    }

    public static function uuidValido($uuid): string
    {
        $uuid = trim((string)$uuid);
        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $uuid) ? $uuid : '';
    }

    public static function pedidoPorUuid($db, $tenantId, string $uuid)
    {
        return $db->fetch("SELECT * FROM pedido WHERE tenant_id = ? AND client_uuid = ?", [$tenantId, $uuid]) ?: null;
    }
}
