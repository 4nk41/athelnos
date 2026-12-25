<?php

namespace App\Support\Alerts;

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Monitors\AlertKinds;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Normalises the workspace's additive alert policy. An install with no policy
 * stored behaves exactly as before: every enabled channel receives every
 * event, disk and memory keep their existing defaults, and nothing escalates.
 */
final class AlertPolicy
{
    public const array SEVERITIES = ['info', 'warning', 'critical'];

    public const array CHANNELS = ['mail', 'webhook', 'chat'];

    public const array TARGET_TYPES = ['workspace', 'host', 'monitor', 'mount'];

    public const array SIGNALS = ['disk', 'memory', 'inode', 'io'];

    public const array DEFAULTS = [
        'disk' => ['critical' => 90, 'clear' => 85, 'min' => 1, 'max' => 100, 'unit' => 'percent'],
        'memory' => ['critical' => 92, 'clear' => 85, 'min' => 1, 'max' => 100, 'unit' => 'percent'],
        'inode' => ['critical' => 95, 'clear' => 90, 'min' => 1, 'max' => 100, 'unit' => 'percent'],
        'io' => ['critical' => 100, 'clear' => 60, 'min' => 1, 'max' => 100000, 'unit' => 'mbps'],
    ];

    public const array TELEMETRY_KEYS = ['telemetry_late_seconds', 'telemetry_degraded_seconds'];

    public const array SCALAR_KEYS = [
        'disk_critical', 'disk_clear', 'memory_critical', 'memory_clear',
        'inode_critical', 'inode_clear', 'io_critical', 'io_clear',
        'telemetry_late_seconds', 'telemetry_degraded_seconds',
    ];

    public const array ESCALATION_DEFAULTS = [
        'enabled' => false,
        'after_seconds' => 900,
        'severity' => 'critical',
        'channels' => self::CHANNELS,
    ];

    /** @return list<array{event: string|null, kind: string|null, severity: string|null, target_type: string|null, target: string|null, channels: list<string>, enabled: bool}> */
    public static function routing(Workspace $workspace): array
    {
        $raw = $workspace->alert_routing;
        if (! is_array($raw)) {
            return [];
        }

        $rules = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $channels = self::channels($entry['channels'] ?? []);
            $rules[] = [
                'event' => self::stringOrNull($entry['event'] ?? null),
                'kind' => self::stringOrNull($entry['kind'] ?? null),
                'severity' => self::stringOrNull($entry['severity'] ?? null),
                'target_type' => self::stringOrNull($entry['target_type'] ?? null),
                'target' => self::stringOrNull($entry['target'] ?? null),
                'channels' => $channels,
                'enabled' => ($entry['enabled'] ?? true) !== false,
            ];
        }

