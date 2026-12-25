<?php

use App\Enums\Plan;
use App\Mcp\Tools\MonitorTools;
use App\Models\Monitor;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use App\Support\Monitors\MonitorRunner;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('monitors.check_certificates', false);
    config()->set('mcp.groups', [MonitorTools::class]);
    $GLOBALS['probe01_dns'] = [];
    $GLOBALS['probe01_dns_calls'] = [];

    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            if (str_contains($host, 'internal') || str_contains($host, 'nowhere') || str_contains($host, 'private')) {
                return [];
            }
            if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
                return $this->allowed(trim($host, '[]')) ? [trim($host, '[]')] : [];
            }

            return ['93.184.215.14'];
        }

        public function records(string $host, string $type): array
        {
            $GLOBALS['probe01_dns_calls'][] = [$host, $type];
            if (str_contains($host, 'throws')) {
                throw new RuntimeException('resolver secret detail');
            }

            return $GLOBALS['probe01_dns'][$host][$type] ?? [];
        }
    });
});

function probe01Workspace(?Plan $plan = Plan::Pro): Workspace
{
    $factory = Workspace::factory();

    return ($plan ? $factory->onPlan($plan) : $factory->trialExpired())->create(['name' => 'Acme']);
}

function probe01Monitor(Workspace $workspace, array $overrides = []): Monitor
{
    return $workspace->monitors()->create([
        'name' => 'Shop',
        'type' => 'http',
        'url' => 'https://shop.example.com/',
        'interval_seconds' => 60,
        'timeout_seconds' => 10,
        'status' => 'pending',
        'alerts' => true,
        ...$overrides,
    ]);
}

function probe01Run(Monitor $monitor): Monitor
{
    app(MonitorRunner::class)->run(collect([$monitor->fresh('workspace')]));

    return $monitor->fresh();
}

function probe01Payload(array $overrides = []): array
{
    return [
        'name' => 'Shop',
        'type' => 'http',
        'url' => 'https://shop.example.com/',
        'host' => null,
        'port' => null,
        'interval' => 60,
        'timeout' => 10,
        'expected_status' => null,
        'keyword' => null,
        'machine_id' => null,
        'alerts' => true,
        ...$overrides,
    ];
}

function probe01Url(Workspace $workspace, string $path = '/monitors'): string
{
    return $workspace->url().$path;
}

test('an HTTP header assertion matches names without case and reports evidence', function () {
    $workspace = probe01Workspace();
    $headers = ['X-Version' => '1.2.3'];
    Http::fake(function () use (&$headers) {
        return Http::response('ok', 200, $headers);
    });

    $pass = probe01Run(probe01Monitor($workspace, [
        'expected_header_name' => 'X-Version',
        'expected_header_value' => '1.2.3',
    ]));
    $passCheck = $pass->checks()->latest('id')->first();

    expect($pass->status)->toBe('up')
        ->and($pass->last_error)->toBeNull()
        ->and($passCheck->details['header'])->toBe([
            'name' => 'X-Version',
            'expected' => '1.2.3',
            'actual' => '1.2.3',
            'matched' => true,
        ]);

    $headers = ['X-Version' => '9.9'];

    $fail = probe01Run(probe01Monitor($workspace, [
        'name' => 'Shop fail',
        'expected_header_name' => 'x-version',
        'expected_header_value' => '1.2.3',
    ]));
    $failCheck = $fail->checks()->latest('id')->first();

    expect($fail->status)->toBe('pending')
        ->and($fail->failures)->toBe(1)
        ->and($fail->last_error)->toContain('Expected header x-version to be “1.2.3”, got “9.9”.')
        ->and($failCheck->ok)->toBeFalse()
        ->and($failCheck->details['header']['matched'])->toBeFalse()
        ->and($failCheck->details['header']['actual'])->toBe('9.9');

    $headers = [];

    $missing = probe01Run(probe01Monitor($workspace, [
        'name' => 'Missing header',
        'expected_header_name' => 'X-Version',
        'expected_header_value' => '1.2.3',
    ]));
    expect($missing->last_error)->toContain('Expected header X-Version, but it wasn’t sent.')
        ->and($missing->checks()->latest('id')->first()->details['header']['actual'])->toBeNull();
});

