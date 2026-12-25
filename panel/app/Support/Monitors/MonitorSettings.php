<?php

namespace App\Support\Monitors;

use App\Enums\DestinationFeature;
use App\Models\Monitor;
use App\Models\Workspace;
use App\Support\Edition;
use App\Support\Network\DestinationDenied;
use App\Support\Network\DestinationPolicy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MonitorSettings
{
    public function __construct(private readonly DestinationPolicy $destinations) {}

    public static function limitReached(Workspace $workspace): ?string
    {
        $limit = $workspace->monitorLimit();
        if ($workspace->monitors()->count() < $limit) {
            return null;
        }

        if (Edition::selfHosted()) {
            return "This install allows {$limit} monitors per workspace. Remove one, or ask whoever runs this install to raise ATHELNOS_SELF_HOSTED_MONITORS.";
        }

        return $limit === 0
            ? 'Choose a plan to add monitors.'
            : "Your plan includes {$limit} monitors. Remove one or upgrade to add more.";
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $input, Workspace $workspace): array
    {
        $min = $workspace->minMonitorInterval();
        $heartbeat = ($input['type'] ?? null) === 'heartbeat';
        if ($heartbeat) {
            if (! array_key_exists('cadence', $input) && array_key_exists('cadence_seconds', $input)) {
                $input['cadence'] = $input['cadence_seconds'];
            }
            if (! array_key_exists('cadence', $input) && array_key_exists('interval', $input)) {
                $input['cadence'] = $input['interval'];
            }
            if (! array_key_exists('cadence', $input) || $input['cadence'] === null || $input['cadence'] === '') {
                $input['cadence'] = Heartbeat::DEFAULT_CADENCE;
            }
            if (! array_key_exists('grace', $input) && array_key_exists('grace_seconds', $input)) {
                $input['grace'] = $input['grace_seconds'];
            }
            if (! array_key_exists('grace', $input) || $input['grace'] === null || $input['grace'] === '') {
                $input['grace'] = Heartbeat::DEFAULT_GRACE;
            }
            $input['interval'] = $input['interval'] ?? $input['cadence'];
            $input['timeout'] = $input['timeout'] ?? 10;
        }
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', Rule::in(Monitor::TYPES)],
            'url' => ['nullable', 'required_if:type,http', 'string', 'max:2048', 'url:http,https'],
            'host' => ['nullable', 'required_if:type,tcp,dns', 'string', 'max:255', 'regex:/^[A-Za-z0-9.:\-\[\]]+$/'],
            'port' => ['nullable', 'required_if:type,tcp', 'integer', 'between:1,65535'],
            'interval' => $heartbeat ? ['nullable', 'integer'] : ['required', 'integer', Rule::in(Monitor::INTERVALS)],
            'timeout' => ['required', 'integer', 'between:2,30'],
            'cadence' => ['nullable', 'integer', 'between:'.Heartbeat::MIN_CADENCE.','.Heartbeat::MAX_CADENCE],
            'grace' => ['nullable', 'integer', 'between:'.Heartbeat::MIN_GRACE.','.Heartbeat::MAX_GRACE],
            'expected_status' => ['nullable', 'integer', 'between:100,599'],
            'keyword' => ['nullable', 'string', 'max:200'],
            'expected_header_name' => ['nullable', 'required_with:expected_header_value', 'string', 'max:100', 'regex:/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/'],
            'expected_header_value' => ['nullable', 'required_with:expected_header_name', 'string', 'max:200'],
            'follow_redirects' => ['nullable', 'boolean'],
            'expected_redirect_location' => ['nullable', 'string', 'max:2048'],
            'expected_final_url' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'expected_final_origin' => ['nullable', 'string', 'max:255', 'regex:~^https?://[^/\s?#]+/?$~i'],
            'dns_record_type' => ['nullable', 'required_if:type,dns', Rule::in(Monitor::DNS_RECORD_TYPES)],
            'expected_dns_value' => ['nullable', 'string', 'max:500'],
            'machine_id' => ['nullable', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
            'alerts' => ['required', 'boolean'],
        ], [
            'url.url' => 'Enter a full address, starting with http:// or https://.',
            'host.regex' => 'Enter a hostname or an IP address.',
            'expected_header_name.regex' => 'Enter a valid HTTP header name.',
            'cadence.between' => 'A heartbeat cadence must be between '.Heartbeat::MIN_CADENCE.' and '.Heartbeat::MAX_CADENCE.' seconds.',
            'grace.between' => 'Heartbeat grace must be between '.Heartbeat::MIN_GRACE.' and '.Heartbeat::MAX_GRACE.' seconds.',
        ])->validate();

        if ($heartbeat) {
            $cadence = (int) ($data['cadence'] ?? Heartbeat::DEFAULT_CADENCE);
            $grace = (int) ($data['grace'] ?? Heartbeat::DEFAULT_GRACE);

            return [
                'name' => trim($data['name']),
                'type' => 'heartbeat',
                'url' => null,
                'host' => null,
                'port' => null,
                'interval_seconds' => $cadence,
                'timeout_seconds' => min((int) $data['timeout'], 30),
                'expected_status' => null,
                'keyword' => null,
                'cadence_seconds' => $cadence,
                'grace_seconds' => $grace,
                'machine_id' => $data['machine_id'] ?? null,
                'alerts' => (bool) $data['alerts'],
            ];
        }

        if ($data['interval'] < $min) {
            throw ValidationException::withMessages(['interval' => (Edition::selfHosted() ? 'This install checks at most every ' : 'Your plan checks at most every ').($min >= 60 ? ($min / 60).' minutes' : "{$min} seconds").'.']);
        }

        $http = $data['type'] === 'http';
        $dns = $data['type'] === 'dns';
        $host = $http ? (string) parse_url((string) $data['url'], PHP_URL_HOST) : (string) $data['host'];
        $origin = $http ? (string) $data['url'] : ($dns ? null : 'tcp://'.trim($host, '[]').':'.(int) $data['port']);
        if ($origin !== null) {
            try {
                $this->destinations->resolve(DestinationFeature::MonitorProbe, $origin);
            } catch (DestinationDenied $e) {
                throw ValidationException::withMessages([$http ? 'url' : 'host' => $e->reason === DestinationDenied::UNRESOLVED
                    ? "Couldn’t find {$host} in DNS."
                    : 'Private and internal addresses can’t be monitored from the panel.']);
            }
        }

        return [
            'name' => trim($data['name']),
            'type' => $data['type'],
            'url' => $http ? trim((string) $data['url']) : null,
            'host' => $http ? null : trim((string) $data['host']),
            'port' => $http || $dns ? null : (int) $data['port'],
            'interval_seconds' => (int) $data['interval'],
            'timeout_seconds' => min((int) $data['timeout'], (int) $data['interval']),
            'expected_status' => $http && isset($data['expected_status']) ? (int) $data['expected_status'] : null,
            'keyword' => $http && isset($data['keyword']) && trim($data['keyword']) !== '' ? trim($data['keyword']) : null,
            'expected_header_name' => $http && isset($data['expected_header_name']) && trim($data['expected_header_name']) !== ''
                ? trim($data['expected_header_name']) : null,
            'expected_header_value' => $http && isset($data['expected_header_value']) && trim($data['expected_header_value']) !== ''
                ? trim($data['expected_header_value']) : null,
            'follow_redirects' => $http && (bool) ($data['follow_redirects'] ?? false),
            'expected_redirect_location' => $http && isset($data['expected_redirect_location']) && trim($data['expected_redirect_location']) !== ''
                ? trim($data['expected_redirect_location']) : null,
            'expected_final_url' => $http && isset($data['expected_final_url']) && trim($data['expected_final_url']) !== ''
                ? trim($data['expected_final_url']) : null,
            'expected_final_origin' => $http && isset($data['expected_final_origin']) && trim($data['expected_final_origin']) !== ''
                ? trim($data['expected_final_origin']) : null,
            'dns_record_type' => $dns && isset($data['dns_record_type']) && trim($data['dns_record_type']) !== ''
                ? strtoupper(trim($data['dns_record_type'])) : null,
            'expected_dns_value' => $dns && isset($data['expected_dns_value']) && trim($data['expected_dns_value']) !== ''
                ? trim($data['expected_dns_value']) : null,
            'cadence_seconds' => null,
            'grace_seconds' => null,
            'machine_id' => $data['machine_id'] ?? null,
            'alerts' => (bool) $data['alerts'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function update(Monitor $monitor, array $data): bool
    {
        $wasHeartbeat = $monitor->isHeartbeat();
        $isHeartbeat = ($data['type'] ?? $monitor->type) === 'heartbeat';
        $changedTarget = $data['type'] !== $monitor->type || $data['url'] !== $monitor->url
            || $data['host'] !== $monitor->host || $data['port'] !== $monitor->port;
        $heartbeatTimingChanged = $isHeartbeat && $wasHeartbeat && (
            (int) ($data['cadence_seconds'] ?? $monitor->cadence_seconds) !== (int) $monitor->cadence_seconds
            || (int) ($data['grace_seconds'] ?? $monitor->grace_seconds) !== (int) $monitor->grace_seconds
        );

        // A cadence change invalidates the old schedule, not the last outcome.
        $changedProbe = $changedTarget || $heartbeatTimingChanged
            || $data['expected_status'] !== $monitor->expected_status
            || $data['keyword'] !== $monitor->keyword
            || $data['timeout_seconds'] !== $monitor->timeout_seconds
            || array_key_exists('expected_header_name', $data) && $data['expected_header_name'] !== $monitor->expected_header_name
            || array_key_exists('expected_header_value', $data) && $data['expected_header_value'] !== $monitor->expected_header_value
            || array_key_exists('follow_redirects', $data) && (bool) $data['follow_redirects'] !== (bool) $monitor->follow_redirects
            || array_key_exists('expected_redirect_location', $data) && $data['expected_redirect_location'] !== $monitor->expected_redirect_location
            || array_key_exists('expected_final_url', $data) && $data['expected_final_url'] !== $monitor->expected_final_url
            || array_key_exists('expected_final_origin', $data) && $data['expected_final_origin'] !== $monitor->expected_final_origin
            || array_key_exists('dns_record_type', $data) && $data['dns_record_type'] !== $monitor->dns_record_type
            || array_key_exists('expected_dns_value', $data) && $data['expected_dns_value'] !== $monitor->expected_dns_value;
        $changedSchedule = $changedProbe || $data['interval_seconds'] !== $monitor->interval_seconds;

        $monitor->fill($data);
        if ($changedTarget) {
            $reset = ['ssl_checked_at' => null, 'ssl_expires_at' => null, 'ssl_alerted_at' => null];
            if ($isHeartbeat) {
                $reset += ['status' => 'pending', 'last_error' => null, 'status_changed_at' => now()];
                if (! $wasHeartbeat) {
                    $reset += [
                        'cadence_seconds' => $data['cadence_seconds'] ?? Heartbeat::DEFAULT_CADENCE,
                        'grace_seconds' => $data['grace_seconds'] ?? Heartbeat::DEFAULT_GRACE,
                        'heartbeat_token_hash' => null,
                        'last_heartbeat_at' => null,
                        'last_heartbeat_result' => null,
                        'last_heartbeat_source' => null,
                        'last_heartbeat_message' => null,
                    ];
                }
            } elseif ($wasHeartbeat) {
                $reset += ['cadence_seconds' => null, 'grace_seconds' => null];
            }
            $monitor->forceFill($reset);
        }
        if ($changedProbe) {
            $monitor->failures = 0;
        }
        if ($changedSchedule) {
            $monitor->forceFill(['next_check_at' => now(), 'last_scheduled_check_at' => null]);
        }
        $monitor->save();

        return $changedTarget;
    }

    public static function pause(Monitor $monitor, bool $paused): void
    {
        if ($paused) {
            $monitor->openIncident()->first()?->update(['resolved_at' => now()]);
            $monitor->forceFill(['paused' => true, 'status' => 'pending', 'failures' => 0, 'status_changed_at' => now()])->save();
        } else {
            $monitor->forceFill([
                'paused' => false,
                'next_check_at' => now(),
                'last_scheduled_check_at' => null,
            ])->save();
        }
    }
}
