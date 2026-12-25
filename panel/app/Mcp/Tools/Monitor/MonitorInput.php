<?php

namespace App\Mcp\Tools\Monitor;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Models\Monitor;
use App\Support\Monitors\Heartbeat;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class MonitorInput
{
    /** @return array<string, array<string, mixed>> */
    public static function properties(): array
    {
        return [
            'name' => Schema::string('What to call it, like “Shop” (up to 80 characters).', maxLength: 80),
            'type' => Schema::string('http checks a URL; tcp checks that a port accepts connections; dns checks a hostname’s DNS records; heartbeat waits for an authenticated beacon from your service or cron. Taken from what you give when left out: url means http, host and port mean tcp, dns_record_type means dns, cadence or grace means heartbeat.', Monitor::TYPES),
            'url' => Schema::string('For http: the full address, starting with http:// or https://. It must be reachable from the internet: private and internal addresses are refused.', maxLength: 2048),
            'host' => Schema::string('For tcp or dns: a public hostname or IP address (private and internal addresses are refused).', maxLength: 255),
            'port' => Schema::integer('For tcp: the port, 1–65535.', 1, 65535),
            'interval' => Schema::integer('For http, tcp and dns: seconds between checks: 30, 60, 180, 300, 600 or 1800, no shorter than the plan allows (list_monitors shows plan.minIntervalSeconds).') + ['enum' => Monitor::INTERVALS],
            'cadence' => Schema::integer('For heartbeat: seconds expected between heartbeats, 30–86400 (default 300).', Heartbeat::MIN_CADENCE, Heartbeat::MAX_CADENCE),
            'grace' => Schema::integer('For heartbeat: extra seconds after cadence before a missing heartbeat counts as silent, 0–86400 (default 60).', Heartbeat::MIN_GRACE, Heartbeat::MAX_GRACE),
            'timeout' => Schema::integer('For http, tcp and dns: seconds to wait for an answer before it counts as failed, 2–30 (never more than the interval).', 2, 30),
            'expected_status' => Schema::integer('For http: the exact status code that counts as up, like 200. Left out (or 0) any 2xx or 3xx counts; redirects aren’t followed by default.', 0, 599),
            'keyword' => Schema::string('For http: text the page must contain (any case) to count as up. An empty string clears it.', maxLength: 200),
            'expected_header_name' => Schema::string('For http: an optional response header name to check, looked up without case (up to 100 characters). Pair it with expected_header_value.', maxLength: 100),
            'expected_header_value' => Schema::string('For http: the exact value expected_header_name must have (up to 200 characters). An empty string clears both header fields.', maxLength: 200),
            'follow_redirects' => Schema::boolean('For http: follow up to 3 redirects, re-checking each destination is public and pinning it, without sending credentials (default false).'),
            'expected_redirect_location' => Schema::string('For http: optional expected Location of the first redirect (relative or absolute, up to 2048 characters). It may be checked with or without follow_redirects.', maxLength: 2048),
            'expected_final_url' => Schema::string('For http: optional exact final URL after redirects (up to 2048 characters).', maxLength: 2048),
            'expected_final_origin' => Schema::string('For http: optional expected final origin, scheme://host[:port] (up to 255 characters).', maxLength: 255),
            'dns_record_type' => Schema::string('For dns: the record type to look up.', Monitor::DNS_RECORD_TYPES),
            'expected_dns_value' => Schema::string('For dns: optional value at least one record must match, like an IP or hostname (up to 500 characters). An empty string clears it.', maxLength: 500),
            'machine' => Schema::machine('The machine it belongs to, by id or name, so it shows on that machine and its alerts hold off while the machine is in maintenance. An empty string or “none” unlinks it.'),
            'alerts' => Schema::boolean('Send alerts when it goes down and comes back (default true). Where they go is the workspace’s alert settings.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function from(McpContext $context, array $arguments, ?Monitor $current = null): array
    {
        $given = fn (string $key) => array_key_exists($key, $arguments);

        if ($given('dns_record_type') && is_string($arguments['dns_record_type'])) {
            $arguments['dns_record_type'] = strtoupper(trim($arguments['dns_record_type']));
        }

        $type = $arguments['type'] ?? $current->type ?? null;
        $heartbeat = $type === 'heartbeat'
            || (($arguments['cadence'] ?? $arguments['grace'] ?? $arguments['cadence_seconds'] ?? $arguments['grace_seconds'] ?? null) !== null
                && ! isset($arguments['url']) && ! isset($arguments['host']) && ! isset($arguments['port']));

        Validator::make($arguments, [
            'type' => ['nullable', Rule::in(Monitor::TYPES)],
            'interval' => $heartbeat ? ['nullable', 'integer'] : ['nullable', 'integer', Rule::in(Monitor::INTERVALS)],
            'cadence' => ['nullable', 'integer'],
            'grace' => ['nullable', 'integer'],
            'expected_status' => ['nullable', 'integer'],
            'follow_redirects' => ['nullable', 'boolean'],
            'dns_record_type' => ['nullable', 'string', Rule::in(Monitor::DNS_RECORD_TYPES)],
            'machine' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) && ! is_int($value)) {
                    $fail('The machine must be an id or a name.');
                }
            }],
        ], [
            'type.in' => 'type must be one of '.implode(', ', Monitor::TYPES).'.',
            'interval.in' => 'interval must be one of '.implode(', ', Monitor::INTERVALS).' seconds.',
            'dns_record_type.in' => 'dns_record_type must be one of '.implode(', ', Monitor::DNS_RECORD_TYPES).'.',
        ])->validate();

        $input = $current !== null ? [
            'name' => $current->name,
            'type' => $current->type,
            'url' => $current->url,
            'host' => $current->host,
            'port' => $current->port,
            'interval' => $current->interval_seconds,
            'cadence' => $current->cadence_seconds ?? $current->interval_seconds,
            'grace' => $current->grace_seconds ?? Heartbeat::DEFAULT_GRACE,
            'timeout' => $current->timeout_seconds,
            'expected_status' => $current->expected_status,
            'keyword' => $current->keyword,
            'expected_header_name' => $current->expected_header_name,
            'expected_header_value' => $current->expected_header_value,
            'follow_redirects' => (bool) $current->follow_redirects,
            'expected_redirect_location' => $current->expected_redirect_location,
            'expected_final_url' => $current->expected_final_url,
            'expected_final_origin' => $current->expected_final_origin,
            'dns_record_type' => $current->dns_record_type,
            'expected_dns_value' => $current->expected_dns_value,
            'machine_id' => $current->machine_id,
            'alerts' => $current->alerts,
        ] : [
            'interval' => max(60, $context->workspace->minMonitorInterval()),
            'cadence' => Heartbeat::DEFAULT_CADENCE,
            'grace' => Heartbeat::DEFAULT_GRACE,
            'timeout' => 10,
            'follow_redirects' => false,
            'machine_id' => null,
            'alerts' => true,
        ];

        if ($given('cadence_seconds') && ! $given('cadence')) {
            $arguments['cadence'] = $arguments['cadence_seconds'];
            $given = fn (string $key) => array_key_exists($key, $arguments);
        }
        if ($given('grace_seconds') && ! $given('grace')) {
            $arguments['grace'] = $arguments['grace_seconds'];
            $given = fn (string $key) => array_key_exists($key, $arguments);
        }

        foreach ([
            'name', 'url', 'host', 'port', 'interval', 'cadence', 'grace', 'timeout', 'keyword', 'alerts',
            'expected_header_name', 'expected_header_value', 'expected_redirect_location',
            'expected_final_url', 'expected_final_origin', 'dns_record_type', 'expected_dns_value',
        ] as $key) {
            if ($given($key)) {
                $input[$key] = $arguments[$key];
            }
        }

        if ($given('follow_redirects')) {
            $input['follow_redirects'] = (bool) $arguments['follow_redirects'];
        }

        if ($given('expected_status')) {
            $input['expected_status'] = in_array($arguments['expected_status'], [null, 0, '0', ''], true) ? null : $arguments['expected_status'];
        }

        if ($given('machine')) {
            $machine = trim((string) $arguments['machine']);
            $input['machine_id'] = $machine === '' || mb_strtolower($machine) === 'none' ? null : $context->machine($machine)->id;
        }

        if ($given('type') && $arguments['type'] !== null) {
            $input['type'] = $arguments['type'];
        } elseif ($given('url') && ! $given('host') && ! $given('port')) {
            $input['type'] = 'http';
        } elseif ($given('dns_record_type') && ! $given('url')) {
            $input['type'] = 'dns';
        } elseif (($given('host') || $given('port')) && ! $given('url')) {
            $input['type'] = 'tcp';
        } elseif (($given('cadence') || $given('grace')) && ! $given('url') && ! $given('host') && ! $given('port') && ! $given('dns_record_type')) {
            $input['type'] = 'heartbeat';
        }

        if ($current === null && blank($input['name'] ?? null)) {
            $suggested = self::suggestName($input);
            if ($suggested !== null) {
                $input['name'] = $suggested;
            }
        }

        return $input;
    }

    /** @param  array<string, mixed>  $input */
    private static function suggestName(array $input): ?string
    {
        if (($input['type'] ?? null) === 'heartbeat') {
            return 'Heartbeat';
        }
        if (($input['type'] ?? null) === 'dns') {
            return is_string($input['host'] ?? null) && trim($input['host']) !== ''
                ? mb_substr(trim($input['host']), 0, 80)
                : null;
        }

        if (($input['type'] ?? null) === 'tcp') {
            return is_string($input['host'] ?? null) && trim($input['host']) !== '' && is_numeric($input['port'] ?? null)
                ? mb_substr(trim($input['host']).':'.(int) $input['port'], 0, 80)
                : null;
        }

        $host = is_string($input['url'] ?? null) ? parse_url(trim($input['url']), PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? mb_substr((string) preg_replace('/^www\./', '', $host), 0, 80) : null;
    }
}
