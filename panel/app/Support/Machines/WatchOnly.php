<?php

namespace App\Support\Machines;

use App\Models\Machine;

/**
 * Explicit watch-only capability states derived from existing panel settings
 * and service capability fields. Watch-only means observation and scanning
 * only: command execution and lifecycle actions stay disabled.
 */
final class WatchOnly
{
    public const string MODE_WATCH_ONLY = 'watch_only';

    public const string MODE_MANAGED = 'managed';

    public const string OBSERVE_ONLY = 'observe_only';

    public const string COMMAND_EXEC_DISABLED = 'command_exec_disabled';

    public const string LIFECYCLE_DISABLED = 'lifecycle_disabled';

    public const string SCAN_ONLY = 'scan_only';

    public const string PANEL_MESSAGE = 'Sending work to machines isn’t turned on for this panel.';

    public const string PANEL_WATCH_MESSAGE = 'This panel is in watch-only mode: it can observe and scan machines, its typed diagnostics and check results, but command execution and lifecycle actions are disabled. Set DAEMON_COMMANDS_ENABLED=true to enable them.';

    /** @var list<string> */
    public const array SERVICE_GUARDED_KINDS = [
        'service_action', 'service_exec', 'service_remove', 'service_repair', 'service_clone',
        'adopt', 'database_query', 'deploy', 'release', 'rollback', 'scale', 'image_update',
    ];

    /** @var list<string> */
    private const array READ_OPERATIONS = ['logs', 'inspect', 'service_logs', 'service_inspect', 'status'];

