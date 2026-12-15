<?php

use App\Support\Licensing\LicenseKeyring;
use App\Support\Licensing\LicenseRepository;
use App\Support\Licensing\LicenseStatus;
use App\Support\Licensing\LicenseVerifier;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** @return array{secret: string, public: string} */
function offlineLicenseKeypair(): array
{
    $keypair = sodium_crypto_sign_keypair();

    return [
        'secret' => sodium_crypto_sign_secretkey($keypair),
        'public' => sodium_crypto_sign_publickey($keypair),
    ];
}

function offlineLicenseBase64Url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** @param array<string, mixed> $claims */
function offlineLicenseToken(array $claims, string $secretKey, string $kid = 'operator-1'): string
{
    $payload = offlineLicenseBase64Url((string) json_encode($claims, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    $signed = 'ATHELNOS1.'.$kid.'.'.$payload;

    return $signed.'.'.offlineLicenseBase64Url(sodium_crypto_sign_detached($signed, $secretKey));
}

function offlineLicenseRawToken(string $payload, string $secretKey, string $kid = 'operator-1'): string
{
    $encoded = offlineLicenseBase64Url($payload);
    $signed = 'ATHELNOS1.'.$kid.'.'.$encoded;

    return $signed.'.'.offlineLicenseBase64Url(sodium_crypto_sign_detached($signed, $secretKey));
}

function offlineLicenseInstallId(): string
{
    return (string) DB::table('install_identity')->where('id', 1)->value('install_id');
}

/** @param array<string, mixed> $overrides */
function offlineLicenseClaims(array $overrides = []): array
{
    $now = now()->getTimestamp();

    return array_merge([
        'v' => 1,
        'product' => 'athelnos',
        'license_id' => '9f7a4b2c-3d1e-4f5a-8b6c-7d8e9f0a1b2c',
        'install_id' => offlineLicenseInstallId(),
        'seats' => 25,
        'iat' => $now - 60,
        'exp' => $now + 86_400,
        'customer' => 'Acme GmbH',
    ], $overrides);
}

/** @param array<string, string> $keys */
function offlineLicenseRepository(array $keys): LicenseRepository
{
    return new LicenseRepository(new LicenseVerifier(new LicenseKeyring($keys)));
}

/** @return array{secret: string, keys: array<string, string>} */
function offlineLicenseSigner(): array
{
    $keypair = offlineLicenseKeypair();

    return [
        'secret' => $keypair['secret'],
        'keys' => ['operator-1' => bin2hex($keypair['public'])],
    ];
}

test('a new installation is free with the two included servers', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);

    $status = $repository->status();

    expect($status)->toBeInstanceOf(LicenseStatus::class)
        ->and($status->state)->toBe(LicenseStatus::FREE)
        ->and($status->seats)->toBe(2)
        ->and($status->installId)->toBe(offlineLicenseInstallId())
        ->and($status->licenseId)->toBeNull()
        ->and($status->customer)->toBeNull()
        ->and($status->expiresAt)->toBeNull();
});

test('a signed license is stored encrypted and reported as valid', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $token = offlineLicenseToken(offlineLicenseClaims(['seats' => 40, 'customer' => 'Acme GmbH']), $signer['secret']);

    $repository->replace($token);

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::VALID)
        ->and($status->seats)->toBe(40)
        ->and($status->licenseId)->toBe('9f7a4b2c-3d1e-4f5a-8b6c-7d8e9f0a1b2c')
        ->and($status->customer)->toBe('Acme GmbH')
        ->and($status->expiresAt)->toBeInt()
        ->and(json_encode($status))->not->toContain($token);

    $row = DB::table('install_identity')->where('id', 1)->first(['license_token', 'license_updated_at']);

    expect($row)->not->toBeNull()
        ->and($row->license_token)->toBeString()
        ->and($row->license_token)->not->toBe($token)
        ->and($row->license_token)->not->toContain($token)
        ->and(Crypt::decryptString($row->license_token))->toBe($token)
        ->and($row->license_updated_at)->not->toBeNull();
});

