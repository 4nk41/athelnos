<?php

use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use App\Support\Health\PanelHealth;
use App\Support\Health\TlsCertificates;
use App\Support\Install\SelfHostedReadiness as Readiness;
use App\Support\SchedulerHeartbeat;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->freezeTime();
    config([
        'athelnos.edition' => 'self-hosted',
        'athelnos.install.docker' => false,
        'athelnos.tunnel' => null,
        'daemon.install_ready' => false,
        'daemon.commands_enabled' => false,
        'daemon.gateway_internal_url' => '',
        'daemon.gateway_secret' => '',
        'queue.default' => 'redis',
        'app.url' => 'https://panel.example.com',
    ]);
    app()->forgetInstance(Entitlements::class);
    app()->singleton(Entitlements::class, fn () => new SelfHostedEntitlements);
    Cache::flush();
    Http::swap(new Factory);
    Http::preventStrayRequests();
});

/** @param array<string, mixed> $options */
function readinessRun(array $options = []): string
{
    Artisan::call('self-host:readiness', $options);

    return Artisan::output();
}

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function readinessJson(array $options = []): array
{
    $decoded = json_decode(readinessRun(['--json' => true, ...$options]), true, 512, JSON_THROW_ON_ERROR);
    expect($decoded)->toBeArray();

    return $decoded;
}

/** @param array<string, mixed> $overrides */
function readinessCertificate(array $overrides = []): array
{
    return [
        'status' => 'ok',
        'host' => 'panel.example.com',
        'expiresAt' => now()->addDays(60)->toIso8601String(),
        'daysLeft' => 60,
        'issuer' => 'Let’s Encrypt',
        'checkedAt' => now()->subMinutes(5)->toIso8601String(),
        ...$overrides,
    ];
}

/** @param array<string, mixed> $overrides */
function readinessTunnel(array $overrides = []): array
{
    return [
        'status' => 'connected',
        'connections' => 2,
        'checkedAt' => now()->subSeconds(10)->toIso8601String(),
        ...$overrides,
    ];
}

test('it reports ready components independently with evidence times', function () {
    config([
        'athelnos.install.docker' => true,
        'daemon.install_ready' => true,
        'daemon.commands_enabled' => true,
        'daemon.gateway_internal_url' => 'http://gateway.internal:8090',
    ]);
    Http::fake([
        Readiness::WEB_PROBE_URL => Http::response('ok', 200),
        'http://gateway.internal:8090/healthz' => Http::response(['ok' => true, 'machines' => 4], 200),
    ]);
    Cache::forever(SchedulerHeartbeat::KEY, now()->subSeconds(20)->getTimestamp());
    Cache::forever(Readiness::QUEUE_HEARTBEAT_KEY, now()->subSeconds(10)->getTimestamp());
    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate());

    $report = readinessJson([
        '--expect-install-ready' => 'true',
        '--expect-commands-enabled' => 'true',
    ]);
    $components = $report['components'];

    expect($components['web'])->toMatchArray([
        'status' => 'ready',
        'reason' => 'web_loopback_up',
        'http_status' => 200,
    ])->and($components['web']['evidence_at'])->not->toBeNull()
        ->and($components['queue'])->toMatchArray([
            'status' => 'ready',
            'reason' => 'queue_heartbeat_fresh',
            'stale' => false,
            'age_seconds' => 10,
        ])->and($components['queue']['evidence_at'])->not->toBeNull()
        ->and($components['scheduler'])->toMatchArray([
            'status' => 'ready',
            'reason' => 'scheduler_heartbeat_fresh',
            'stale' => false,
            'age_seconds' => 20,
        ])->and($components['scheduler']['evidence_at'])->not->toBeNull()
        ->and($components['gateway'])->toMatchArray([
            'status' => 'ready',
            'health_verified' => true,
            'http_status' => 200,
        ])->and($components['gateway']['evidence_at'])->not->toBeNull()
        ->and($components['tls'])->toMatchArray([
            'status' => 'ready',
            'mode' => 'public_certificate',
            'reason' => 'certificate_ok',
            'stale' => false,
            'age_seconds' => 300,
        ])->and($components['tls']['certificate']['status'])->toBe('ok')
        ->and($report['settings'])->toMatchArray([
            'install_ready' => true,
            'commands_enabled' => true,
            'defaults' => ['install_ready' => false, 'commands_enabled' => false],
            'keys' => ['install_ready' => 'DAEMON_INSTALL_READY', 'commands_enabled' => 'DAEMON_COMMANDS_ENABLED'],
            'expected' => ['install_ready' => true, 'commands_enabled' => true],
            'mismatch' => ['install_ready' => false, 'commands_enabled' => false],
        ]);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->url() === Readiness::WEB_PROBE_URL);
    Http::assertSent(fn (Request $request) => $request->url() === 'http://gateway.internal:8090/healthz');
});