test('redirects are not followed by default and exact status behaviour is unchanged', function () {
    $workspace = probe01Workspace();
    $location = 'https://shop.example.com/elsewhere';
    Http::fake(function () use (&$location) {
        return Http::response('', 302, ['Location' => $location]);
    });

    $plain = probe01Run(probe01Monitor($workspace));
    expect($plain->status)->toBe('up')
        ->and($plain->last_error)->toBeNull()
        ->and($plain->checks()->latest('id')->first()->details)->toBeNull();

    $exact = probe01Run(probe01Monitor($workspace, ['name' => 'Exact', 'expected_status' => 200]));
    expect($exact->last_error)->toBe('Returned 302, expected 200.');

    Http::assertSentCount(2);

    $location = 'https://shop.example.com/new';

    $locationMonitor = probe01Run(probe01Monitor($workspace, [
        'name' => 'Location',
        'expected_redirect_location' => '/new',
    ]));
    $details = $locationMonitor->checks()->latest('id')->first()->details;

    expect($locationMonitor->status)->toBe('up')
        ->and($details['redirectLocation'])->toBe([
            'expected' => '/new',
            'actual' => 'https://shop.example.com/new',
            'matched' => true,
        ])
        ->and($details['redirectCount'])->toBe(0)
        ->and($details['finalUrl'])->toBe('https://shop.example.com/');
});

test('following redirects keeps the hop bound, re-pins each destination and sends no credentials', function () {
    $workspace = probe01Workspace();
    $sent = [];

    Http::fake(function (HttpRequest $request, array $options) use (&$sent) {
        $url = $request->url();
        $sent[] = [
            'url' => $url,
            'pin' => $options['curl'][CURLOPT_RESOLVE][0] ?? null,
            'auth' => $request->hasHeader('Authorization'),
            'cookie' => $request->hasHeader('Cookie'),
        ];

        return match (rtrim($url, '/')) {
            'https://shop.example.com' => Http::response('', 301, ['Location' => '/step1']),
            'https://shop.example.com/step1' => Http::response('', 302, ['Location' => 'https://other.example.com/final?x=1']),
            'https://other.example.com/final?x=1' => Http::response('ok', 200),
            default => Http::response('unexpected', 500),
        };
    });

    $monitor = probe01Run(probe01Monitor($workspace, [
        'follow_redirects' => true,
        'expected_redirect_location' => '/step1',
        'expected_final_url' => 'https://other.example.com/final?x=1',
        'expected_final_origin' => 'https://other.example.com',
    ]));
    $details = $monitor->checks()->latest('id')->first()->details;

    expect($monitor->status)->toBe('up')
        ->and($details['redirectCount'])->toBe(2)
        ->and($details['redirects'][0]['status'])->toBe(301)
        ->and($details['redirects'][0]['location'])->toBe('/step1')
        ->and($details['redirects'][0]['url'])->toBe('https://shop.example.com/step1')
        ->and($details['redirects'][1]['status'])->toBe(302)
        ->and($details['redirects'][1]['url'])->toBe('https://other.example.com/final?x=1')
        ->and($details['finalUrl'])->toBe('https://other.example.com/final?x=1')
        ->and($details['finalOrigin'])->toBe('https://other.example.com')
        ->and($details['redirectLocation']['matched'])->toBeTrue()
        ->and($details['finalUrlAssertion']['matched'])->toBeTrue()
        ->and($details['finalOriginAssertion']['matched'])->toBeTrue();

    expect($sent)->toHaveCount(3)
        ->and(array_column($sent, 'pin'))->toBe([
            'shop.example.com:443:93.184.215.14',
            'shop.example.com:443:93.184.215.14',
            'other.example.com:443:93.184.215.14',
        ])
        ->and(collect($sent)->contains(fn (array $r) => $r['auth'] || $r['cookie']))->toBeFalse();
});