test('a token for another installation is rejected and stored tokens are invalid', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $token = offlineLicenseToken(offlineLicenseClaims([
        'install_id' => '00000000-0000-4000-8000-000000000000',
    ]), $signer['secret']);

    expect(fn () => $repository->replace($token))->toThrow(InvalidArgumentException::class);

    DB::table('install_identity')->where('id', 1)->update([
        'license_token' => Crypt::encryptString($token),
        'license_updated_at' => now(),
    ]);

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::INVALID)
        ->and($status->seats)->toBe(2)
        ->and($status->licenseId)->toBeNull()
        ->and($status->customer)->toBeNull()
        ->and($status->expiresAt)->toBeNull();
});

test('a license signed by a different key is rejected', function () {
    $trusted = offlineLicenseSigner();
    $other = offlineLicenseSigner();
    $repository = offlineLicenseRepository($trusted['keys']);
    $token = offlineLicenseToken(offlineLicenseClaims(), $other['secret']);

    expect(fn () => $repository->replace($token))->toThrow(InvalidArgumentException::class)
        ->and($repository->status()->state)->toBe(LicenseStatus::FREE);
});

test('a tampered payload is rejected', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $token = offlineLicenseToken(offlineLicenseClaims(), $signer['secret']);
    [$prefix, $kid, , $signature] = explode('.', $token);
    $tamperedPayload = offlineLicenseBase64Url((string) json_encode(
        offlineLicenseClaims(['seats' => 999_999]),
        JSON_THROW_ON_ERROR,
    ));
    $tampered = implode('.', [$prefix, $kid, $tamperedPayload, $signature]);

    expect(fn () => $repository->replace($tampered))->toThrow(InvalidArgumentException::class)
        ->and($repository->status()->state)->toBe(LicenseStatus::FREE);
});

test('a noncanonical signature encoding is rejected', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $token = offlineLicenseToken(offlineLicenseClaims(), $signer['secret']);
    [$prefix, $kid, $payload, $signature] = explode('.', $token);
    $nonCanonical = $prefix.'.'.$kid.'.'.$payload.'.'.substr($signature, 0, -1).chr(ord($signature[-1]) + 1);

    expect(fn () => $repository->replace($nonCanonical))->toThrow(InvalidArgumentException::class)
        ->and($repository->status()->state)->toBe(LicenseStatus::FREE);
});

test('an expired license cannot replace a valid one', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $now = now()->getTimestamp();

    $valid = offlineLicenseToken(offlineLicenseClaims(['seats' => 50]), $signer['secret']);
    $repository->replace($valid);

    $expired = offlineLicenseToken(offlineLicenseClaims([
        'license_id' => '11111111-2222-4333-8444-555555555555',
        'seats' => 500,
        'iat' => $now - 7_200,
        'exp' => $now - 3_600,
    ]), $signer['secret']);

    expect(fn () => $repository->replace($expired))->toThrow(InvalidArgumentException::class);

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::VALID)
        ->and($status->seats)->toBe(50)
        ->and($status->licenseId)->toBe('9f7a4b2c-3d1e-4f5a-8b6c-7d8e9f0a1b2c');
});

test('a license expires when its exp passes', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $now = now()->getTimestamp();
    $expiresAt = $now + 3_600;

    $repository->replace(offlineLicenseToken(offlineLicenseClaims([
        'seats' => 75,
        'customer' => 'Acme GmbH',
        'iat' => $now - 60,
        'exp' => $expiresAt,
    ]), $signer['secret']));

    expect($repository->status()->state)->toBe(LicenseStatus::VALID);

    $this->travelTo(now()->addHours(2));

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::EXPIRED)
        ->and($status->seats)->toBe(2)
        ->and($status->licenseId)->toBe('9f7a4b2c-3d1e-4f5a-8b6c-7d8e9f0a1b2c')
        ->and($status->customer)->toBe('Acme GmbH')
        ->and($status->expiresAt)->toBe($expiresAt);
});

test('removing a license returns the installation to free', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);

    $repository->replace(offlineLicenseToken(offlineLicenseClaims(), $signer['secret']));
    $repository->remove();

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::FREE)
        ->and($status->seats)->toBe(2)
        ->and($status->licenseId)->toBeNull()
        ->and($status->customer)->toBeNull()
        ->and($status->expiresAt)->toBeNull()
        ->and(DB::table('install_identity')->where('id', 1)->value('license_token'))->toBeNull()
        ->and(DB::table('install_identity')->where('id', 1)->value('license_updated_at'))->not->toBeNull();
});

