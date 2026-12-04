<?php

namespace System\WhatsApp;

class CustomerProfileHelper
{
    public static function findByPhone($db, string $phone): ?array
    {
        $variacoes = TelefoneHelper::getVariacoes($phone);
        if (empty($variacoes)) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($variacoes), '?'));

        $global = $db->fetch(
            "SELECT id, nome, telefone, email, cpf
             FROM usuarios_globais
             WHERE REGEXP_REPLACE(COALESCE(telefone, ''), '[^0-9]', '', 'g') IN ({$placeholders})
             ORDER BY id DESC
             LIMIT 1",
            $variacoes
        );

        if ($global) {
            return [
                'id' => (int) $global['id'],
                'nome' => (string) ($global['nome'] ?? ''),
                'telefone' => (string) ($global['telefone'] ?? ''),
                'email' => trim((string) ($global['email'] ?? '')),
                'cpf' => preg_replace('/[^0-9]/', '', (string) ($global['cpf'] ?? '')),
                'source' => 'usuarios_globais',
            ];
        }

        return null;
    }

    public static function normalizeCpf(?string $cpf): string
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $cpf);
        return strlen($digits) === 11 ? $digits : '';
    }

    public static function normalizeEmail(?string $email): string
    {
        $email = trim((string) $email);
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }
}