test('it reports failed, missing, stale and unknown components without false green', function () {
    config([
        'athelnos.install.docker' => true,
        'daemon.gateway_internal_url' => 'http://gateway.internal:8090',
    ]);
    Http::fake([
        Readiness::WEB_PROBE_URL => Http::response('', 302, ['Location' => 'https://panel.example.com/up']),
    ]);
    Http::fakeSequence('http://gateway.internal:8090/healthz')
        ->pushFailedConnection('planted-gateway-error-token');
    Cache::forever(SchedulerHeartbeat::KEY, now()->subMinutes(10)->getTimestamp());
    Cache::forget(Readiness::QUEUE_HEARTBEAT_KEY);
    Cache::forget(PanelHealth::CERTIFICATE);

    $report = readinessJson();
    $components = $report['components'];

    expect($components['web'])->toMatchArray([
        'status' => 'unknown',
        'reason' => 'web_probe_redirected',
        'http_status' => 302,
    ])->and($components['queue'])->toMatchArray([
        'status' => 'missing',
        'evidence_at' => null,
        'reason' => 'queue_heartbeat_missing',
    ])->and($components['scheduler'])->toMatchArray([
        'status' => 'stale',
        'stale' => true,
        'age_seconds' => 600,
        'reason' => 'scheduler_heartbeat_stale',
    ])->and($components['gateway'])->toMatchArray([
        'status' => 'unreachable',
        'evidence_at' => null,
        'reason' => 'gateway_unreachable',
    ])->and($components['tls'])->toMatchArray([
        'status' => 'unknown',
        'mode' => 'absent',
        'stale' => null,
        'reason' => 'certificate_evidence_missing',
    ])->and($report['settings']['expected'])->toBe(['install_ready' => null, 'commands_enabled' => null])
        ->and($report['settings']['mismatch'])->toBe(['install_ready' => null, 'commands_enabled' => null]);

    $raw = json_encode($report, JSON_THROW_ON_ERROR);
    expect($raw)->not->toContain('planted-gateway-error-token')
        ->not->toContain('https://panel.example.com/up')
        ->not->toContain('127.0.0.1:8081');
    Http::assertSentCount(2);
});

test('the web check is unknown outside the docker image and never probes a public URL', function () {
    $report = readinessJson();

    expect($report['components']['web'])->toMatchArray([
        'status' => 'unknown',
        'reason' => 'web_probe_not_available',
    ])->and($report['components']['web']['note'])->toContain('web container')
        ->and($report['components']['gateway'])->toMatchArray([
            'status' => 'unconfigured',
            'reason' => 'gateway_internal_url_not_configured',
        ]);

    Http::assertNothingSent();
});

test('a loopback web answer other than ok is not healthy', function () {
    config(['athelnos.install.docker' => true]);
    Http::fake([Readiness::WEB_PROBE_URL => Http::response('down', 500)]);

    expect(readinessJson()['components']['web'])->toMatchArray([
        'status' => 'not_ready',
        'reason' => 'web_probe_status',
        'http_status' => 500,
    ]);
});

test('gateway distinguishes unconfigured, unreachable, reachable and ready', function () {
    expect(readinessJson()['components']['gateway'])->toMatchArray([
        'status' => 'unconfigured',
        'reason' => 'gateway_internal_url_not_configured',
    ]);
    Http::assertNothingSent();

    config(['daemon.gateway_internal_url' => 'http://gateway.internal:8090']);
    Http::fakeSequence('http://gateway.internal:8090/healthz')
        ->pushFailedConnection('planted-gateway-error-token')
        ->push(['ok' => false, 'machines' => 0], 200)
        ->push(['ok' => true, 'machines' => 'many'], 200)
        ->push(['ok' => true, 'machines' => 2], 200)
        ->pushStatus(503);

    expect(readinessJson()['components']['gateway'])->toMatchArray([
        'status' => 'unreachable',
        'reason' => 'gateway_unreachable',
    ])->and(readinessJson()['components']['gateway'])->toMatchArray([
        'status' => 'reachable',
        'health_verified' => false,
        'http_status' => 200,
    ])->and(readinessJson()['components']['gateway'])->toMatchArray([
        'status' => 'reachable',
        'health_verified' => false,
        'http_status' => 200,
    ])->and(readinessJson()['components']['gateway'])->toMatchArray([
        'status' => 'ready',
        'health_verified' => true,
        'http_status' => 200,
    ])->and(readinessJson()['components']['gateway'])->toMatchArray([
        'status' => 'reachable',
        'health_verified' => false,
        'http_status' => 503,
    ]);
});