test('corrupted ciphertext falls back to invalid without exposing it', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);

    DB::table('install_identity')->where('id', 1)->update([
        'license_token' => 'not-a-valid-ciphertext',
        'license_updated_at' => now(),
    ]);

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::INVALID)
        ->and($status->seats)->toBe(2)
        ->and($status->licenseId)->toBeNull()
        ->and($status->customer)->toBeNull()
        ->and($status->expiresAt)->toBeNull()
        ->and(get_object_vars($status))->not->toHaveKey('token')
        ->and(json_encode($status))->not->toContain('not-a-valid-ciphertext');
});

test('status reads the stored license every time', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);

    $repository->replace(offlineLicenseToken(offlineLicenseClaims(), $signer['secret']));
    expect($repository->status()->state)->toBe(LicenseStatus::VALID);

    DB::table('install_identity')->where('id', 1)->update(['license_token' => null]);

    expect($repository->status()->state)->toBe(LicenseStatus::FREE);
});

test('the default keyring trusts no test key', function () {
    $signer = offlineLicenseSigner();
    $repository = new LicenseRepository(new LicenseVerifier(new LicenseKeyring));

    expect((new LicenseKeyring)->publicKey('operator-1'))->toMatch('/^[0-9a-f]{64}$/')->not->toBe(str_repeat('0', 64))
        ->and(fn () => $repository->replace(offlineLicenseToken(offlineLicenseClaims(), $signer['secret'])))
        ->toThrow(InvalidArgumentException::class);
});

test('the repository and keyring are injectable', function () {
    $signer = offlineLicenseSigner();

    $this->app->instance(LicenseKeyring::class, new LicenseKeyring($signer['keys']));
    $repository = $this->app->make(LicenseRepository::class);

    $repository->replace(offlineLicenseToken(offlineLicenseClaims(), $signer['secret']));

    expect($repository)->toBeInstanceOf(LicenseRepository::class)
        ->and($repository->status()->state)->toBe(LicenseStatus::VALID);
});

test('malformed token structures are rejected', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $valid = offlineLicenseToken(offlineLicenseClaims(), $signer['secret']);
    [$prefix, $kid, $payload, $signature] = explode('.', $valid);

    $tokens = [
        'empty' => '',
        'too long' => str_repeat('a', 4_097),
        'wrong prefix' => 'ATHELNOS2.'.$kid.'.'.$payload.'.'.$signature,
        'missing signature' => $prefix.'.'.$kid.'.'.$payload,
        'extra segment' => $valid.'.extra',
        'uppercase kid' => $prefix.'.Operator-1.'.$payload.'.'.$signature,
        'kid too long' => $prefix.'.'.str_repeat('a', 33).'.'.$payload.'.'.$signature,
        'kid with underscore' => $prefix.'.operator_1.'.$payload.'.'.$signature,
        'padded payload' => $prefix.'.'.$kid.'.'.$payload.'=.'.$signature,
        'padded signature' => $prefix.'.'.$kid.'.'.$payload.'.'.$signature.'=',
        'invalid base64url character' => $prefix.'.'.$kid.'.'.$payload.'+.'.$signature,
        'empty payload' => $prefix.'.'.$kid.'..'.$signature,
        'short signature' => $prefix.'.'.$kid.'.'.$payload.'.'.substr($signature, 0, -2),
        'unknown kid' => $prefix.'.operator-2.'.$payload.'.'.$signature,
    ];

    foreach ($tokens as $name => $token) {
        try {
            $repository->replace($token);
            $this->fail("Expected {$name} to be rejected.");
        } catch (InvalidArgumentException) {
        }

        expect($repository->status()->state)->toBe(LicenseStatus::FREE);
    }
});

test('payloads that are not strict JSON objects are rejected', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);

    $payloads = [
        'invalid json' => '{',
        'empty object' => '{}',
        'array root' => '[]',
        'null root' => 'null',
        'string root' => '"athelnos"',
        'number root' => '1',
    ];

    foreach ($payloads as $name => $payload) {
        try {
            $repository->replace(offlineLicenseRawToken($payload, $signer['secret']));
            $this->fail("Expected {$name} to be rejected.");
        } catch (InvalidArgumentException) {
        }

        expect($repository->status()->state)->toBe(LicenseStatus::FREE);
    }
});

