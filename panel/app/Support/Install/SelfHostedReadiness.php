<?php

namespace App\Support\Install;

use App\Support\Edition;
use App\Support\Health\PanelHealth;
use App\Support\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

final class SelfHostedReadiness
{
    public const string QUEUE_HEARTBEAT_KEY = 'system:queue-heartbeat';

    public const int QUEUE_HEARTBEAT_WRITE_SECONDS = 15;

    public const int HEARTBEAT_MAX_AGE = 180;

    public const int CERTIFICATE_MAX_AGE = 7200;

    public const int TUNNEL_MAX_AGE = 120;

    public const string WEB_PROBE_URL = 'http://127.0.0.1:8081/up';

    public const string QUEUE_LIMITATION = 'The queue worker heartbeat shows a worker loop is running; it is not proof that every queue or job is healthy.';

    public static function recordQueueHeartbeat(?string $connection = null): void
    {
        if (! Edition::selfHosted()) {
            return;
        }

        if (config('queue.default') === 'sync' || self::connectionUsesSync($connection)) {
            return;
        }

        try {
            $now = now()->getTimestamp();
            $last = Cache::get(self::QUEUE_HEARTBEAT_KEY);
            if (is_numeric($last) && $now - (int) $last < self::QUEUE_HEARTBEAT_WRITE_SECONDS) {
                return;
            }

            Cache::forever(self::QUEUE_HEARTBEAT_KEY, $now);
        } catch (Throwable) {
        }
    }

    /**
     * @param  array{install_ready?: bool|null, commands_enabled?: bool|null}  $expected
     * @return array<string, mixed>
     */
    public static function report(array $expected = []): array
    {
        $checkedAt = now()->toIso8601String();
        $selfHosted = Edition::selfHosted();
        $expectedInstall = $expected['install_ready'] ?? null;
        $expectedCommands = $expected['commands_enabled'] ?? null;

        return [
            'schema' => 1,
            'checked_at' => $checkedAt,
            'edition' => $selfHosted ? 'self-hosted' : 'cloud',
            'thresholds' => [
                'heartbeat_seconds' => self::HEARTBEAT_MAX_AGE,
                'queue_heartbeat_write_seconds' => self::QUEUE_HEARTBEAT_WRITE_SECONDS,
                'certificate_seconds' => self::CERTIFICATE_MAX_AGE,
                'tunnel_seconds' => self::TUNNEL_MAX_AGE,
            ],
            'components' => [
                'web' => $selfHosted ? self::web($checkedAt) : self::outOfScope($checkedAt),
                'queue' => self::queue($checkedAt),
                'scheduler' => $selfHosted ? self::heartbeat('scheduler', SchedulerHeartbeat::KEY, $checkedAt) : self::outOfScope($checkedAt),
                'gateway' => $selfHosted ? self::gateway($checkedAt) : self::outOfScope($checkedAt),
                'tls' => $selfHosted ? self::tls($checkedAt) : self::outOfScope($checkedAt),
            ],
            'settings' => self::settings($expectedInstall, $expectedCommands),
        ];
    }

    private static function connectionUsesSync(?string $connection): bool
    {
        if ($connection === null || $connection === '') {
            return false;
        }

        if ($connection === 'sync') {
            return true;
        }

        return config('queue.connections.'.$connection.'.driver') === 'sync';
    }

    /** @return array<string, mixed> */
    private static function web(string $checkedAt): array
    {
        $note = 'Run this command in the web container, or rely on the Compose health check.';

        if (! (bool) config('athelnos.install.docker')) {
            return [
                'status' => 'unknown',
                'checked_at' => $checkedAt,
                'evidence_at' => null,
                'reason' => 'web_probe_not_available',
                'note' => $note,
            ];
        }

        try {
            $response = Http::timeout(2)->connectTimeout(1)->withoutRedirecting()->acceptJson()->get(self::WEB_PROBE_URL);
        } catch (ConnectionException) {
            return [
                'status' => 'unknown',
                'checked_at' => $checkedAt,
                'evidence_at' => null,
                'reason' => 'web_probe_unreachable',
                'note' => $note,
            ];
        } catch (Throwable) {
            return [
                'status' => 'unknown',
                'checked_at' => $checkedAt,
                'evidence_at' => null,
                'reason' => 'web_probe_failed',
                'note' => $note,
            ];
        }

        $observedAt = now()->toIso8601String();
        $status = $response->status();

        if ($status === 200) {
            return [
                'status' => 'ready',
                'checked_at' => $checkedAt,
                'evidence_at' => $observedAt,
                'http_status' => 200,
                'reason' => 'web_loopback_up',
            ];
        }

        if ($status >= 300 && $status < 400) {
            return [
                'status' => 'unknown',
                'checked_at' => $checkedAt,
                'evidence_at' => $observedAt,
                'http_status' => $status,
                'reason' => 'web_probe_redirected',
                'note' => $note,
            ];
        }

        return [
            'status' => 'not_ready',
            'checked_at' => $checkedAt,
            'evidence_at' => $observedAt,
            'http_status' => $status,
            'reason' => 'web_probe_status',
            'note' => $note,
        ];
    }

