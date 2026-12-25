<?php

namespace App\Support\Alerts;

use App\Models\Monitor;
use App\Models\Workspace;
use App\Support\Monitors\AlertKinds;

/**
 * Picks the channels an event may use from the workspace's additive routing
 * rules. With no matching rule, every channel stays enabled as before.
 */
final class AlertRouter
{
    public const array ALL_CHANNELS = ['mail', 'webhook', 'chat'];

    public static function severityFor(string $event, bool $bad, ?string $given = null): string
    {
        if (is_string($given) && in_array($given, AlertPolicy::SEVERITIES, true)) {
            return $given;
        }
        if (! $bad) {
            return 'info';
        }

        return match (true) {
            str_contains($event, 'certificate'),
            str_contains($event, 'telemetry.late'),
            str_contains($event, 'telemetry.degraded'),
            str_starts_with($event, 'daemon.update_waiting'),
            str_starts_with($event, 'security.') => 'warning',
            default => 'critical',
        };
    }

    /**
     * All scopes an event belongs to, so one rule can name a host, monitor,
     * mount or the workspace.
     *
     * @param  array<string, mixed>  $extra
     * @return list<array{type: string, keys: list<string>}>
     */
    public static function scopes(string $event, array $extra = [], ?Monitor $monitor = null, ?Workspace $workspace = null): array
    {
        $scopes = [];

        $monitorExtra = is_array($extra['monitor'] ?? null) ? $extra['monitor'] : [];
        $monitorId = $monitorExtra['id'] ?? $monitor?->id;
        $monitorName = $monitorExtra['name'] ?? $monitor?->name;
        if ((str_starts_with($event, 'monitor.') || str_starts_with($event, 'certificate.') || $monitorExtra !== [])
            && ($monitorId !== null || $monitorName !== null)) {
            $keys = [];
            if (is_scalar($monitorId)) {
                $keys[] = (string) $monitorId;
            }
            if (is_scalar($monitorName)) {
                $keys[] = (string) $monitorName;
            }
            $scopes[] = ['type' => 'monitor', 'keys' => array_values(array_unique($keys))];
        }

        $machine = is_array($extra['machine'] ?? null) ? $extra['machine'] : [];
        if ($machine !== []) {
            $keys = [];
            foreach (['id', 'name'] as $field) {
                if (is_scalar($machine[$field] ?? null) && (string) $machine[$field] !== '') {
                    $keys[] = (string) $machine[$field];
                }
            }
            if ($keys !== []) {
                $scopes[] = ['type' => 'host', 'keys' => array_values(array_unique($keys))];
            }
        }

        $mount = $extra['mount'] ?? ($machine['mount'] ?? null);
        if (is_string($mount) && trim($mount) !== '') {
            $scopes[] = ['type' => 'mount', 'keys' => [trim($mount)]];
        }

        $workspaceKeys = [];
        $extraWorkspace = $extra['workspace'] ?? null;
        if (is_array($extraWorkspace)) {
            foreach (['id', 'slug'] as $field) {
                if (is_scalar($extraWorkspace[$field] ?? null) && (string) $extraWorkspace[$field] !== '') {
                    $workspaceKeys[] = (string) $extraWorkspace[$field];
                }
            }
        }
        if ($workspace instanceof Workspace) {
            $workspaceKeys[] = (string) $workspace->id;
            if ($workspace->slug !== '') {
                $workspaceKeys[] = $workspace->slug;
            }
        }
        if ($workspaceKeys !== []) {
            $scopes[] = ['type' => 'workspace', 'keys' => array_values(array_unique($workspaceKeys))];
        }

        return $scopes;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{type: string|null, key: string|null}
     */
    public static function primaryTarget(string $event, array $extra = [], ?Monitor $monitor = null, ?Workspace $workspace = null): array
    {
        $scopes = self::scopes($event, $extra, $monitor, $workspace);
        foreach (['monitor', 'host', 'mount', 'workspace'] as $type) {
            foreach ($scopes as $scope) {
                if ($scope['type'] === $type && $scope['keys'] !== []) {
                    return ['type' => $type, 'key' => $scope['keys'][0]];
                }
            }
        }

        return ['type' => null, 'key' => null];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return list<string>
     */
    public static function channelsFor(Workspace $workspace, string $event, string $severity, array $extra = [], ?Monitor $monitor = null): array
    {
        $rules = AlertPolicy::routing($workspace);
        if ($rules === []) {
            return self::ALL_CHANNELS;
        }

        $scopes = self::scopes($event, $extra, $monitor, $workspace);
        $kind = AlertKinds::of($event);
        $matched = [];
        foreach ($rules as $rule) {
            if (! $rule['enabled']) {
                continue;
            }
            if ($rule['event'] !== null && $rule['event'] !== $event) {
                continue;
            }
            if ($rule['kind'] !== null && $rule['kind'] !== $kind) {
                continue;
            }
            if ($rule['severity'] !== null && $rule['severity'] !== $severity) {
                continue;
            }
            if ($rule['target_type'] !== null || $rule['target'] !== null) {
                $found = false;
                foreach ($scopes as $scope) {
                    if ($rule['target_type'] !== null && $scope['type'] !== $rule['target_type']) {
                        continue;
                    }
                    if ($rule['target'] !== null && ! in_array($rule['target'], $scope['keys'], true)) {
                        continue;
                    }
                    $found = true;
                    break;
                }
                if (! $found) {
                    continue;
                }
            }
            $matched[] = $rule;
        }

        if ($matched === []) {
            return self::ALL_CHANNELS;
        }

        $channels = [];
        foreach ($matched as $rule) {
            foreach ($rule['channels'] as $channel) {
                $channels[] = $channel;
            }
        }

        return array_values(array_unique($channels));
    }

    /** @param  array<string, mixed>  $extra */
    public static function allows(Workspace $workspace, string $event, string $severity, string $channel, array $extra = [], ?Monitor $monitor = null): bool
    {
        return in_array($channel, self::channelsFor($workspace, $event, $severity, $extra, $monitor), true);
    }
}