test('payload schema defects are rejected', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $base = offlineLicenseClaims();

    $missingV = $base;
    unset($missingV['v']);

    $missingInstallId = $base;
    unset($missingInstallId['install_id']);

    $cases = [
        'missing v' => $missingV,
        'missing install_id' => $missingInstallId,
        'unknown field' => [...$base, 'extra' => true],
        'v string' => [...$base, 'v' => '1'],
        'v float' => [...$base, 'v' => 1.0],
        'v 2' => [...$base, 'v' => 2],
        'wrong product' => [...$base, 'product' => 'other'],
        'uppercase license uuid' => [...$base, 'license_id' => strtoupper($base['license_id'])],
        'license not a uuid' => [...$base, 'license_id' => 'not-a-uuid'],
        'uppercase install uuid' => [...$base, 'install_id' => strtoupper((string) $base['install_id'])],
        'install not a uuid' => [...$base, 'install_id' => 'not-a-uuid'],
        'seats one' => [...$base, 'seats' => 1],
        'seats over one million' => [...$base, 'seats' => 1_000_001],
        'seats string' => [...$base, 'seats' => '25'],
        'seats float' => [...$base, 'seats' => 25.0],
        'seats bool' => [...$base, 'seats' => true],
        'iat zero' => [...$base, 'iat' => 0],
        'iat future' => [...$base, 'iat' => now()->getTimestamp() + 60],
        'iat float' => [...$base, 'iat' => (float) $base['iat']],
        'exp before iat' => [...$base, 'exp' => $base['iat'] - 1],
        'exp string' => [...$base, 'exp' => (string) $base['exp']],
        'exp null' => [...$base, 'exp' => null],
        'customer blank' => [...$base, 'customer' => " \t\n"],
        'customer too long' => [...$base, 'customer' => str_repeat('a', 161)],
        'customer non-string' => [...$base, 'customer' => 123],
        'customer null' => [...$base, 'customer' => null],
    ];

    foreach ($cases as $name => $claims) {
        try {
            $repository->replace(offlineLicenseToken($claims, $signer['secret']));
            $this->fail("Expected {$name} to be rejected.");
        } catch (InvalidArgumentException) {
        }

        expect($repository->status()->state)->toBe(LicenseStatus::FREE);
    }
});

test('duplicate JSON keys are rejected before they can collapse', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $base = json_encode(offlineLicenseClaims(), JSON_THROW_ON_ERROR);
    $withoutBrace = substr($base, 0, -1);

    foreach ([
        $withoutBrace.',"seats":999}',
        $withoutBrace.',"se\\u0061ts":999}',
    ] as $payload) {
        try {
            $repository->replace(offlineLicenseRawToken($payload, $signer['secret']));
            $this->fail('Expected duplicate JSON keys to be rejected.');
        } catch (InvalidArgumentException) {
        }

        expect($repository->status()->state)->toBe(LicenseStatus::FREE);
    }
});

test('seat, expiry and customer boundaries are accepted', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);
    $now = now()->getTimestamp();

    $minimum = offlineLicenseClaims([
        'seats' => 2,
        'customer' => str_repeat('a', 160),
        'iat' => $now,
        'exp' => $now + 3_600,
    ]);
    $repository->replace(offlineLicenseToken($minimum, $signer['secret']));

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::VALID)
        ->and($status->seats)->toBe(2)
        ->and($status->customer)->toBe(str_repeat('a', 160))
        ->and($status->expiresAt)->toBe($now + 3_600);

    $maximum = offlineLicenseClaims([
        'license_id' => '11111111-2222-4333-8444-555555555555',
        'seats' => 1_000_000,
        'iat' => $now,
        'exp' => $now + 3_600,
    ]);
    unset($maximum['customer']);
    $repository->replace(offlineLicenseToken($maximum, $signer['secret']));

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::VALID)
        ->and($status->seats)->toBe(1_000_000)
        ->and($status->licenseId)->toBe('11111111-2222-4333-8444-555555555555')
        ->and($status->customer)->toBeNull()
        ->and($status->expiresAt)->toBe($now + 3_600);
});

test('a token without exp is valid and has no expiry', function () {
    $signer = offlineLicenseSigner();
    $repository = offlineLicenseRepository($signer['keys']);

    $claims = offlineLicenseClaims();
    unset($claims['exp']);
    $repository->replace(offlineLicenseToken($claims, $signer['secret']));

    $status = $repository->status();

    expect($status->state)->toBe(LicenseStatus::VALID)
        ->and($status->seats)->toBe(25)
        ->and($status->expiresAt)->toBeNull();
});
