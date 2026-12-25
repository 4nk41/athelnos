<?php

namespace App\Console\Commands;

use App\Support\Install\SelfHostedReadiness as Readiness;
use Illuminate\Console\Command;
use JsonException;

class SelfHostedReadiness extends Command
{
    protected $signature = 'self-host:readiness
        {--json : Emit machine-readable JSON}
        {--expect-install-ready= : Explicit intended DAEMON_INSTALL_READY boolean, true or false}
        {--expect-commands-enabled= : Explicit intended DAEMON_COMMANDS_ENABLED boolean, true or false}';

    protected $description = 'Report self-hosted component readiness evidence';

    public function handle(): int
    {
        $report = Readiness::report([
            'install_ready' => $this->expected($this->option('expect-install-ready')),
            'commands_enabled' => $this->expected($this->option('expect-commands-enabled')),
        ]);

        if ($this->option('json')) {
            try {
                $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->error('Could not encode the readiness report.');

                return self::FAILURE;
            }

            $this->line($json);

            return self::SUCCESS;
        }

        $this->renderHuman($report);

        return self::SUCCESS;
    }

    private function expected(mixed $value): ?bool
    {
        if (! is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            'true' => true,
            'false' => false,
            default => null,
        };
    }

    /** @param array<string, mixed> $report */
    private function renderHuman(array $report): void
    {
        $this->line('Self-hosted readiness ('.(is_string($report['checked_at'] ?? null) ? $report['checked_at'] : 'unknown').')');

        $components = is_array($report['components'] ?? null) ? $report['components'] : [];
        foreach (['web', 'queue', 'scheduler', 'gateway', 'tls'] as $name) {
            $component = is_array($components[$name] ?? null) ? $components[$name] : [];
            $line = $name.': '.(is_string($component['status'] ?? null) ? $component['status'] : 'unknown');

            if (is_string($component['mode'] ?? null)) {
                $line .= ' ['.$component['mode'].']';
            }
            if (is_string($component['evidence_at'] ?? null)) {
                $line .= ' evidence='.$component['evidence_at'];
            }
            if (is_bool($component['stale'] ?? null)) {
                $line .= ' stale='.($component['stale'] ? 'yes' : 'no');
            }
            if (is_int($component['age_seconds'] ?? null)) {
                $line .= ' age='.$component['age_seconds'].'s';
            }
            if (is_string($component['note'] ?? null)) {
                $line .= ' '.$component['note'];
            }
            if (is_string($component['limitation'] ?? null)) {
                $line .= ' Note: '.$component['limitation'];
            }

            $this->line($line);
        }

        $settings = is_array($report['settings'] ?? null) ? $report['settings'] : [];
        $keys = is_array($settings['keys'] ?? null) ? $settings['keys'] : [];
        $defaults = is_array($settings['defaults'] ?? null) ? $settings['defaults'] : [];
        $expected = is_array($settings['expected'] ?? null) ? $settings['expected'] : [];
        $mismatch = is_array($settings['mismatch'] ?? null) ? $settings['mismatch'] : [];

        foreach (['install_ready', 'commands_enabled'] as $key) {
            $value = (bool) ($settings[$key] ?? false);
            $default = (bool) ($defaults[$key] ?? false);
            $name = is_string($keys[$key] ?? null) ? $keys[$key] : $key;
            $line = $name.'='.($value ? 'true' : 'false').' (default '.($default ? 'true' : 'false').')';

            if (is_bool($expected[$key] ?? null)) {
                $line .= ' expected='.($expected[$key] ? 'true' : 'false')
                    .' mismatch='.(($mismatch[$key] ?? false) ? 'yes' : 'no');
            } else {
                $line .= ' expected=unknown';
            }

            $this->line($line);
        }

        if (is_string($settings['diagnose'] ?? null)) {
            $this->line($settings['diagnose']);
        }
    }
}
