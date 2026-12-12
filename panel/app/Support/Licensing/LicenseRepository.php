<?php

namespace App\Support\Licensing;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Reads and writes the install's offline license. The token is encrypted at
 * rest and never returned to callers; status() reports the effective state.
 */
final class LicenseRepository
{
    public function __construct(private readonly LicenseVerifier $verifier) {}

    public function status(): LicenseStatus
    {
        [$installId, $token] = $this->identity();

        if ($token === null) {
            return $this->state(LicenseStatus::FREE, $installId);
        }

        try {
            $plain = Crypt::decryptString($token);
        } catch (Throwable) {
            return $this->state(LicenseStatus::INVALID, $installId);
        }

        $claims = $this->verifier->verify($plain);
        if ($claims === null || $claims['installId'] !== $installId) {
            return $this->state(LicenseStatus::INVALID, $installId);
        }

        if ($claims['expired']) {
            return new LicenseStatus(
                state: LicenseStatus::EXPIRED,
                seats: LicenseStatus::FREE_SEATS,
                installId: $installId,
                licenseId: $claims['licenseId'],
                customer: $claims['customer'],
                expiresAt: $claims['expiresAt'],
            );
        }

        return new LicenseStatus(
            state: LicenseStatus::VALID,
            seats: $claims['seats'],
            installId: $installId,
            licenseId: $claims['licenseId'],
            customer: $claims['customer'],
            expiresAt: $claims['expiresAt'],
        );
    }

    public function replace(string $token): void
    {
        DB::transaction(function () use ($token): void {
            $this->lock();

            $installId = $this->freshInstallId();
            $claims = $this->verifier->verify($token);

            if ($claims === null) {
                throw new InvalidArgumentException('The license key is invalid.');
            }

            if ($claims['installId'] !== $installId) {
                throw new InvalidArgumentException('The license key is for a different installation.');
            }

            if ($claims['expired']) {
                throw new InvalidArgumentException('The license key has expired.');
            }

            DB::table('install_identity')->where('id', 1)->update([
                'license_token' => Crypt::encryptString($token),
                'license_updated_at' => now(),
            ]);
        });
    }

    public function remove(): void
    {
        DB::transaction(function (): void {
            $this->lock();
            $this->freshInstallId();

            DB::table('install_identity')->where('id', 1)->update([
                'license_token' => null,
                'license_updated_at' => now(),
            ]);
        });
    }

    /**
     * A no-op write on the singleton row. On SQLite this takes the write lock
     * so concurrent replacements serialize; on other drivers it locks the row.
     */
    private function lock(): void
    {
        DB::table('install_identity')->where('id', 1)->update([
            'license_updated_at' => DB::raw('license_updated_at'),
        ]);
    }

    /** @return array{0: string, 1: string|null} */
    private function identity(): array
    {
        $row = DB::table('install_identity')->where('id', 1)->first(['install_id', 'license_token']);
        if ($row === null) {
            $this->ensureIdentity();
            $row = DB::table('install_identity')->where('id', 1)->first(['install_id', 'license_token']);
        }

        if ($row === null) {
            return ['', null];
        }

        $installId = is_string($row->install_id ?? null) ? $row->install_id : '';
        $token = is_string($row->license_token ?? null) ? $row->license_token : null;

        return [$installId, $token];
    }

    private function freshInstallId(): string
    {
        $installId = DB::table('install_identity')->where('id', 1)->value('install_id');
        if (! is_string($installId) || $installId === '') {
            $this->ensureIdentity();
            $installId = DB::table('install_identity')->where('id', 1)->value('install_id');
        }

        return is_string($installId) ? $installId : '';
    }

    private function ensureIdentity(): void
    {
        DB::table('install_identity')->insertOrIgnore([
            'id' => 1,
            'install_id' => (string) Str::uuid(),
            'created_at' => now(),
        ]);
    }

    private function state(string $state, string $installId): LicenseStatus
    {
        return new LicenseStatus(
            state: $state,
            seats: LicenseStatus::FREE_SEATS,
            installId: $installId,
            licenseId: null,
            customer: null,
            expiresAt: null,
        );
    }
}
