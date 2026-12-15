<?php

namespace App\Support\Licensing;

use JsonException;
use SodiumException;

/**
 * Verifies offline license tokens. A token is
 * ATHELNOS1.<kid>.<payload>.<signature>, where the last two segments are
 * canonical unpadded base64url. The signature is Ed25519 over the first three
 * segments, joined by dots.
 */
final class LicenseVerifier
{
    private const string PREFIX = 'ATHELNOS1';

    private const int MAX_TOKEN_BYTES = 4096;

    private const int SIGNATURE_BYTES = 64;

    private const int PUBLIC_KEY_BYTES = 32;

    private const array REQUIRED_FIELDS = ['v', 'product', 'license_id', 'install_id', 'seats', 'iat'];

    private const array OPTIONAL_FIELDS = ['exp', 'customer'];

    public function __construct(private readonly LicenseKeyring $keyring) {}

    /**
     * @return array{licenseId: string, installId: string, seats: int, customer: string|null, issuedAt: int, expiresAt: int|null, expired: bool}|null
     */
    public function verify(string $token, ?int $now = null): ?array
    {
        $now ??= now()->getTimestamp();

        if ($token === '' || strlen($token) > self::MAX_TOKEN_BYTES) {
            return null;
        }

        $segments = explode('.', $token);
        if (count($segments) !== 4) {
            return null;
        }

        [$prefix, $kid, $encodedPayload, $encodedSignature] = $segments;
        if ($prefix !== self::PREFIX || preg_match('/^[a-z0-9-]{1,32}$/', $kid) !== 1) {
            return null;
        }

        $payload = $this->base64UrlDecode($encodedPayload);
        $signature = $this->base64UrlDecode($encodedSignature);
        if ($payload === null || $signature === null || strlen($signature) !== self::SIGNATURE_BYTES) {
            return null;
        }

        $publicKey = $this->publicKey($kid);
        if ($publicKey === null || $publicKey === '') {
            return null;
        }

        $signed = $prefix.'.'.$kid.'.'.$encodedPayload;
        try {
            if (! sodium_crypto_sign_verify_detached($signature, $signed, $publicKey)) {
                return null;
            }
        } catch (SodiumException) {
            return null;
        }

        return $this->claims($payload, $now);
    }

    private function publicKey(string $kid): ?string
    {
        $hex = $this->keyring->publicKey($kid);
        if ($hex === null || preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
            return null;
        }

        $key = hex2bin($hex);

        return $key !== false && strlen($key) === self::PUBLIC_KEY_BYTES ? $key : null;
    }

    /**
     * @return array{licenseId: string, installId: string, seats: int, customer: string|null, issuedAt: int, expiresAt: int|null, expired: bool}|null
     */
    private function claims(string $payload, int $now): ?array
    {
        if (self::hasDuplicateKeys($payload)) {
            return null;
        }

        try {
            $decoded = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! $decoded instanceof \stdClass) {
            return null;
        }

        $data = get_object_vars($decoded);
        $allowed = [...self::REQUIRED_FIELDS, ...self::OPTIONAL_FIELDS];
        if (array_diff(array_keys($data), $allowed) !== [] || array_diff(self::REQUIRED_FIELDS, array_keys($data)) !== []) {
            return null;
        }

        $v = $data['v'] ?? null;
        $product = $data['product'] ?? null;
        $licenseId = $data['license_id'] ?? null;
        $installId = $data['install_id'] ?? null;
        $seats = $data['seats'] ?? null;
        $iat = $data['iat'] ?? null;

        if ($v !== 1 || $product !== 'athelnos') {
            return null;
        }

        if (! is_string($licenseId) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $licenseId) !== 1) {
            return null;
        }

        if (! is_string($installId) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $installId) !== 1) {
            return null;
        }

        if (! is_int($seats) || $seats < 2 || $seats > 1_000_000) {
            return null;
        }

        if (! is_int($iat) || $iat <= 0 || $iat > $now) {
            return null;
        }

        $exp = null;
        if (array_key_exists('exp', $data)) {
            $given = $data['exp'];
            if (! is_int($given) || $given <= $iat || $given > 253_402_300_799) {
                return null;
            }

            $exp = $given;
        }

        $customer = null;
        if (array_key_exists('customer', $data)) {
            $given = $data['customer'];
            if (! is_string($given)) {
                return null;
            }

            $length = strlen($given);
            if ($length < 1 || $length > 160 || trim($given) === '') {
                return null;
            }

            $customer = $given;
        }

        return [
            'licenseId' => $licenseId,
            'installId' => $installId,
            'seats' => $seats,
            'customer' => $customer,
            'issuedAt' => $iat,
            'expiresAt' => $exp,
            'expired' => $exp !== null && $exp <= $now,
        ];
    }

    private static function hasDuplicateKeys(string $json): bool
    {
        $length = strlen($json);
        $index = 0;
        /** @var list<array{object: bool, keys: array<string, true>, expectKey: bool}> $stack */
        $stack = [];

        while ($index < $length) {
            $char = $json[$index];

            if ($char === '"') {
                $start = $index++;
                while ($index < $length) {
                    if ($json[$index] === '\\') {
                        $index += 2;

                        continue;
                    }
                    if ($json[$index] === '"') {
                        $index++;
                        break;
                    }
                    $index++;
                }

                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['object'] && $stack[$top]['expectKey']) {
                    $key = json_decode(substr($json, $start, $index - $start));
                    if (! is_string($key) || array_key_exists($key, $stack[$top]['keys'])) {
                        return true;
                    }
                    $stack[$top]['keys'][$key] = true;
                    $stack[$top]['expectKey'] = false;
                }

                continue;
            }

            switch ($char) {
                case '{':
                    $stack[] = ['object' => true, 'keys' => [], 'expectKey' => true];
                    break;
                case '[':
                    $stack[] = ['object' => false, 'keys' => [], 'expectKey' => false];
                    break;
                case '}':
                case ']':
                    array_pop($stack);
                    break;
                case ',':
                    $top = count($stack) - 1;
                    if ($top >= 0 && $stack[$top]['object']) {
                        $stack[$top]['expectKey'] = true;
                    }
                    break;
                case ':':
                    $top = count($stack) - 1;
                    if ($top >= 0 && $stack[$top]['object']) {
                        $stack[$top]['expectKey'] = false;
                    }
                    break;
            }

            $index++;
        }

        return false;
    }

    private function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1 || strlen($value) % 4 === 1) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            return null;
        }

        return $this->base64UrlEncode($decoded) === $value ? $decoded : null;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
