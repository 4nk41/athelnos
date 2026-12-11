<?php

use Symfony\Component\Yaml\Yaml;

function selfHostedFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

test('the gateway can’t read Caddy’s data, where its private keys are', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect(collect($compose['services']['gateway']['volumes'])->filter(fn (string $volume) => str_starts_with($volume, 'caddy-data:')))->toBeEmpty()
        ->and(selfHostedFile('docs/self-hosting.md'))->not->toContain('GATEWAY_PANEL_CA=/data/');
});

test('Redis asks for the password the install sets, and the panel sends it', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect(implode(' ', $compose['services']['redis']['command']))->toContain('--requirepass')
        ->and($compose['x-panel']['environment'])->toHaveKey('REDIS_PASSWORD')
        ->and(selfHostedFile('docker/self-hosted/install.sh'))->toContain('REDIS_PASSWORD=%s')
        ->and(selfHostedFile('docker/self-hosted/athelnos-panel'))->toContain('set_env REDIS_PASSWORD');
});

test('the self-hosted defaults use the private image and keep telemetry off', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect($compose['x-panel']['image'])->toBe('${ATHELNOS_IMAGE:-ghcr.io/4nk41/athelnos-panel:latest}')
        ->and($compose['x-panel']['environment']['ATHELNOS_TELEMETRY'])->toBe('${ATHELNOS_TELEMETRY:-false}')
        ->and(selfHostedFile('docker/self-hosted/install.sh'))->toContain('IMAGE_NAME="ghcr.io/4nk41/athelnos-panel"')
        ->and(selfHostedFile('docker/self-hosted/athelnos-panel'))->toContain('ghcr.io/4nk41/athelnos-panel:latest');
});

test('the gateway is built only from the supplied local daemon context', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));

    expect(selfHostedFile('docker/self-hosted/Dockerfile'))->toContain('FROM scratch AS daemon')
        ->toContain('COPY --from=daemon Cargo.toml Cargo.lock ./', 'COPY --from=daemon crates ./crates')
        ->toContain('cargo build --release --locked -p athelnos-gateway')
        ->not->toContain('git clone https://github.com/4nk41/athelnos-daemon', 'ARG APP_URL=https://athelnos.com')
        ->and($compose['x-panel']['environment']['DAEMON_INSTALL_READY'])->toBe('${DAEMON_INSTALL_READY:-false}');
});

test('the plain-server steps keep the code out of the web server user’s hands', function () {
    $docs = selfHostedFile('docs/self-hosting.md');

    expect($docs)->not->toContain("build it, as the web server's user")
        ->not->toContain("then as the web server's user in the panel's folder")
        ->toContain('chown -R www-data:www-data storage bootstrap/cache .env')
        ->toContain('composer install --no-dev --optimize-autoloader --no-scripts')
        ->toContain('sudo -u www-data php artisan package:discover');
});

test('a self-hosted panel needs one DNS record, and nothing asks for a wildcard', function () {
    $script = selfHostedFile('docker/self-hosted/install.sh');

    expect($script)->not->toContain('*.$DOMAIN')
        ->not->toContain('*.panel.example.com')
        ->not->toContain('athelnos-check-')
        ->and(selfHostedFile('README.md'))->not->toContain('*.panel.example.com')
        ->and(selfHostedFile('docs/self-hosting.md'))->toContain("there's no wildcard record to add");
});

test('without a domain the installer uses a name made from the server’s address', function () {
    $script = selfHostedFile('docker/self-hosted/install.sh');
    preg_match_all('/^(?:is_ipv4|ip_domain)\(\) .*$/m', $script, $functions);
    expect($functions[0])->toHaveCount(2);

    $run = fn (string $call): string => trim((string) shell_exec('bash -c '.escapeshellarg(implode("\n", $functions[0])."\n".$call)));

    expect($run('ip_domain 203.0.113.10'))->toBe('203-0-113-10.sslip.io')
        ->and($run('ip_domain 2a01:4f8:c17:b8f::2'))->toBe('2a01-4f8-c17-b8f--2.sslip.io')
        ->and($run('is_ipv4 203.0.113.10 && echo yes'))->toBe('yes')
        ->and($run('is_ipv4 panel.example.com || echo no'))->toBe('no')
        ->and($script)->toContain('[ "$IP_DOMAIN" = 1 ] && [ -z "$EMAIL" ]')
        ->toContain('athelnos-panel domain panel.example.com');
});

test('the docs only run commands in containers the compose file defines', function () {
    $compose = Yaml::parse(selfHostedFile('docker/self-hosted/compose.yaml'));
    preg_match_all('/docker compose exec ([a-z0-9-]+)/', selfHostedFile('docs/self-hosting.md'), $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(array_values(array_unique(array_diff($matches[1], array_keys($compose['services'])))))->toBeEmpty();
});

test('the panel command moves an install to another domain', function () {
    $panel = selfHostedFile('docker/self-hosted/athelnos-panel');

    expect($panel)->toContain('domain) domain "$@" ;;')
        ->toContain('set_env ATHELNOS_DOMAIN "$name"')
        ->toContain('athelnos-panel domain <name> [email]')
        ->and(selfHostedFile('docs/self-hosting.md'))->toContain('athelnos-panel domain panel.example.com you@example.com');
});
