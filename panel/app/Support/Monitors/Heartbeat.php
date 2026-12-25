<?php

namespace App\Support\Monitors;

use App\Models\Monitor;
use App\Models\MonitorCheck;
use Carbon\CarbonInterface;
use InvalidArgumentException;

final class Heartbeat
{
    public const int MIN_CADENCE = 30;

    public const int MAX_CADENCE = 86400;

    public const int MIN_GRACE = 0;

    public const int MAX_GRACE = 86400;

    public const int DEFAULT_CADENCE = 300;

    public const int DEFAULT_GRACE = 60;

    public const int MAX_SOURCE = 80;

    public const int MAX_MESSAGE = 200;

    public const int MAX_PAYLOAD_BYTES = 4096;

    public const string TOKEN_PREFIX = 'hb';

    public const string TOKEN_PATTERN = '/^hb_(\d{1,20})_(\d{1,20})_([a-f0-9]{32,128})$/';

    public const string RESULT_PASS = 'pass';

    public const string RESULT_FAIL = 'fail';

    public const string CAVEAT = 'A heartbeat only proves the sender could reach the panel and authenticate from that path, not that the service is healthy beyond the status it reports. If the panel itself is down, no missing-heartbeat alert can fire: use an external observer for that.';

    public const string USAGE = 'POST /api/heartbeat with Authorization: Bearer <token> and JSON {"status":"pass"} or {"status":"fail"}; optional source (80 chars) and message (200 chars). The token is scoped to this workspace, monitor and heartbeat only. Rotate it to revoke the old token; it is shown once and never stored in plaintext.';

    /** @return list<string> */
    public static function results(): array
    {
        return [self::RESULT_PASS, self::RESULT_FAIL];
    }

    /** @return array{0: string, 1: string} */
    public static function issued(int $workspaceId, int $monitorId): array
    {
        $secret = bin2hex(random_bytes(32));
        $token = self::TOKEN_PREFIX.'_'.$workspaceId.'_'.$monitorId.'_'.$secret;

        return [$token, self::hash($workspaceId, $monitorId, $secret)];
    }

    public static function hash(int $workspaceId, int $monitorId, string $secret): string
    {
        return hash('sha256', "athelnos:heartbeat:v1:workspace:{$workspaceId}:monitor:{$monitorId}:{$secret}");
    }

    public static function rotate(Monitor $monitor): string
    {
        [$token, $hash] = self::issued((int) $monitor->workspace_id, (int) $monitor->id);
        $monitor->forceFill(['heartbeat_token_hash' => $hash])->save();

        return $token;
    }

    public static function authenticate(?string $token): ?Monitor
    {
        if (! is_string($token) || $token === '' || preg_match(self::TOKEN_PATTERN, $token, $matches) !== 1) {
            return null;
        }

        $workspaceId = (int) $matches[1];
        $monitorId = (int) $matches[2];
        $secret = $matches[3];

        $monitor = Monitor::query()
            ->whereKey($monitorId)
            ->where('workspace_id', $workspaceId)
            ->where('type', 'heartbeat')
            ->first();

        if (! $monitor instanceof Monitor || ! is_string($monitor->heartbeat_token_hash) || $monitor->heartbeat_token_hash === '') {
            return null;
        }

        return hash_equals($monitor->heartbeat_token_hash, self::hash($workspaceId, $monitorId, $secret)) ? $monitor : null;
    }

    public static function record(Monitor $monitor, string $result, ?string $source = null, ?string $message = null, ?CarbonInterface $at = null): void
    {
        if (! in_array($result, self::results(), true)) {
            throw new InvalidArgumentException('The heartbeat result must be pass or fail.');
        }

        $now = $at ?? now();
        $source = self::safeText($source, self::MAX_SOURCE);
        $message = self::safeText($message, self::MAX_MESSAGE);
        $ok = $result === self::RESULT_PASS;

        $monitor->recordDay($ok, null, $now);
        $monitor->forceFill([
            'last_heartbeat_at' => $now,
            'last_heartbeat_result' => $result,
            'last_heartbeat_source' => $source,
            'last_heartbeat_message' => $message,
            'last_error' => $ok ? null : mb_substr($message ?? 'Heartbeat reported a failure.', 0, 300),
            'next_check_at' => $now,
        ])->save();

        MonitorCheck::query()->create([
            'monitor_id' => $monitor->id,
            'checked_at' => $now,
            'ok' => $ok,
            'response_ms' => null,
            'status_code' => null,
            'error' => $ok ? null : mb_substr($message ?? 'Heartbeat failed.', 0, 300),
        ]);
    }

    public static function safeText(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
