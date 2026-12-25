<?php

namespace App\Support\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class AuditArchiveHealth
{
    public const string CACHE_PREFIX = 'audit-archive:health:';

    public const array FAILURE_REASONS = [
        'storage_error',
        'write_failed',
        'readback_failed',
        'cursor_failed',
        'compression_failed',
        'encoding_failed',
    ];

    public const array SUCCESS_KINDS = ['export', 'empty'];

    private const int STALE_AFTER_HOURS = 48;

    public static function key(string $disk, string $prefix): string
    {
        return self::CACHE_PREFIX.hash('sha256', $disk."\0".$prefix);
    }

    /**
     * @return array{state: string, stale: bool, run: array{state: string, last_run_at: string|null, last_result: string|null, last_success_at: string|null, last_success_kind: string|null, last_failure_at: string|null, last_failure_reason: string|null, stale: bool}}
     */
    public static function unknown(): array
    {
        return [
            'state' => 'unknown',
            'stale' => false,
            'run' => [
                'state' => 'unknown',
                'last_run_at' => null,
                'last_result' => null,
                'last_success_at' => null,
                'last_success_kind' => null,
                'last_failure_at' => null,
                'last_failure_reason' => null,
                'stale' => false,
            ],
        ];
    }

    public static function recordSuccess(string $disk, string $prefix, string $kind): void
    {
        try {
            $existing = self::existing($disk, $prefix);
            $now = now()->toIso8601String();
            Cache::forever(self::key($disk, $prefix), [
                'last_run_at' => $now,
                'last_result' => 'success',
                'last_success_at' => $now,
                'last_success_kind' => self::kind($kind),
                'last_failure_at' => $existing['last_failure_at'],
                'last_failure_reason' => $existing['last_failure_reason'],
            ]);
        } catch (Throwable) {
            return;
        }
    }

    public static function recordFailure(string $disk, string $prefix, string $reason): void
    {
        try {
            $existing = self::existing($disk, $prefix);
            $now = now()->toIso8601String();
            Cache::forever(self::key($disk, $prefix), [
                'last_run_at' => $now,
                'last_result' => 'failure',
                'last_success_at' => $existing['last_success_at'],
                'last_success_kind' => $existing['last_success_kind'],
                'last_failure_at' => $now,
                'last_failure_reason' => self::reason($reason) ?? 'storage_error',
            ]);
        } catch (Throwable) {
            return;
        }
    }

    /**
     * @return array{state: string, stale: bool, run: array{state: string, last_run_at: string|null, last_result: string|null, last_success_at: string|null, last_success_kind: string|null, last_failure_at: string|null, last_failure_reason: string|null, stale: bool}}
     */
    public static function read(string $disk, string $prefix): array
    {
        try {
            $raw = Cache::get(self::key($disk, $prefix));
        } catch (Throwable) {
            return self::unknown();
        }

        if (! is_array($raw)) {
            return self::unknown();
        }

        $lastRunAt = self::date($raw['last_run_at'] ?? null);
        $lastResult = $raw['last_result'] ?? null;

        if ($lastRunAt === null || ! is_string($lastResult) || ! in_array($lastResult, ['success', 'failure'], true)) {
            return self::unknown();
        }

        $stale = $lastRunAt->lt(now()->subHours(self::STALE_AFTER_HOURS));
        $state = $lastResult === 'failure' ? 'failed' : ($stale ? 'stale' : 'ok');

        return [
            'state' => $state,
            'stale' => $stale,
            'run' => [
                'state' => $state,
                'last_run_at' => $lastRunAt->toIso8601String(),
                'last_result' => $lastResult,
                'last_success_at' => self::date($raw['last_success_at'] ?? null)?->toIso8601String(),
                'last_success_kind' => self::kind($raw['last_success_kind'] ?? null),
                'last_failure_at' => self::date($raw['last_failure_at'] ?? null)?->toIso8601String(),
                'last_failure_reason' => self::reason($raw['last_failure_reason'] ?? null),
                'stale' => $stale,
            ],
        ];
    }

    /**
     * @return array{last_success_at: string|null, last_success_kind: string|null, last_failure_at: string|null, last_failure_reason: string|null}
     */
    private static function existing(string $disk, string $prefix): array
    {
        try {
            $raw = Cache::get(self::key($disk, $prefix));
        } catch (Throwable) {
            $raw = null;
        }

        if (! is_array($raw)) {
            return [
                'last_success_at' => null,
                'last_success_kind' => null,
                'last_failure_at' => null,
                'last_failure_reason' => null,
            ];
        }

        return [
            'last_success_at' => self::date($raw['last_success_at'] ?? null)?->toIso8601String(),
            'last_success_kind' => self::kind($raw['last_success_kind'] ?? null),
            'last_failure_at' => self::date($raw['last_failure_at'] ?? null)?->toIso8601String(),
            'last_failure_reason' => self::reason($raw['last_failure_reason'] ?? null),
        ];
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private static function kind(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::SUCCESS_KINDS, true) ? $value : null;
    }

    private static function reason(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::FAILURE_REASONS, true) ? $value : null;
    }
}