test('a redirect chain stops after three hops and refuses unsafe or credentialed destinations', function () {
    $workspace = probe01Workspace();
    $hits = 0;
    $respond = function () use (&$hits) {
        $hits++;

        return Http::response('', 302, ['Location' => '/r'.$hits]);
    };
    Http::fake(function () use (&$respond) {
        return $respond();
    });

    $bounded = probe01Run(probe01Monitor($workspace, ['follow_redirects' => true]));
    expect($bounded->last_error)->toContain('Too many redirects (more than 3).')
        ->and($hits)->toBe(4)
        ->and($bounded->checks()->latest('id')->first()->details['redirectCount'])->toBe(3);

    $hits = 0;
    $respond = function () use (&$hits) {
        $hits++;

        return Http::response('', 302, ['Location' => 'http://10.0.0.5/final']);
    };

    $private = probe01Run(probe01Monitor($workspace, ['name' => 'Private redirect', 'follow_redirects' => true]));
    expect($private->last_error)->toBe('Private and internal addresses can’t be monitored from the panel.')
        ->and($hits)->toBe(1);

    $respond = fn () => Http::response('', 302, ['Location' => 'https://user:pass@other.example.com/final']);

    $credentials = probe01Run(probe01Monitor($workspace, ['name' => 'Credential redirect', 'follow_redirects' => true]));
    expect($credentials->last_error)->toBe('Redirects with credentials aren’t followed.')
        ->and($GLOBALS['probe01_dns_calls'])->toBe([]);

    $hits = 0;
    $respond = function () use (&$hits) {
        $hits++;
        if ($hits === 1) {
            return Http::response('', 302, ['Location' => '/step']);
        }

        return Http::response('', 200, ['Content-Type' => 'text/html']);
    };

    $mismatch = probe01Run(probe01Monitor($workspace, [
        'name' => 'Wrong final',
        'follow_redirects' => true,
        'expected_final_url' => 'https://shop.example.com/other',
        'expected_final_origin' => 'https://other.example.com',
    ]));
    expect($mismatch->last_error)->toContain('Expected final URL to be https://shop.example.com/other, got https://shop.example.com/step.');
});

test('DNS checks return bounded records, match or mismatch, and TTL and duration', function () {
    $workspace = probe01Workspace();
    $cases = [
        'A' => '93.184.215.14',
        'AAAA' => '2606:2800:220:1:248:1893:25c8:1946',
        'CNAME' => 'edge.example.com',
        'MX' => 'mail.example.com',
        'TXT' => 'v=spf1 -all',
    ];

    foreach ($cases as $type => $value) {
        $GLOBALS['probe01_dns']['dns.example.com'][$type] = [[
            'value' => $value,
            'ttl' => 300,
            ...($type === 'MX' ? ['priority' => 10] : []),
        ]];

        $match = probe01Run(probe01Monitor($workspace, [
            'name' => "DNS {$type}",
            'type' => 'dns',
            'url' => null,
            'host' => 'dns.example.com',
            'dns_record_type' => $type,
            'expected_dns_value' => $value,
        ]));
        $details = $match->checks()->latest('id')->first()->details['dns'];

        expect($match->status)->toBe('up')
            ->and($match->last_error)->toBeNull()
            ->and($details['recordType'])->toBe($type)
            ->and($details['values'])->toBe([$value])
            ->and($details['matched'])->toBeTrue()
            ->and($details['ttl'])->toBe(300)
            ->and($details['durationMs'])->toBeInt()
            ->and($match->last_response_ms)->toBeInt();

        $mismatch = probe01Run(probe01Monitor($workspace, [
            'name' => "DNS {$type} mismatch",
            'type' => 'dns',
            'url' => null,
            'host' => 'dns.example.com',
            'dns_record_type' => $type,
            'expected_dns_value' => 'nothing.example.com',
        ]));
        expect($mismatch->last_error)->toContain("No {$type} record for dns.example.com matches “nothing.example.com”.")
            ->and($mismatch->checks()->latest('id')->first()->details['dns']['matched'])->toBeFalse();
    }

    $none = probe01Run(probe01Monitor($workspace, [
        'name' => 'DNS none',
        'type' => 'dns',
        'url' => null,
        'host' => 'empty.example.com',
        'dns_record_type' => 'A',
    ]));
    expect($none->last_error)->toBe('No A records found for empty.example.com.')
        ->and($none->checks()->latest('id')->first()->details['dns'])->toMatchArray([
            'records' => [],
            'values' => [],
            'matched' => null,
            'ttl' => null,
        ]);

    $throws = probe01Run(probe01Monitor($workspace, [
        'name' => 'DNS throws',
        'type' => 'dns',
        'url' => null,
        'host' => 'throws.example.com',
        'dns_record_type' => 'TXT',
    ]));
    expect($throws->last_error)->toBe('DNS lookup failed.');

    expect($GLOBALS['probe01_dns_calls'])->toContain(['dns.example.com', 'A'])
        ->and($GLOBALS['probe01_dns_calls'])->toContain(['empty.example.com', 'A']);
});