test('TLS uses cached PanelHealth evidence only and distinguishes certificate states', function () {
    $fake = new class extends TlsCertificates
    {
        public int $calls = 0;

        public function fetch(string $host, int $port): ?array
        {
            $this->calls++;

            throw new RuntimeException('no TLS probe expected');
        }
    };
    app()->instance(TlsCertificates::class, $fake);
    $tls = fn () => readinessJson()['components']['tls'];

    expect($tls())->toMatchArray([
        'status' => 'unknown',
        'mode' => 'absent',
        'reason' => 'certificate_evidence_missing',
        'stale' => null,
    ]);

    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate([
        'status' => 'local',
        'issuer' => 'Caddy Local Authority',
    ]));
    expect($tls())->toMatchArray([
        'status' => 'ready',
        'mode' => 'local_certificate',
        'reason' => 'local_certificate',
        'stale' => false,
    ])->and($tls()['certificate']['status'])->toBe('local');

    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate(['status' => 'expiring', 'daysLeft' => 9]));
    expect($tls())->toMatchArray([
        'status' => 'degraded',
        'mode' => 'public_certificate',
        'reason' => 'certificate_expiring',
    ]);

    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate(['status' => 'expired', 'daysLeft' => 0]));
    expect($tls())->toMatchArray([
        'status' => 'not_ready',
        'mode' => 'public_certificate',
        'reason' => 'certificate_expired',
    ]);

    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate(['status' => 'plain']));
    expect($tls())->toMatchArray([
        'status' => 'not_ready',
        'mode' => 'plain_http',
        'reason' => 'tls_off',
    ]);

    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate(['status' => 'unreachable']));
    expect($tls())->toMatchArray([
        'status' => 'unknown',
        'mode' => 'unreachable',
        'reason' => 'certificate_unreachable',
    ]);

    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate([
        'checkedAt' => now()->subHours(3)->toIso8601String(),
    ]));
    expect($tls())->toMatchArray([
        'status' => 'unknown',
        'mode' => 'public_certificate',
        'reason' => 'certificate_evidence_stale',
        'stale' => true,
    ])->and($tls()['age_seconds'])->toBe(10800);

    expect($fake->calls)->toBe(0);
    Http::assertNothingSent();
});

test('TLS distinguishes tunnel termination and never turns stale or missing tunnel evidence green', function () {
    config(['athelnos.tunnel' => 'cloudflare']);
    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate(['status' => 'cloudflare']));
    $tls = fn () => readinessJson()['components']['tls'];

    expect($tls())->toMatchArray([
        'status' => 'unknown',
        'mode' => 'tunnel_terminated',
        'reason' => 'tunnel_evidence_missing',
    ]);

    Cache::forever(PanelHealth::TUNNEL, readinessTunnel(['status' => 'down', 'connections' => 0]));
    expect($tls())->toMatchArray([
        'status' => 'not_ready',
        'mode' => 'tunnel_terminated',
        'reason' => 'tunnel_down',
    ]);

    Cache::forever(PanelHealth::TUNNEL, readinessTunnel(['status' => 'unknown', 'connections' => null]));
    expect($tls())->toMatchArray([
        'status' => 'unknown',
        'mode' => 'tunnel_terminated',
        'reason' => 'tunnel_unverified',
    ]);

    Cache::forever(PanelHealth::TUNNEL, readinessTunnel([
        'checkedAt' => now()->subMinutes(3)->toIso8601String(),
    ]));
    expect($tls())->toMatchArray([
        'status' => 'unknown',
        'mode' => 'tunnel_terminated',
        'reason' => 'tunnel_evidence_stale',
        'stale' => true,
    ]);

    Cache::forever(PanelHealth::TUNNEL, readinessTunnel());
    expect($tls())->toMatchArray([
        'status' => 'ready',
        'mode' => 'tunnel_terminated',
        'reason' => 'tunnel_connected',
        'stale' => false,
    ])->and($tls()['tunnel']['status'])->toBe('connected');

    Http::assertNothingSent();
});

