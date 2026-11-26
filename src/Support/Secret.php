<?php

namespace Rankast\Connector\Support;

use Illuminate\Support\Str;

/**
 * Token e codici di abbinamento.
 *
 * Nel database resta solo un HMAC, con APP_KEY come chiave: chi legge la
 * tabella non trova niente da riusare. Il confronto è a tempo costante.
 *
 * Il codice è XXXX-XXXX-XXXX senza 0/O/1/I, così si detta al telefono.
 * L'alfabeto ha 32 caratteri e 256/32 fa 32 esatto: il modulo non sbilancia
 * nessuna lettera.
 */
class Secret
{
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    public static function equals(?string $known, ?string $given): bool
    {
        return hash_equals((string) $known, (string) $given);
    }

    public static function token(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function code(): string
    {
        $bytes = random_bytes(12);
        $code = '';

        for ($i = 0; $i < 12; $i++) {
            $code .= self::ALPHABET[ord($bytes[$i]) % 32];
        }

        return implode('-', str_split($code, 4));
    }

    /** Porta il codice nella forma XXXX-XXXX-XXXX, o null se non lo è. */
    public static function normalizeCode(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $compact = Str::upper(preg_replace('/[\s\-]+/', '', $raw) ?? '');

        if (! preg_match('/^[A-HJ-NP-Z2-9]{12}$/', $compact)) {
            return null;
        }

        return implode('-', str_split($compact, 4));
    }
}