test('new monitor fields are bounded and validated', function () {
    $workspace = probe01Workspace();

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'expected_header_name' => 'Bad Header',
        'expected_header_value' => 'x',
    ]))->assertSessionHasErrors('expected_header_name');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'expected_header_name' => str_repeat('A', 101),
        'expected_header_value' => 'x',
    ]))->assertSessionHasErrors('expected_header_name');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'expected_header_name' => 'X-Version',
        'expected_header_value' => str_repeat('B', 201),
    ]))->assertSessionHasErrors('expected_header_value');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'expected_header_name' => 'X-Version',
    ]))->assertSessionHasErrors('expected_header_value');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'follow_redirects' => 'maybe',
    ]))->assertSessionHasErrors('follow_redirects');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'expected_redirect_location' => '/'.str_repeat('a', 2048),
    ]))->assertSessionHasErrors('expected_redirect_location');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'expected_final_url' => 'ftp://shop.example.com/final',
    ]))->assertSessionHasErrors('expected_final_url');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'expected_final_origin' => 'shop.example.com',
    ]))->assertSessionHasErrors('expected_final_origin');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'type' => 'dns',
        'url' => null,
        'host' => 'dns.example.com',
    ]))->assertSessionHasErrors('dns_record_type');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'type' => 'dns',
        'url' => null,
        'host' => 'dns.example.com',
        'dns_record_type' => 'SRV',
    ]))->assertSessionHasErrors('dns_record_type');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'type' => 'dns',
        'url' => null,
        'host' => 'dns.example.com',
        'dns_record_type' => 'TXT',
        'expected_dns_value' => str_repeat('C', 501),
    ]))->assertSessionHasErrors('expected_dns_value');

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'type' => 'dns',
        'url' => null,
    ]))->assertSessionHasErrors('host');
});