        return $rules;
    }

    /** @return array<string, mixed> */
    public static function thresholds(Workspace $workspace): array
    {
        $raw = $workspace->alert_thresholds;

        return is_array($raw) ? $raw : [];
    }

    /** @return array{enabled: bool, after_seconds: int, severity: string, channels: list<string>} */
    public static function escalation(Workspace $workspace): array
    {
        $raw = is_array($workspace->alert_escalation) ? $workspace->alert_escalation : [];

        return [
            'enabled' => ($raw['enabled'] ?? false) === true,
            'after_seconds' => is_numeric($raw['after_seconds'] ?? null) ? max(60, min(86400, (int) $raw['after_seconds'])) : self::ESCALATION_DEFAULTS['after_seconds'],
            'severity' => is_string($raw['severity'] ?? null) && in_array($raw['severity'], [...self::SEVERITIES, 'any'], true) ? $raw['severity'] : self::ESCALATION_DEFAULTS['severity'],
            'channels' => array_key_exists('channels', $raw) ? self::channels($raw['channels']) : self::ESCALATION_DEFAULTS['channels'],
        ];
    }

    /**
     * The effective threshold for one host and optional mount. Precedence is
     * mount override, host override, global override, then the baseline.
     *
     * @return array{critical: int|null, clear: int|null, configured: bool}
     */
    public static function thresholdFor(Workspace $workspace, Machine $machine, ?string $mount, string $signal): array
    {
        $base = self::DEFAULTS[$signal] ?? null;
        if ($base === null) {
            return ['critical' => null, 'clear' => null, 'configured' => false];
        }

        $raw = self::thresholds($workspace);
        $configured = false;
        $critical = $signal === 'inode' || $signal === 'io' ? null : $base['critical'];
        $clear = $signal === 'inode' || $signal === 'io' ? null : $base['clear'];

        $apply = function (mixed $scope) use (&$critical, &$clear, &$configured, $signal): void {
            if (! is_array($scope)) {
                return;
            }
            $criticalKey = $signal.'_critical';
            $clearKey = $signal.'_clear';
            if (array_key_exists($criticalKey, $scope)) {
                $critical = is_numeric($scope[$criticalKey]) ? (int) $scope[$criticalKey] : $critical;
                $configured = true;
            }
            if (array_key_exists($clearKey, $scope)) {
                $clear = is_numeric($scope[$clearKey]) ? (int) $scope[$clearKey] : $clear;
                $configured = true;
            }
        };

        $apply($raw);

        $hostKey = self::hostKey($machine, $raw['hosts'] ?? []);
        $host = $hostKey !== null ? ($raw['hosts'][$hostKey] ?? null) : null;
        $apply($host);

        if ($mount !== null) {
            $mounts = $raw['mounts'] ?? null;
            if (is_array($mounts) && array_key_exists($mount, $mounts)) {
                $apply($mounts[$mount]);
            }
            $hostMounts = is_array($host) ? ($host['mounts'] ?? null) : null;
            if (is_array($hostMounts) && array_key_exists($mount, $hostMounts)) {
                $apply($hostMounts[$mount]);
            }
        }

        if ($critical !== null && $clear === null) {
            $clear = max(0, $critical - 5);
        }
        if ($critical !== null && $clear !== null && $clear >= $critical) {
            $clear = max(0, $critical - 1);
        }

        return ['critical' => $critical, 'clear' => $clear, 'configured' => $configured];
    }

    public static function hasSignalConfig(Workspace $workspace, Machine $machine, string $signal): bool
    {
        if (self::thresholdFor($workspace, $machine, null, $signal)['configured']) {
            return true;
        }

        $raw = self::thresholds($workspace);
        $criticalKey = $signal.'_critical';
        $clearKey = $signal.'_clear';
        foreach (is_array($raw['mounts'] ?? null) ? $raw['mounts'] : [] as $scope) {
            if (is_array($scope) && (array_key_exists($criticalKey, $scope) || array_key_exists($clearKey, $scope))) {
                return true;
            }
        }
        $hostKey = self::hostKey($machine, $raw['hosts'] ?? []);
        $host = $hostKey !== null ? ($raw['hosts'][$hostKey] ?? null) : null;
        if (is_array($host)) {
            foreach (is_array($host['mounts'] ?? null) ? $host['mounts'] : [] as $scope) {
                if (is_array($scope) && (array_key_exists($criticalKey, $scope) || array_key_exists($clearKey, $scope))) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function scalarThreshold(Workspace $workspace, Machine $machine, string $key): ?int
    {
        if (! in_array($key, self::TELEMETRY_KEYS, true)) {
            return null;
        }
        $raw = self::thresholds($workspace);
        $value = array_key_exists($key, $raw) && is_numeric($raw[$key]) ? (int) $raw[$key] : null;
        $hostKey = self::hostKey($machine, $raw['hosts'] ?? []);
        $host = $hostKey !== null ? ($raw['hosts'][$hostKey] ?? null) : null;
        if (is_array($host) && array_key_exists($key, $host) && is_numeric($host[$key])) {
            $value = (int) $host[$key];
        }

        return $value !== null && $value > 0 ? $value : null;
    }

    /**
     * @return array{
     *     routing: list<array{event: string|null, kind: string|null, severity: string|null, target_type: string|null, target: string|null, channels: list<string>, enabled: bool}>,
     *     thresholds: array<string, mixed>,
     *     escalation: array{enabled: bool, after_seconds: int, severity: string, channels: list<string>},
     *     thresholdDefaults: array<string, array{critical: int, clear: int, unit: string}>
     * }
     */
    public static function props(Workspace $workspace): array
    {
        return [
            'routing' => self::routing($workspace),
            'thresholds' => self::thresholds($workspace),
            'escalation' => self::escalation($workspace),
            'thresholdDefaults' => array_map(fn (array $default) => [
                'critical' => $default['critical'],
                'clear' => $default['clear'],
                'unit' => $default['unit'],
            ], self::DEFAULTS),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validateInput(array $input, Workspace $workspace): array
    {
        $validated = [];

        if (array_key_exists('routing', $input)) {
            $validated['alert_routing'] = self::validateRouting($input['routing'], $workspace);
        }
        if (array_key_exists('thresholds', $input)) {
            $validated['alert_thresholds'] = self::validateThresholds($input['thresholds'], $workspace);
        }
        if (array_key_exists('escalation', $input)) {
            $validated['alert_escalation'] = self::validateEscalation($input['escalation']);
        }

        return $validated;
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public static function validateRouting(mixed $raw, Workspace $workspace): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['routing' => 'Routing rules must be a list.']);
        }

        $data = Validator::make(['routing' => $raw], [
            'routing' => ['array', 'max:100'],
            'routing.*' => ['array'],
            'routing.*.event' => ['nullable', 'string', 'max:60'],
            'routing.*.kind' => ['nullable', 'string', Rule::in(AlertKinds::keys())],
            'routing.*.severity' => ['nullable', 'string', Rule::in(self::SEVERITIES)],
            'routing.*.target_type' => ['nullable', 'string', Rule::in(self::TARGET_TYPES)],
            'routing.*.target' => ['nullable', 'string', 'max:200'],
            'routing.*.channels' => ['sometimes', 'array', 'max:4'],
            'routing.*.channels.*' => ['string', Rule::in(['mail', 'email', 'webhook', 'chat', 'telegram'])],
            'routing.*.enabled' => ['sometimes', 'boolean'],
        ])->validate()['routing'];

        $rules = [];
        foreach ($data as $index => $rule) {
            $targetType = self::stringOrNull($rule['target_type'] ?? null);
            $target = self::stringOrNull($rule['target'] ?? null);
            if ($target !== null && $targetType === null) {
                throw ValidationException::withMessages(["routing.{$index}.target_type" => 'Choose what the target is: a host, monitor, mount or workspace.']);
            }
            if ($target !== null && ! self::targetExists($workspace, $targetType, $target)) {
                throw ValidationException::withMessages(["routing.{$index}.target" => 'That target is not in this workspace.']);
            }
            $rules[] = [
                'event' => self::stringOrNull($rule['event'] ?? null),
                'kind' => self::stringOrNull($rule['kind'] ?? null),
                'severity' => self::stringOrNull($rule['severity'] ?? null),
                'target_type' => $targetType,
                'target' => $target,
                'channels' => self::channels($rule['channels'] ?? []),
                'enabled' => ($rule['enabled'] ?? true) !== false,
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validateThresholds(mixed $raw, Workspace $workspace): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['thresholds' => 'Thresholds must be an object.']);
        }

        $rules = [
            'thresholds' => ['array'],
            'thresholds.hosts' => ['sometimes', 'array', 'max:50'],
            'thresholds.hosts.*' => ['array'],
            'thresholds.hosts.*.mounts' => ['sometimes', 'array', 'max:50'],
            'thresholds.hosts.*.mounts.*' => ['array'],
            'thresholds.mounts' => ['sometimes', 'array', 'max:50'],
            'thresholds.mounts.*' => ['array'],
        ];
        foreach (self::scalarRules() as $key => $rule) {
            $rules["thresholds.{$key}"] = $rule;
            $rules["thresholds.hosts.*.{$key}"] = $rule;
            $rules["thresholds.mounts.*.{$key}"] = $rule;
            $rules["thresholds.hosts.*.mounts.*.{$key}"] = $rule;
        }

        self::assertKnownThresholdKeys($raw, 'thresholds', ['hosts', 'mounts']);
        foreach (is_array($raw['hosts'] ?? null) ? $raw['hosts'] : [] as $hostKey => $hostScope) {
            if (! is_array($hostScope)) {
                continue;
            }
            self::assertKnownThresholdKeys($hostScope, "thresholds.hosts.{$hostKey}", ['mounts']);
            foreach (is_array($hostScope['mounts'] ?? null) ? $hostScope['mounts'] : [] as $mount => $mountScope) {
                if (is_array($mountScope)) {
                    self::assertKnownThresholdKeys($mountScope, "thresholds.hosts.{$hostKey}.mounts.{$mount}");
                }
            }
        }
        foreach (is_array($raw['mounts'] ?? null) ? $raw['mounts'] : [] as $mount => $mountScope) {
            if (is_array($mountScope)) {
                self::assertKnownThresholdKeys($mountScope, "thresholds.mounts.{$mount}");
            }
        }

        $data = Validator::make(['thresholds' => $raw], $rules)->validate()['thresholds'];
        self::assertKnownThresholdKeys($data, 'thresholds', ['hosts', 'mounts']);

        foreach ($data['hosts'] ?? [] as $hostKey => $scope) {
            if (! is_array($scope)) {
                continue;
            }
            $hostKey = (string) $hostKey;
            if (! self::hostExists($workspace, $hostKey)) {
                throw ValidationException::withMessages(["thresholds.hosts.{$hostKey}" => 'That host is not in this workspace.']);
            }
            self::assertKnownThresholdKeys($scope, "thresholds.hosts.{$hostKey}", ['mounts']);
            foreach ($scope['mounts'] ?? [] as $mount => $mountScope) {
                if (is_array($mountScope)) {
                    self::assertKnownThresholdKeys($mountScope, "thresholds.hosts.{$hostKey}.mounts.{$mount}");
                }
            }
        }
        foreach ($data['mounts'] ?? [] as $mount => $scope) {
            if (is_array($scope)) {
                self::assertKnownThresholdKeys($scope, "thresholds.mounts.{$mount}");
            }
        }

        $normalized = [];
        foreach (self::scalarRules() as $key => $_) {
            if (array_key_exists($key, $data)) {
                $normalized[$key] = (int) $data[$key];
            }
        }
        if (isset($data['hosts']) && is_array($data['hosts'])) {
            $normalized['hosts'] = [];
            foreach ($data['hosts'] as $hostKey => $scope) {
                $normalized['hosts'][(string) $hostKey] = self::normalizeThresholdScope($scope);
            }
        }
        if (isset($data['mounts']) && is_array($data['mounts'])) {
            $normalized['mounts'] = [];
            foreach ($data['mounts'] as $mount => $scope) {
                $mount = (string) $mount;
                if ($mount === '' || strlen($mount) > 200) {
                    throw ValidationException::withMessages(["thresholds.mounts.{$mount}" => 'Enter a mount path up to 200 characters.']);
                }
                $normalized['mounts'][$mount] = self::normalizeThresholdScope($scope);
            }
        }

        self::assertHysteresis($normalized, $workspace);

        return $normalized;
    }

    /**
     * @return array{enabled: bool, after_seconds: int, severity: string, channels: list<string>}
     *
     * @throws ValidationException
     */
    public static function validateEscalation(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return self::ESCALATION_DEFAULTS;
        }
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['escalation' => 'Escalation settings must be an object.']);
        }

        $data = Validator::make(['escalation' => $raw], [
            'escalation.enabled' => ['sometimes', 'boolean'],
            'escalation.after_seconds' => ['sometimes', 'integer', 'between:60,86400'],
            'escalation.severity' => ['sometimes', 'string', Rule::in([...self::SEVERITIES, 'any'])],
            'escalation.channels' => ['sometimes', 'array', 'max:3'],
            'escalation.channels.*' => ['string', Rule::in(['mail', 'email', 'webhook', 'chat', 'telegram'])],
        ])->validate()['escalation'];

        $enabled = ($data['enabled'] ?? false) === true;
        $after = isset($data['after_seconds']) ? (int) $data['after_seconds'] : self::ESCALATION_DEFAULTS['after_seconds'];
        $severity = $data['severity'] ?? self::ESCALATION_DEFAULTS['severity'];
        $channels = array_key_exists('channels', $data) ? self::channels($data['channels']) : self::ESCALATION_DEFAULTS['channels'];

        if ($enabled && $channels === []) {
            throw ValidationException::withMessages(['escalation.channels' => 'Choose at least one channel to escalate to.']);
        }

        return ['enabled' => $enabled, 'after_seconds' => $after, 'severity' => $severity, 'channels' => $channels];
    }

    /** @return list<string> */
    public static function channels(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $channels = [];
        foreach ($raw as $channel) {
            if (! is_string($channel)) {
                continue;
            }
            $normalized = match (strtolower($channel)) {
                'mail', 'email' => 'mail',
                'webhook' => 'webhook',
                'chat', 'telegram' => 'chat',
                default => null,
            };
            if ($normalized !== null) {
                $channels[] = $normalized;
            }
        }

        return array_values(array_unique($channels));
    }

    /** @return array<string, list<string>> */
    private static function scalarRules(): array
    {
        return [
            'disk_critical' => ['sometimes', 'integer', 'between:1,100'],
            'disk_clear' => ['sometimes', 'integer', 'between:1,100'],
            'memory_critical' => ['sometimes', 'integer', 'between:1,100'],
            'memory_clear' => ['sometimes', 'integer', 'between:1,100'],
            'inode_critical' => ['sometimes', 'integer', 'between:1,100'],
            'inode_clear' => ['sometimes', 'integer', 'between:1,100'],
            'io_critical' => ['sometimes', 'integer', 'between:1,100000'],
            'io_clear' => ['sometimes', 'integer', 'between:1,100000'],
            'telemetry_late_seconds' => ['sometimes', 'integer', 'between:30,86400'],
            'telemetry_degraded_seconds' => ['sometimes', 'integer', 'between:30,86400'],
        ];
    }

    /** @param array<string, mixed> $scope
     *  @return array<string, mixed> */
    private static function normalizeThresholdScope(array $scope): array
    {
        $normalized = [];
        foreach (self::SCALAR_KEYS as $key) {
            if (array_key_exists($key, $scope)) {
                $normalized[$key] = (int) $scope[$key];
            }
        }
        if (isset($scope['mounts']) && is_array($scope['mounts'])) {
            $normalized['mounts'] = [];
            foreach ($scope['mounts'] as $mount => $mountScope) {
                if (is_array($mountScope)) {
                    $normalized['mounts'][(string) $mount] = self::normalizeThresholdScope($mountScope);
                }
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $extra
     *
     * @throws ValidationException
     */
    private static function assertKnownThresholdKeys(array $raw, string $attribute, array $extra = []): void
    {
        $allowed = [...self::SCALAR_KEYS, ...$extra];
        foreach (array_keys($raw) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw ValidationException::withMessages(["{$attribute}.{$key}" => 'Unknown threshold setting.']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $thresholds
     *
     * @throws ValidationException
     */
    private static function assertHysteresis(array $thresholds, Workspace $workspace): void
    {
        $check = function (array $scope, array $inherited, string $path) use (&$check): array {
            $effective = $inherited;
            foreach (self::SCALAR_KEYS as $key) {
                if (array_key_exists($key, $scope)) {
                    $effective[$key] = (int) $scope[$key];
                }
            }
            foreach (self::SIGNALS as $signal) {
                $critical = $effective[$signal.'_critical'] ?? null;
                $clear = $effective[$signal.'_clear'] ?? null;
                if ($critical === null && $clear !== null && in_array($signal, ['disk', 'memory'], true)) {
                    $critical = self::DEFAULTS[$signal]['critical'];
                }
                if ($critical === null) {
                    continue;
                }
                if ($clear === null) {
                    $clear = max(0, (int) $critical - 5);
                }
                if ((int) $clear >= (int) $critical) {
                    throw ValidationException::withMessages([$path.'.'.$signal.'_clear' => 'The clear threshold must be lower than the critical threshold.']);
                }
            }
            if (isset($scope['mounts']) && is_array($scope['mounts'])) {
                foreach ($scope['mounts'] as $mount => $mountScope) {
                    if (is_array($mountScope)) {
                        $check($mountScope, $effective, $path.'.mounts.'.$mount);
                    }
                }
            }

            return $effective;
        };

        $global = $check($thresholds, [], 'thresholds');
        foreach ($thresholds['hosts'] ?? [] as $host => $hostScope) {
            if (! is_array($hostScope)) {
                continue;
            }
            $hostEffective = $check(array_diff_key($hostScope, ['mounts' => true]), $global, "thresholds.hosts.{$host}");
            foreach ($hostScope['mounts'] ?? [] as $mount => $mountScope) {
                if (is_array($mountScope)) {
                    $check($mountScope, $hostEffective, "thresholds.hosts.{$host}.mounts.{$mount}");
                }
            }
        }
        foreach ($thresholds['mounts'] ?? [] as $mount => $mountScope) {
            if (is_array($mountScope)) {
                $check($mountScope, $global, "thresholds.mounts.{$mount}");
            }
        }
    }

    /** @param array<string, mixed> $hosts */
    private static function hostKey(Machine $machine, array $hosts): ?string
    {
        foreach (array_keys($hosts) as $key) {
            $key = (string) $key;
            if ($key === (string) $machine->id || $key === $machine->name) {
                return $key;
            }
        }

        return null;
    }

    private static function hostExists(Workspace $workspace, string $key): bool
    {
        return $workspace->machines()->where(function ($query) use ($key): void {
            $query->where('name', $key);
            if (ctype_digit($key)) {
                $query->orWhere('id', (int) $key);
            }
        })->exists();
    }

    private static function targetExists(Workspace $workspace, ?string $type, string $target): bool
    {
        return match ($type) {
            'host' => self::hostExists($workspace, $target),
            'monitor' => $workspace->monitors()->where(function ($query) use ($target): void {
                $query->where('name', $target);
                if (ctype_digit($target)) {
                    $query->orWhere('id', (int) $target);
                }
            })->exists(),
            'workspace' => $target === (string) $workspace->id || $target === $workspace->slug,
            default => true,
        };
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