test('queue worker loops write a capped shared-cache heartbeat and skip cloud and sync', function () {
    config([
        'athelnos.edition' => 'self-hosted',
        'queue.default' => 'redis',
    ]);

    Event::dispatch(new Looping('redis', 'default'));
    expect(Cache::get(Readiness::QUEUE_HEARTBEAT_KEY))->toBe(now()->getTimestamp())
        ->and(Readiness::report()['components']['queue']['status'])->toBe('ready');

    $this->travel(10)->seconds();
    Event::dispatch(new Looping('redis', 'default'));
    expect(Cache::get(Readiness::QUEUE_HEARTBEAT_KEY))->toBe(now()->subSeconds(10)->getTimestamp());

    $this->travel(10)->seconds();
    Event::dispatch(new Looping('redis', 'default'));
    expect(Cache::get(Readiness::QUEUE_HEARTBEAT_KEY))->toBe(now()->getTimestamp());

    Cache::forget(Readiness::QUEUE_HEARTBEAT_KEY);
    config(['queue.default' => 'sync']);
    Event::dispatch(new Looping('sync', 'default'));
    expect(Cache::get(Readiness::QUEUE_HEARTBEAT_KEY))->toBeNull()
        ->and(Readiness::report()['components']['queue']['status'])->toBe('out_of_scope')
        ->and(Readiness::report()['components']['queue']['reason'])->toBe('sync_queue');

    config(['athelnos.edition' => 'cloud', 'queue.default' => 'redis']);
    Event::dispatch(new Looping('redis', 'default'));
    expect(Cache::get(Readiness::QUEUE_HEARTBEAT_KEY))->toBeNull();

    $report = Readiness::report();
    expect($report['edition'])->toBe('cloud')
        ->and($report['components']['queue'])->toMatchArray([
            'status' => 'out_of_scope',
            'reason' => 'cloud_edition',
        ])->and($report['components']['web']['status'])->toBe('out_of_scope')
        ->and($report['components']['scheduler']['status'])->toBe('out_of_scope')
        ->and($report['components']['gateway']['status'])->toBe('out_of_scope')
        ->and($report['components']['tls']['status'])->toBe('out_of_scope');
});

test('settings expose only safe effective booleans and unknown mismatches are not guessed', function () {
    config([
        'daemon.install_ready' => true,
        'daemon.commands_enabled' => false,
    ]);

    $report = readinessJson();
    expect($report['settings'])->toMatchArray([
        'install_ready' => true,
        'commands_enabled' => false,
        'defaults' => ['install_ready' => false, 'commands_enabled' => false],
        'keys' => ['install_ready' => 'DAEMON_INSTALL_READY', 'commands_enabled' => 'DAEMON_COMMANDS_ENABLED'],
        'expected' => ['install_ready' => null, 'commands_enabled' => null],
        'mismatch' => ['install_ready' => null, 'commands_enabled' => null],
    ]);

    $report = readinessJson([
        '--expect-install-ready' => 'false',
        '--expect-commands-enabled' => '0',
    ]);
    expect($report['settings']['expected'])->toBe(['install_ready' => false, 'commands_enabled' => null])
        ->and($report['settings']['mismatch'])->toBe(['install_ready' => true, 'commands_enabled' => null]);

    $report = readinessJson([
        '--expect-install-ready' => 'true',
        '--expect-commands-enabled' => 'false',
    ]);
    expect($report['settings']['mismatch'])->toBe(['install_ready' => false, 'commands_enabled' => false]);
});

test('readiness output omits URLs, dotenv values and secrets', function () {
    config([
        'app.url' => 'https://secret-host.example.test',
        'daemon.install_ready' => true,
        'daemon.commands_enabled' => false,
        'daemon.gateway_internal_url' => 'http://gateway.internal:8090',
        'daemon.gateway_secret' => 'gateway-secret-token-123',
        'app.key' => 'base64:'.base64_encode('planted-panel-key-0123456789abcdef'),
        'database.connections.pgsql.password' => 'planted-db-password-456',
        'mail.mailers.smtp.password' => 'planted-mail-password-789',
    ]);
    Http::fake([
        'http://gateway.internal:8090/healthz' => Http::response(['ok' => true, 'machines' => 1], 200),
    ]);
    Cache::forever(PanelHealth::CERTIFICATE, readinessCertificate([
        'host' => 'secret-host.example.test',
        'issuer' => 'Secret Issuer Token',
    ]));
    Cache::forever(SchedulerHeartbeat::KEY, now()->getTimestamp());
    Cache::forever(Readiness::QUEUE_HEARTBEAT_KEY, now()->getTimestamp());

    $json = readinessRun(['--json' => true]);
    $human = readinessRun();
    $secrets = [
        'gateway-secret-token-123',
        'planted-panel-key-0123456789abcdef',
        'planted-db-password-456',
        'planted-mail-password-789',
        'secret-host.example.test',
        'gateway.internal',
        '127.0.0.1:8081',
        'http://',
        'https://',
        'Secret Issuer Token',
    ];

    foreach ([$json, $human] as $output) {
        foreach ($secrets as $secret) {
            expect($output)->not->toContain($secret);
        }
    }

    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    expect($decoded['settings']['install_ready'])->toBeTrue()
        ->and($decoded['settings']['commands_enabled'])->toBeFalse()
        ->and($decoded['components']['gateway']['status'])->toBe('ready');
});
