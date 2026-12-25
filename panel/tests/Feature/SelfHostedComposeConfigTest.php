<?php

use Symfony\Component\Yaml\Yaml;

function deploy01Compose(): array
{
    return Yaml::parse((string) file_get_contents(dirname(__DIR__, 2).'/docker/self-hosted/compose.yaml'));
}

/** @param array<string, string> $environment */
function deploy01ComposeInterpolate(mixed $value, array $environment): mixed
{
    if (! is_string($value)) {
        return $value;
    }

    return preg_replace_callback(
        '/\$\{([A-Z0-9_]+)(?:(:-|-|:\?|\?)([^}]*))?\}/',
        function (array $match) use ($environment): string {
            $name = $match[1];
            $operator = $match[2] ?? '';
            $argument = $match[3] ?? '';
            $isSet = array_key_exists($name, $environment);
            $current = $environment[$name] ?? '';

            return match ($operator) {
                ':-' => $isSet && $current !== '' ? $current : (string) deploy01ComposeInterpolate($argument, $environment),
                '-' => $isSet ? $current : (string) deploy01ComposeInterpolate($argument, $environment),
                ':?' => $isSet && $current !== '' ? $current : throw new RuntimeException($argument),
                '?' => $isSet ? $current : throw new RuntimeException($argument),
                default => $isSet ? $current : '',
            };
        },
        $value,
    );
}

test('the self-hosted compose template defaults commands off for every panel role and never gives the flag to gateway', function () {
    $compose = deploy01Compose();
    $roles = ['web', 'queue', 'scheduler'];

    foreach ($roles as $role) {
        $environment = $compose['services'][$role]['environment'];

        expect($environment)->toHaveKey('DAEMON_COMMANDS_ENABLED')
            ->and($environment['DAEMON_COMMANDS_ENABLED'])->toBe('${DAEMON_COMMANDS_ENABLED:-false}')
            ->and(deploy01ComposeInterpolate($environment['DAEMON_COMMANDS_ENABLED'], []))->toBe('false');
    }

    $withFlag = collect($compose['services'])
        ->filter(fn (array $service) => array_key_exists('DAEMON_COMMANDS_ENABLED', $service['environment'] ?? []))
        ->keys()
        ->sort()
        ->values()
        ->all();

    expect($withFlag)->toBe(['queue', 'scheduler', 'web'])
        ->and($compose['services']['gateway']['environment'])->not->toHaveKey('DAEMON_COMMANDS_ENABLED');
});

test('the self-hosted compose template honours true and explicit false command overrides for every panel role', function () {
    $compose = deploy01Compose();

    foreach (['web', 'queue', 'scheduler'] as $role) {
        $template = $compose['services'][$role]['environment']['DAEMON_COMMANDS_ENABLED'];

        expect(deploy01ComposeInterpolate($template, ['DAEMON_COMMANDS_ENABLED' => 'true']))->toBe('true')
            ->and(deploy01ComposeInterpolate($template, ['DAEMON_COMMANDS_ENABLED' => 'false']))->toBe('false');
    }
});

test('the self-hosted compose template keeps the install gate separate from command execution', function () {
    $compose = deploy01Compose();

    foreach (['web', 'queue', 'scheduler'] as $role) {
        $environment = $compose['services'][$role]['environment'];
        $install = $environment['DAEMON_INSTALL_READY'];
        $commands = $environment['DAEMON_COMMANDS_ENABLED'];

        expect(deploy01ComposeInterpolate($install, []))->toBe('false')
            ->and(deploy01ComposeInterpolate($commands, []))->toBe('false')
            ->and(deploy01ComposeInterpolate($install, ['DAEMON_INSTALL_READY' => 'true']))->toBe('true')
            ->and(deploy01ComposeInterpolate($commands, ['DAEMON_INSTALL_READY' => 'true']))->toBe('false')
            ->and(deploy01ComposeInterpolate($install, ['DAEMON_COMMANDS_ENABLED' => 'true']))->toBe('false')
            ->and(deploy01ComposeInterpolate($commands, ['DAEMON_COMMANDS_ENABLED' => 'true', 'DAEMON_INSTALL_READY' => 'false']))->toBe('true');
    }
});