    /** @return array<string, mixed> */
    private static function queue(string $checkedAt): array
    {
        if (! Edition::selfHosted()) {
            return self::queueOutOfScope($checkedAt, 'cloud_edition');
        }

        if (config('queue.default') === 'sync') {
            return self::queueOutOfScope($checkedAt, 'sync_queue');
        }

        return self::heartbeat('queue', self::QUEUE_HEARTBEAT_KEY, $checkedAt, self::QUEUE_LIMITATION);
    }

    /** @return array<string, mixed> */
    private static function heartbeat(string $name, string $key, string $checkedAt, ?string $limitation = null): array
    {
        $result = [
            'status' => 'unknown',
            'checked_at' => $checkedAt,
            'evidence_at' => null,
            'age_seconds' => null,
            'stale' => null,
            'threshold_seconds' => self::HEARTBEAT_MAX_AGE,
        ];

        if ($limitation !== null) {
            $result['limitation'] = $limitation;
        }

        $cache = self::cacheValue($key);
        if (! $cache['available']) {
            $result['reason'] = 'cache_unavailable';

            return $result;
        }

        $raw = $cache['value'];
        if (! is_numeric($raw)) {
            $result['status'] = 'missing';
            $result['reason'] = $name.'_heartbeat_missing';

            return $result;
        }

        $timestamp = (int) $raw;
        $age = max(0, now()->getTimestamp() - $timestamp);
        $stale = $age > self::HEARTBEAT_MAX_AGE;

        $result['status'] = $stale ? 'stale' : 'ready';
        $result['evidence_at'] = now()->setTimestamp($timestamp)->toIso8601String();
        $result['age_seconds'] = $age;
        $result['stale'] = $stale;
        $result['reason'] = $stale ? $name.'_heartbeat_stale' : $name.'_heartbeat_fresh';

        return $result;
    }

    /** @return array<string, mixed> */
    private static function gateway(string $checkedAt): array
    {
        $base = config('daemon.gateway_internal_url');
        if (! is_string($base) || trim($base) === '') {
            return [
                'status' => 'unconfigured',
                'checked_at' => $checkedAt,
                'evidence_at' => null,
                'reason' => 'gateway_internal_url_not_configured',
            ];
        }

        $base = rtrim(trim($base), '/');
        $parts = parse_url($base);
        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || ! is_string($parts['host'] ?? null) || $parts['host'] === '') {
            return [
                'status' => 'unconfigured',
                'checked_at' => $checkedAt,
                'evidence_at' => null,
                'reason' => 'gateway_internal_url_invalid',
            ];
        }

        try {
            $response = Http::timeout(2)->connectTimeout(1)->withoutRedirecting()->acceptJson()->get($base.'/healthz');
        } catch (ConnectionException) {
            return [
                'status' => 'unreachable',
                'checked_at' => $checkedAt,
                'evidence_at' => null,
                'reason' => 'gateway_unreachable',
            ];
        } catch (Throwable) {
            return [
                'status' => 'unknown',
                'checked_at' => $checkedAt,
                'evidence_at' => null,
                'reason' => 'gateway_probe_failed',
            ];
        }

        $observedAt = now()->toIso8601String();
        $body = $response->json();
        $ready = $response->status() === 200
            && is_array($body)
            && ($body['ok'] ?? null) === true
            && is_int($body['machines'] ?? null);

        if ($ready) {
            return [
                'status' => 'ready',
                'checked_at' => $checkedAt,
                'evidence_at' => $observedAt,
                'http_status' => 200,
                'health_verified' => true,
                'reason' => 'gateway_health_ok',
            ];
        }