test('valid new settings persist and show on the monitor page without secrets', function () {
    $workspace = probe01Workspace();
    Http::fake(['*' => Http::response('ok', 200, ['X-Version' => '1.2.3'])]);

    $this->actingAs($workspace->owner)->post(probe01Url($workspace), probe01Payload([
        'expected_header_name' => 'X-Version',
        'expected_header_value' => '1.2.3',
        'follow_redirects' => true,
        'expected_redirect_location' => '/new',
        'expected_final_url' => 'https://shop.example.com/new',
        'expected_final_origin' => 'https://shop.example.com',
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $monitor = Monitor::query()->sole();
    probe01Run($monitor);
    expect($monitor->expected_header_name)->toBe('X-Version')
        ->and($monitor->expected_header_value)->toBe('1.2.3')
        ->and($monitor->follow_redirects)->toBeTrue()
        ->and($monitor->expected_redirect_location)->toBe('/new')
        ->and($monitor->expected_final_url)->toBe('https://shop.example.com/new')
        ->and($monitor->expected_final_origin)->toBe('https://shop.example.com');

    $this->actingAs($workspace->owner)->get(probe01Url($workspace, "/monitors/{$monitor->id}"))
        ->assertInertia(fn (Assert $page) => $page
            ->component('workspace/MonitorShow')
            ->where('monitor.expectedHeaderName', 'X-Version')
            ->where('monitor.expectedHeaderValue', '1.2.3')
            ->where('monitor.followRedirects', true)
            ->where('monitor.expectedRedirectLocation', '/new')
            ->where('monitor.expectedFinalUrl', 'https://shop.example.com/new')
            ->where('monitor.expectedFinalOrigin', 'https://shop.example.com')
            ->where('checks.0.details.header.matched', true));

    $other = probe01Workspace();
    $this->actingAs($other->owner)->put(probe01Url($other, "/monitors/{$monitor->id}"), probe01Payload([
        'expected_header_name' => 'X-Other',
        'expected_header_value' => 'nope',
    ]))->assertNotFound();
    expect($monitor->fresh()->expected_header_name)->toBe('X-Version');
});

test('MCP exposes the new assertions, DNS checks and evidence while staying workspace scoped', function () {
    [$workspace, $key] = (function (): array {
        $workspace = probe01Workspace();

        return [$workspace, mcpKey($workspace)];
    })();

    $GLOBALS['probe01_dns']['dns.example.com']['TXT'] = [['value' => 'v=spf1 -all', 'ttl' => 120]];

    $dns = mcpCall($workspace, $key, 'create_monitor', [
        'host' => 'dns.example.com',
        'dns_record_type' => 'txt',
        'expected_dns_value' => 'v=spf1 -all',
    ]);
    expect($dns['error'])->toBeFalse()
        ->and($dns['data']['monitor'])->toMatchArray([
            'name' => 'dns.example.com',
            'type' => 'dns',
            'target' => 'dns.example.com',
        ])
        ->and($dns['data']['monitor']['settings'])->toMatchArray([
            'dnsRecordType' => 'TXT',
            'expectedDnsValue' => 'v=spf1 -all',
        ]);

    $dnsMonitor = Monitor::query()->where('type', 'dns')->sole();
    expect($dnsMonitor->status)->toBe('up');

    $detail = mcpCall($workspace, $key, 'get_monitor', ['monitor' => $dnsMonitor->id]);
    expect($detail['error'])->toBeFalse()
        ->and($detail['data']['checks'][0]['details']['dns']['recordType'])->toBe('TXT')
        ->and($detail['data']['checks'][0]['details']['dns']['values'])->toBe(['v=spf1 -all'])
        ->and($detail['data']['checks'][0]['details']['dns']['matched'])->toBeTrue()
        ->and($detail['data']['checks'][0]['details']['dns']['ttl'])->toBe(120);

    Http::fake(['*' => Http::response('ok', 200, ['X-Version' => '1.2.3'])]);

    $http = mcpCall($workspace, $key, 'create_monitor', [
        'url' => 'https://shop.example.com/',
        'expected_header_name' => 'X-Version',
        'expected_header_value' => '1.2.3',
        'follow_redirects' => false,
        'expected_redirect_location' => '/new',
        'expected_final_url' => 'https://shop.example.com/new',
        'expected_final_origin' => 'https://shop.example.com',
    ]);
    $httpMonitor = Monitor::query()->where('type', 'http')->sole();

    expect($http['error'])->toBeFalse()
        ->and($http['data']['monitor']['settings'])->toMatchArray([
            'expectedHeaderName' => 'X-Version',
            'expectedHeaderValue' => '1.2.3',
            'followRedirects' => false,
            'expectedRedirectLocation' => '/new',
            'expectedFinalUrl' => 'https://shop.example.com/new',
            'expectedFinalOrigin' => 'https://shop.example.com',
        ]);

    $now = mcpCall($workspace, $key, 'check_monitor_now', ['monitor' => $httpMonitor->id]);
    expect($now['error'])->toBeFalse()
        ->and($now['data']['check']['details']['header'])->toMatchArray([
            'name' => 'X-Version',
            'matched' => true,
        ])
        ->and($now['data']['check']['details']['redirects'])->toBe([])
        ->and($now['data']['check']['details']['finalUrl'])->toBe('https://shop.example.com/');

    $updated = mcpCall($workspace, $key, 'update_monitor', [
        'monitor' => $httpMonitor->id,
        'expected_header_name' => 'X-Version',
        'expected_header_value' => '2.0.0',
        'follow_redirects' => true,
        'expected_final_url' => 'https://shop.example.com/final',
        'expected_final_origin' => 'https://shop.example.com',
        'expected_redirect_location' => '/moved',
    ]);
    expect($updated['error'])->toBeFalse()
        ->and($updated['data']['monitor']['settings']['expectedHeaderValue'])->toBe('2.0.0')
        ->and($updated['data']['monitor']['settings']['followRedirects'])->toBeTrue();

    $other = probe01Workspace();
    $otherKey = mcpKey($other);
    expect(mcpCall($other, $otherKey, 'get_monitor', ['monitor' => $httpMonitor->id])['error'])->toBeTrue()
        ->and(mcpCall($other, $otherKey, 'check_monitor_now', ['monitor' => $httpMonitor->id])['error'])->toBeTrue()
        ->and(mcpCall($other, $otherKey, 'update_monitor', ['monitor' => $httpMonitor->id, 'name' => 'Hijack'])['error'])->toBeTrue();
    expect($httpMonitor->fresh()->name)->toBe('shop.example.com');
});
