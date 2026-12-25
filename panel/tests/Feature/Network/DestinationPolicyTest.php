<?php

use App\Enums\DestinationFeature;
use App\Support\Monitors\HostResolver;
use App\Support\Network\DestinationDenied;
use App\Support\Network\DestinationPolicy;
use App\Support\Network\ResolvedDestination;

function policyWithDns(array $answers): DestinationPolicy
{
    $resolver = new class($answers) extends HostResolver
    {
        public function __construct(public array $answers) {}

        protected function addresses(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    };

    return new DestinationPolicy($resolver);
}

function deniedReason(callable $resolve): ?string
{
    try {
        $resolve();
    } catch (DestinationDenied $e) {
        return $e->reason;
    }

    return null;
}

test('public destinations are allowed by default and addresses are returned for pinning', function () {
    $destination = policyWithDns(['shop.example.com' => ['2606:4700::1111', '93.184.215.14']])
        ->resolve(DestinationFeature::MonitorProbe, 'https://Shop.Example.com/health');

    expect($destination)->toBeInstanceOf(ResolvedDestination::class)
        ->and($destination->scheme)->toBe('https')
        ->and($destination->host)->toBe('shop.example.com')
        ->and($destination->port)->toBe(443)
        ->and($destination->addresses)->toBe(['93.184.215.14', '2606:4700::1111'])
        ->and($destination->address())->toBe('93.184.215.14')
        ->and($destination->origin())->toBe('https://shop.example.com:443');
});

test('private and special destinations are denied by default', function (string $ip) {
    $policy = policyWithDns(['internal.example.com' => [$ip]]);

    expect(fn () => $policy->resolve(DestinationFeature::MonitorProbe, 'https://internal.example.com'))
        ->toThrow(DestinationDenied::class);
})->with([
    'rfc1918 10' => '10.1.2.3',
    'rfc1918 172' => '172.16.0.1',
    'rfc1918 192' => '192.168.1.20',
    'cgnat' => '100.64.1.1',
    'tailscale' => '100.100.100.100',
    'ula' => 'fd12:3456::1',
]);

test('exact origin allowlisting matches lowercased scheme and host and default or explicit port', function () {
    config()->set('destinations.allowed.monitor_probe', ['HTTP://10.0.0.5:8080', 'https://lan.example.com']);

    $policy = policyWithDns(['lan.example.com' => ['192.168.1.20'], 'other.example.com' => ['10.0.0.6']]);

    expect($policy->resolve(DestinationFeature::MonitorProbe, 'http://10.0.0.5:8080/status')->address())->toBe('10.0.0.5')
        ->and($policy->resolve(DestinationFeature::MonitorProbe, 'http://10.0.0.5:8080/status')->port)->toBe(8080)
        ->and($policy->resolve(DestinationFeature::MonitorProbe, 'https://lan.example.com')->port)->toBe(443)
        ->and($policy->resolve(DestinationFeature::MonitorProbe, 'https://lan.example.com:443')->port)->toBe(443);

    foreach (['https://10.0.0.5:8080/', 'http://10.0.0.5:8081/', 'http://10.0.0.6:8080/', 'http://lan.example.com/'] as $mismatch) {
        expect(fn () => $policy->resolve(DestinationFeature::MonitorProbe, $mismatch))->toThrow(DestinationDenied::class);
    }
});

test('an origin allowlisted for one feature is not allowed for another', function () {
    config()->set('destinations.allowed.monitor_probe', ['http://10.0.0.5:8080']);
    $policy = policyWithDns(['lan.example.com' => ['10.0.0.5']]);

    expect($policy->resolve(DestinationFeature::MonitorProbe, 'http://10.0.0.5:8080')->address())->toBe('10.0.0.5');

    foreach ([DestinationFeature::MonitorWebhook, DestinationFeature::WorkflowHttp, DestinationFeature::IntegrationAi] as $feature) {
        expect(fn () => $policy->resolve($feature, 'http://10.0.0.5:8080'))->toThrow(DestinationDenied::class);
    }
});

test('hard denied ranges stay refused regardless of allowlist', function (string $ip) {
    $host = str_contains($ip, ':') ? "[{$ip}]" : $ip;
    $origin = "https://{$host}:443";
    config()->set('destinations.allowed.monitor_probe', [$origin]);
    $policy = policyWithDns(['sneaky.example.com' => [$ip]]);

    expect(deniedReason(fn () => $policy->resolve(DestinationFeature::MonitorProbe, $origin)))->toBe(DestinationDenied::HARD_DENIED)
        ->and(fn () => $policy->resolve(DestinationFeature::MonitorProbe, 'https://sneaky.example.com'))
        ->toThrow(DestinationDenied::class);
})->with([
    'loopback' => '127.0.0.1',
    'loopback v6' => '::1',
    'metadata' => '169.254.169.254',
    'link local v6' => 'fe80::1',
    'unspecified' => '0.0.0.0',
    'unspecified v6' => '::',
    'multicast' => '224.0.0.1',
    'broadcast' => '255.255.255.255',
    'ietf protocol' => '192.0.0.1',
    'documentation 1' => '192.0.2.1',
    'documentation 2' => '198.51.100.1',
    'documentation 3' => '203.0.113.1',
    'benchmark' => '198.18.0.1',
    'documentation v6' => '2001:db8::1',
    'multicast v6' => 'ff02::1',
]);

test('mapped, compatible, NAT64, 6to4 and Teredo ranges are hard denied even when the origin is allowlisted', function (string $ip) {
    config()->set('destinations.allowed.monitor_probe', ['https://transition.example.com']);
    $policy = policyWithDns(['transition.example.com' => [$ip]]);

    expect(deniedReason(fn () => $policy->resolve(DestinationFeature::MonitorProbe, 'https://transition.example.com')))
        ->toBe(DestinationDenied::HARD_DENIED);
})->with([
    'mapped metadata' => '::ffff:169.254.169.254',
    'mapped loopback' => '0:0:0:0:0:ffff:7f00:1',
    'compatible' => '::10.0.0.1',
    'translated' => '::ffff:0:a9fe:a9fe',
    'nat64' => '64:ff9b::a9fe:a9fe',
    'local nat64' => '64:ff9b:1::a9fe:a9fe',
    '6to4' => '2002:a9fe:a9fe::1',
    'teredo' => '2001:0:a9fe:a9fe::1',
]);

test('unique local IPv6 addresses are private and can be allowlisted by exact origin', function () {
    $policy = policyWithDns(['ula.example.com' => ['fc00::1']]);

    expect(fn () => $policy->resolve(DestinationFeature::MonitorProbe, 'https://ula.example.com'))
        ->toThrow(DestinationDenied::class);

    config()->set('destinations.allowed.monitor_probe', ['https://ula.example.com']);
    expect($policy->resolve(DestinationFeature::MonitorProbe, 'https://ula.example.com')->address())->toBe('fc00::1');
});

test('mixed public and private answers are rejected unless the feature permits every answer', function () {
    $policy = policyWithDns(['mixed.example.com' => ['93.184.215.14', '2001:4860:4860::8888', '10.0.0.5']]);

    expect(fn () => $policy->resolve(DestinationFeature::MonitorProbe, 'https://mixed.example.com'))
        ->toThrow(DestinationDenied::class);

    config()->set('destinations.allowed.monitor_probe', ['https://mixed.example.com']);
    expect($policy->resolve(DestinationFeature::MonitorProbe, 'https://mixed.example.com')->addresses)
        ->toBe(['93.184.215.14', '10.0.0.5', '2001:4860:4860::8888']);
});

test('a mixed answer with any hard denied address is rejected even when allowlisted', function () {
    config()->set('destinations.allowed.monitor_probe', ['https://mixed.example.com']);
    $policy = policyWithDns(['mixed.example.com' => ['93.184.215.14', '169.254.169.254']]);

    expect(fn () => $policy->resolve(DestinationFeature::MonitorProbe, 'https://mixed.example.com'))
        ->toThrow(DestinationDenied::class);
});

test('every resolution rechecks DNS and config so rebinding and revocation take effect immediately', function () {
    $resolver = new class(['rebind.example.com' => ['10.0.0.5']]) extends HostResolver
    {
        public function __construct(public array $answers) {}

        protected function addresses(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    };
    $policy = new DestinationPolicy($resolver);
    config()->set('destinations.allowed.monitor_probe', ['https://rebind.example.com']);

    expect($policy->resolve(DestinationFeature::MonitorProbe, 'https://rebind.example.com')->address())->toBe('10.0.0.5');

    config()->set('destinations.allowed.monitor_probe', []);
    expect(fn () => $policy->resolve(DestinationFeature::MonitorProbe, 'https://rebind.example.com'))
        ->toThrow(DestinationDenied::class);

    config()->set('destinations.allowed.monitor_probe', ['https://rebind.example.com']);
    $resolver->answers['rebind.example.com'] = ['93.184.215.14'];
    expect($policy->resolve(DestinationFeature::MonitorProbe, 'https://rebind.example.com')->address())->toBe('93.184.215.14');

    $resolver->answers['rebind.example.com'] = ['169.254.169.254'];
    expect(fn () => $policy->resolve(DestinationFeature::MonitorProbe, 'https://rebind.example.com'))
        ->toThrow(DestinationDenied::class);
});

test('unresolvable names are rejected', function () {
    expect(deniedReason(fn () => policyWithDns([])->resolve(DestinationFeature::MonitorProbe, 'https://missing.example.com')))
        ->toBe(DestinationDenied::UNRESOLVED);
});

test('invalid allowlist entries, CIDR ranges and wildcards are rejected', function (string $entry) {
    config()->set('destinations.allowed.monitor_probe', [$entry]);

    expect(fn () => policyWithDns(['shop.example.com' => ['93.184.215.14']])
        ->resolve(DestinationFeature::MonitorProbe, 'https://shop.example.com'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'invalid' => 'not-an-origin',
    'cidr' => '10.0.0.0/8',
    'wildcard host' => 'http://*.example.com',
    'path' => 'http://10.0.0.5/path',
    'bad port' => 'http://10.0.0.5:99999',
    'userinfo' => 'http://user:pass@10.0.0.5',
]);
