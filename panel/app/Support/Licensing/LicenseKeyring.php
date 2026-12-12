<?php

namespace App\Support\Licensing;

use InvalidArgumentException;

/**
 * The Ed25519 public keys used to verify offline license tokens. The default
 * kid is operator-1; tests may inject their own ephemeral keys.
 */
final class LicenseKeyring
{
    public const string DEFAULT_KID = 'operator-1';

    private const array TRUSTED = [
        self::DEFAULT_KID => '31ae395bc7b06803da642cacb389b2141a24cab36c4bf2f52873b22744a1422a',
    ];

    /** @var array<string, string> */
    private readonly array $keys;

    /**
     * @param  array<string, string>  $keys  kid => hex-encoded Ed25519 public key
     */
    public function __construct(array $keys = [])
    {
        if ($keys === []) {
            $keys = self::TRUSTED;
        }

        $normalized = [];
        foreach ($keys as $kid => $key) {
            $kid = (string) $kid;

            if (preg_match('/^[a-z0-9-]{1,32}$/', $kid) !== 1 || preg_match('/^[0-9a-fA-F]{64}$/', $key) !== 1) {
                throw new InvalidArgumentException('A license keyring entry needs a lowercase kid and a 64-character hex public key.');
            }

            $normalized[$kid] = strtolower($key);
        }

        $this->keys = $normalized;
    }

    public function publicKey(string $kid): ?string
    {
        return $this->keys[$kid] ?? null;
    }

    /** @return array<string, string> */
    public function keys(): array
    {
        return $this->keys;
    }
}
