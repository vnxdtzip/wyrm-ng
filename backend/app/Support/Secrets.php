<?php

namespace App\Support;

/**
 * Generation and hashing of high-entropy secrets.
 *
 * These secrets are random (≥ 190 bits), so a fast hash (SHA-256) is enough to
 * store them: unlike passwords they cannot be brute-forced from the hash.
 */
final class Secrets
{
    /**
     * Individual device credential: 256 random bits, base64url without padding (43 chars).
     */
    public static function deviceSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private const LOWER = 'abcdefghijkmnopqrstuvwxyz';   // no "l": easy to confuse with "1"

    private const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';    // no "I", "O"

    private const DIGITS = '23456789';                   // no "0", "1"

    /**
     * Proxy account password (spec §6.1): CSPRNG, at least one lowercase,
     * uppercase and digit (and symbol when enabled), in random positions.
     * Look-alike characters are left out because the password is often typed.
     * Default alphabet is alphanumeric; symbols come from config and need no
     * escaping in user:pass@host proxy URLs.
     */
    public static function proxyPassword(int $length, bool $withSymbols = false): string
    {
        $sets = [self::LOWER, self::UPPER, self::DIGITS];
        if ($withSymbols) {
            $sets[] = (string) config('rg.proxy.password_symbols');
        }
        $length = max($length, count($sets));
        $alphabet = implode('', $sets);

        $chars = array_map(fn (string $set) => $set[random_int(0, strlen($set) - 1)], $sets);
        while (count($chars) < $length) {
            $chars[] = $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        // Fisher–Yates with random_int, so the required characters land anywhere.
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * Proxy username candidate: prefix + lowercase letters and digits. The
     * caller checks uniqueness (the column is also UNIQUE).
     */
    public static function proxyUsername(string $prefix, int $length): string
    {
        $alphabet = self::LOWER.self::DIGITS;
        $out = $prefix;
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }
}