        return [
            'status' => 'reachable',
            'checked_at' => $checkedAt,
            'evidence_at' => $observedAt,
            'http_status' => $response->status(),
            'health_verified' => false,
            'reason' => 'gateway_health_unverified',
        ];
    }

    /** @return array<string, mixed> */
    private static function tls(string $checkedAt): array
    {
        $certificate = self::certificateEvidence();
        $tunnel = self::tunnelEvidence();
        $base = [
            'checked_at' => $checkedAt,
            'evidence_at' => null,
            'age_seconds' => null,
            'stale' => null,
            'certificate' => $certificate,
            'tunnel' => $tunnel,
        ];

        if (PanelHealth::behindTunnel()) {
            if ($tunnel === null) {
                return [...$base, 'status' => 'unknown', 'mode' => 'tunnel_terminated', 'reason' => 'tunnel_evidence_missing'];
            }

            $base['evidence_at'] = $tunnel['evidence_at'];
            $base['age_seconds'] = $tunnel['age_seconds'];
            $base['stale'] = $tunnel['stale'];

            if ($tunnel['stale']) {
                return [...$base, 'status' => 'unknown', 'mode' => 'tunnel_terminated', 'reason' => 'tunnel_evidence_stale'];
            }

            if ($tunnel['status'] === 'down') {
                return [...$base, 'status' => 'not_ready', 'mode' => 'tunnel_terminated', 'reason' => 'tunnel_down'];
            }

            if ($tunnel['status'] === 'connected') {
                return [...$base, 'status' => 'ready', 'mode' => 'tunnel_terminated', 'reason' => 'tunnel_connected'];
            }

            return [...$base, 'status' => 'unknown', 'mode' => 'tunnel_terminated', 'reason' => 'tunnel_unverified'];
        }

        if ($certificate === null) {
            return [...$base, 'status' => 'unknown', 'mode' => 'absent', 'reason' => 'certificate_evidence_missing'];
        }

        $base['evidence_at'] = $certificate['evidence_at'];
        $base['age_seconds'] = $certificate['age_seconds'];
        $base['stale'] = $certificate['stale'];
        $status = $certificate['status'];
        $mode = match ($status) {
            'local' => 'local_certificate',
            'cloudflare' => 'tunnel_terminated',
            default => 'public_certificate',
        };

        if ($status === 'plain') {
            $mode = 'plain_http';

            return [...$base, 'status' => 'not_ready', 'mode' => $mode, 'reason' => 'tls_off'];
        }

        if ($status === 'unreachable') {
            $mode = 'unreachable';

            return [...$base, 'status' => 'unknown', 'mode' => $mode, 'reason' => 'certificate_unreachable'];
        }

        if ($status === 'cloudflare') {
            return [...$base, 'status' => 'unknown', 'mode' => $mode, 'reason' => 'certificate_cloudflare_without_tunnel'];
        }

        if ($status === 'expired') {
            return [...$base, 'status' => 'not_ready', 'mode' => $mode, 'reason' => 'certificate_expired'];
        }

        if ($certificate['stale']) {
            return [...$base, 'status' => 'unknown', 'mode' => $mode, 'reason' => 'certificate_evidence_stale'];
        }

        if ($status === 'expiring') {
            return [...$base, 'status' => 'degraded', 'mode' => $mode, 'reason' => 'certificate_expiring'];
        }

        if ($status === 'local') {
            return [...$base, 'status' => 'ready', 'mode' => $mode, 'reason' => 'local_certificate'];
        }

        if ($status === 'ok') {
            return [...$base, 'status' => 'ready', 'mode' => $mode, 'reason' => 'certificate_ok'];
        }

        return [...$base, 'status' => 'unknown', 'mode' => 'unknown', 'reason' => 'certificate_unknown'];
    }

    /**
     * @return array{status: string, evidence_at: string|null, age_seconds: int|null, stale: bool, expires_at: string|null, days_left: int|null}|null
     */
    private static function certificateEvidence(): ?array
    {
        $cache = self::cacheValue(PanelHealth::CERTIFICATE);
        if (! $cache['available'] || ! is_array($cache['value'])) {
            return null;
        }

        $raw = $cache['value'];
        $status = $raw['status'] ?? null;
        if (! is_string($status) || ! in_array($status, ['ok', 'expiring', 'expired', 'local', 'cloudflare', 'plain', 'unreachable'], true)) {
            return null;
        }

        $timestamp = self::timestamp($raw['checkedAt'] ?? null);
        $age = $timestamp === null ? null : max(0, now()->getTimestamp() - $timestamp);

        return [
            'status' => $status,
            'evidence_at' => $timestamp === null ? null : now()->setTimestamp($timestamp)->toIso8601String(),
            'age_seconds' => $age,
            'stale' => $age === null || $age > self::CERTIFICATE_MAX_AGE,
            'expires_at' => is_string($raw['expiresAt'] ?? null) ? $raw['expiresAt'] : null,
            'days_left' => is_int($raw['daysLeft'] ?? null) ? $raw['daysLeft'] : null,
        ];
    }

    /**
     * @return array{status: string, evidence_at: string|null, age_seconds: int|null, stale: bool, connections: int|null}|null
     */
    private static function tunnelEvidence(): ?array
    {
        $cache = self::cacheValue(PanelHealth::TUNNEL);
        if (! $cache['available'] || ! is_array($cache['value'])) {
            return null;
        }

        $raw = $cache['value'];
        $status = $raw['status'] ?? null;
        if (! is_string($status) || ! in_array($status, ['connected', 'down', 'unknown'], true)) {
            return null;
        }

        $timestamp = self::timestamp($raw['checkedAt'] ?? null);
        $age = $timestamp === null ? null : max(0, now()->getTimestamp() - $timestamp);

        return [
            'status' => $status,
            'evidence_at' => $timestamp === null ? null : now()->setTimestamp($timestamp)->toIso8601String(),
            'age_seconds' => $age,
            'stale' => $age === null || $age > self::TUNNEL_MAX_AGE,
            'connections' => is_int($raw['connections'] ?? null) ? $raw['connections'] : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function settings(?bool $expectedInstall, ?bool $expectedCommands): array
    {
        $install = (bool) config('daemon.install_ready', false);
        $commands = (bool) config('daemon.commands_enabled', false);

        return [
            'install_ready' => $install,
            'commands_enabled' => $commands,
            'defaults' => [
                'install_ready' => false,
                'commands_enabled' => false,
            ],
            'keys' => [
                'install_ready' => 'DAEMON_INSTALL_READY',
                'commands_enabled' => 'DAEMON_COMMANDS_ENABLED',
            ],
            'expected' => [
                'install_ready' => $expectedInstall,
                'commands_enabled' => $expectedCommands,
            ],
            'mismatch' => [
                'install_ready' => $expectedInstall === null ? null : $install !== $expectedInstall,
                'commands_enabled' => $expectedCommands === null ? null : $commands !== $expectedCommands,
            ],
            'precedence' => [
                'Official Compose: shell exports override .env when interpolating DAEMON_INSTALL_READY and DAEMON_COMMANDS_ENABLED.',
                'Official Compose: service environment entries override env_file values for the same keys.',
                'Official Compose: the template defaults each key to false when unset or empty.',
            ],
            'diagnose' => 'Compare effective values with the intended booleans. Use docker compose config and inspect only DAEMON_INSTALL_READY and DAEMON_COMMANDS_ENABLED; do not paste .env or environment dumps.',
        ];
    }

    /** @return array{available: bool, value: mixed} */
    private static function cacheValue(string $key): array
    {
        try {
            return ['available' => true, 'value' => Cache::get($key)];
        } catch (Throwable) {
            return ['available' => false, 'value' => null];
        }
    }

    private static function timestamp(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private static function outOfScope(string $checkedAt): array
    {
        return [
            'status' => 'out_of_scope',
            'checked_at' => $checkedAt,
            'evidence_at' => null,
            'reason' => 'cloud_edition',
        ];
    }

    /** @return array<string, mixed> */
    private static function queueOutOfScope(string $checkedAt, string $reason): array
    {
        return [
            'status' => 'out_of_scope',
            'checked_at' => $checkedAt,
            'evidence_at' => null,
            'age_seconds' => null,
            'stale' => null,
            'threshold_seconds' => self::HEARTBEAT_MAX_AGE,
            'reason' => $reason,
            'limitation' => self::QUEUE_LIMITATION,
        ];
    }
}