    /** @return array<string, mixed> */
    public static function machineState(Machine $machine): array
    {
        if (! (bool) config('daemon.commands_enabled')) {
            return self::state(true, 'panel_read_only', self::PANEL_WATCH_MESSAGE);
        }

        return self::state(false, null, null);
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    public static function serviceState(Machine $machine, array $service): array
    {
        if (! (bool) config('daemon.commands_enabled')) {
            return self::state(true, 'panel_read_only', self::PANEL_WATCH_MESSAGE);
        }

        $label = self::serviceLabel($service);

        if (self::explicitlyWatchOnly($service)) {
            return self::state(true, 'service_watch_only', self::serviceMessage($machine, $label));
        }

        if (! self::hasLifecycleCapability($service)) {
            return self::state(true, 'lifecycle_capability_missing', self::serviceMessage($machine, $label));
        }

        return self::state(false, null, null);
    }

    /**
     * Fields merged into machine props for MCP, API and UI.
     *
     * @return array<string, mixed>
     */
    public static function machine(Machine $machine): array
    {
        $state = self::machineState($machine);

        return [
            'watchOnly' => $state['watchOnly'],
            'capabilityStates' => $state['states'],
            'watch' => $state,
        ];
    }

    /**
     * Fields merged into service props for MCP, API and UI.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    public static function service(Machine $machine, array $service): array
    {
        $state = self::serviceState($machine, $service);

        return [
            'watchOnly' => $state['watchOnly'],
            'capabilityStates' => $state['states'],
            'watch' => $state,
        ];
    }

    public static function isMachineWatchOnly(Machine $machine): bool
    {
        return ! (bool) config('daemon.commands_enabled');
    }

    /** @param  array<string, mixed>|null  $service */
    public static function isServiceWatchOnly(Machine $machine, ?array $service): bool
    {
        return $service !== null && (bool) self::serviceState($machine, $service)['watchOnly'];
    }

    /**
     * Why a machine-level action is refused, or null when it can proceed.
     */
    public static function machineRefusal(Machine $machine, ?string $operation = null): ?string
    {
        if (! self::isMachineWatchOnly($machine)) {
            return null;
        }

        return self::PANEL_MESSAGE;
    }

    /**
     * Why a service-level action is refused, or null when it can proceed.
     * Read-only observations (logs, inspect, status) stay available on a
     * service-level watch-only service while the panel allows machine work.
     *
     * @param  array<string, mixed>  $service
     */
    public static function serviceRefusal(Machine $machine, array $service, ?string $operation = null): ?string
    {
        if (self::isMachineWatchOnly($machine)) {
            return self::PANEL_MESSAGE;
        }

        $state = self::serviceState($machine, $service);
        if (! (bool) $state['watchOnly']) {
            return null;
        }
        if (in_array($operation, self::READ_OPERATIONS, true)) {
            return null;
        }

        return (string) $state['message'];
    }

    /**
     * @param  array<string, mixed>  $service
     */
    public static function guardService(Machine $machine, array $service, ?string $operation = null): void
    {
        if (($reason = self::serviceRefusal($machine, $service, $operation)) !== null) {
            throw new \RuntimeException($reason);
        }
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>|null
     */
    public static function findService(Machine $machine, ?string $reference, array $job = []): ?array
    {
        $reference = trim((string) ($reference ?? ($job['service'] ?? '')));
        if ($reference === '') {
            return null;
        }

        foreach (is_array($machine->inventory['services'] ?? null) ? $machine->inventory['services'] : [] as $service) {
            if (! is_array($service)) {
                continue;
            }
            foreach (['key', 'name', 'app', 'label', 'display'] as $field) {
                if (is_string($service[$field] ?? null) && trim($service[$field]) === $reference) {
                    return $service;
                }
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function state(bool $watchOnly, ?string $reason, ?string $message): array
    {
        return [
            'mode' => $watchOnly ? self::MODE_WATCH_ONLY : self::MODE_MANAGED,
            'watchOnly' => $watchOnly,
            'observeOnly' => $watchOnly,
            'scanOnly' => $watchOnly,
            'commandExecEnabled' => ! $watchOnly,
            'lifecycleEnabled' => ! $watchOnly,
            'states' => $watchOnly
                ? [self::OBSERVE_ONLY, self::COMMAND_EXEC_DISABLED, self::LIFECYCLE_DISABLED, self::SCAN_ONLY]
                : [],
            'reason' => $reason,
            'message' => $message,
        ];
    }

    /** @param  array<string, mixed>  $service */
    private static function hasLifecycleCapability(array $service): bool
    {
        if (! array_key_exists('capabilities', $service)) {
            // Older daemons and legacy fixtures omit capabilities. A created
            // service or an already managed service keeps its current
            // semantics; explicit capability lists are authoritative.
            return true;
        }

        $capabilities = $service['capabilities'] ?? null;
        if (! is_array($capabilities)) {
            return false;
        }

        foreach ($capabilities as $capability) {
            if (is_string($capability) && in_array(strtolower(trim($capability)), ['lifecycle', 'lifecycle_actions'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $service */
    private static function explicitlyWatchOnly(array $service): bool
    {
        foreach (['watch_only', 'watchOnly', 'observe_only', 'scan_only'] as $field) {
            if (self::truthy($service[$field] ?? null)) {
                return true;
            }
        }

        $details = is_array($service['details'] ?? null) ? $service['details'] : [];
        foreach (['watch_only', 'observe_only', 'scan_only'] as $field) {
            if (self::truthy($details[$field] ?? null)) {
                return true;
            }
        }

        foreach ([$service['mode'] ?? null, $service['capability_mode'] ?? null, $details['mode'] ?? null, $details['capability_mode'] ?? null] as $mode) {
            if (is_string($mode) && in_array(strtolower(trim($mode)), ['watch_only', 'watch-only', 'observe_only', 'observe-only', 'scan_only', 'scan-only'], true)) {
                return true;
            }
        }

        $capabilities = is_array($service['capabilities'] ?? null) ? $service['capabilities'] : [];
        foreach ($capabilities as $capability) {
            if (is_string($capability) && in_array(strtolower(trim($capability)), ['watch_only', 'observe_only', 'scan_only'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes'], true));
    }

    /** @param  array<string, mixed>  $service */
    private static function serviceLabel(array $service): string
    {
        foreach (['display', 'label', 'name', 'key'] as $field) {
            if (is_string($service[$field] ?? null) && trim($service[$field]) !== '') {
                return trim($service[$field]);
            }
        }

        return 'This service';
    }

    private static function serviceMessage(Machine $machine, string $label): string
    {
        return "{$label} on {$machine->name} is watch-only (observation only): command execution and lifecycle actions are disabled for it. AthelnOS can only observe, scan and store typed diagnostics for it.";
    }
}
