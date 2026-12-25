<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\Tools\MachineTools;
use App\Models\Integration;
use App\Models\IntegrationServer;
use App\Models\IntegrationSyncState;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\Proxmox\ProxmoxGuestInventory;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Monitors\HostResolver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\FakeProxmox;

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
    config()->set('mcp.groups', [MachineTools::class]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return trim($host, '[]') === FakeProxmox::HOST ? [FakeProxmox::IP] : [];
        }
    });
});

function guestInventoryIntegration(Workspace $workspace, string $label = 'homelab'): Integration
{
    $credentials = ['url' => 'https://pve.example.com:8006', 'token' => FakeProxmox::TOKEN, 'fingerprint' => ''];

    return $workspace->integrations()->create([
        'provider' => 'proxmox',
        'label' => $label,
        'credentials' => $credentials,
        'fingerprint' => Integration::fingerprintOf('proxmox', $credentials),
        'meta' => ['nodes' => 2, 'servers' => 0],
        'status' => Integration::CONNECTED,
        'last_checked_at' => now(),
    ]);
}

test('inventory is unknown until a successful scan, current after one, and stale when old', function () {
    $pve = FakeProxmox::install()->vm(100, 'web-1');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $integration = guestInventoryIntegration($workspace);

    $unknown = mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests');
    expect($unknown['error'])->toBeFalse()
        ->and($unknown['data']['freshness'])->toBe('unknown')
        ->and($unknown['data']['guests'])->toBe([])
        ->and($unknown['data']['checkedAt'])->toBeNull()
        ->and($unknown['data']['lastSuccessAt'])->toBeNull()
        ->and($pve->calls)->toBe([]);

    app(CloudServers::class)->sync($integration);
    $pve->calls = [];

    $current = mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests');
    expect($current['error'])->toBeFalse()
        ->and($current['data']['freshness'])->toBe('current')
        ->and($current['data']['checkedAt'])->not->toBeNull()
        ->and($current['data']['lastSuccessAt'])->not->toBeNull()
        ->and($current['data']['guests'])->toHaveCount(1)
        ->and($current['data']['guests'][0])->toMatchArray([
            'vmid' => '100', 'name' => 'web-1', 'kind' => 'qemu', 'powerState' => 'running', 'readOnly' => false,
        ])
        ->and($pve->calls)->toBe([]);

    $this->travel(ProxmoxGuestInventory::CURRENT_FOR_MINUTES + 1)->minutes();

    $stale = mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests');
    expect($stale['data']['freshness'])->toBe('stale')
        ->and($stale['data']['guests'])->toHaveCount(1)
        ->and($pve->calls)->toBe([]);
});

test('a failed scan after success keeps stored guests and marks freshness stale with only a safe reason', function () {
    $pve = FakeProxmox::install()->vm(100, 'web-1');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $integration = guestInventoryIntegration($workspace);
    app(CloudServers::class)->sync($integration);
    $before = IntegrationSyncState::query()->sole();

    $pve->failNext('GET', 'cluster/resources', 500, ['message' => "cluster not ready - no quorum? secret-token-should-not-be-stored\n"]);
    expect(fn () => app(CloudServers::class)->sync($integration))->toThrow(IntegrationFailed::class);

    $state = IntegrationSyncState::query()->sole();
    expect(IntegrationServer::query()->count())->toBe(1)
        ->and(IntegrationServer::query()->sole()->name)->toBe('web-1')
        ->and($state->last_success_at?->equalTo($before->last_success_at))->toBeTrue()
        ->and($state->last_failure_at)->not->toBeNull()
        ->and($state->failure_reason)->toBe('invalid')
        ->and((string) $state->failure_reason)->not->toContain('secret')
        ->and((string) $state->failure_reason)->not->toContain('quorum');

    $pve->calls = [];

    $inventory = mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests');
    expect($inventory['error'])->toBeFalse()
        ->and($inventory['data']['freshness'])->toBe('stale')
        ->and($inventory['data']['failureReason'])->toBe('invalid')
        ->and($inventory['data']['checkedAt'])->not->toBeNull()
        ->and($inventory['data']['lastSuccessAt'])->not->toBeNull()
        ->and($inventory['data']['guests'])->toHaveCount(1)
        ->and($pve->calls)->toBe([]);
});

test('a successful empty scan is current with zero guests', function () {
    $pve = FakeProxmox::install();
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $integration = guestInventoryIntegration($workspace);

    app(CloudServers::class)->sync($integration);
    $pve->calls = [];

    $inventory = mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests');
    expect($inventory['error'])->toBeFalse()
        ->and($inventory['data']['freshness'])->toBe('current')
        ->and($inventory['data']['total'])->toBe(0)
        ->and($inventory['data']['guests'])->toBe([])
        ->and($inventory['data']['lastSuccessAt'])->not->toBeNull()
        ->and($pve->calls)->toBe([]);
});

test('LXC containers are read only and pagination is bounded', function () {
    $pve = FakeProxmox::install()
        ->vm(100, 'web-1')
        ->container(105, 'pihole', '198.51.100.9/24');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $integration = guestInventoryIntegration($workspace);
    app(CloudServers::class)->sync($integration);
    $pve->calls = [];

    $inventory = mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests');
    $guests = collect($inventory['data']['guests'])->keyBy('vmid');
    expect($guests['105'])->toMatchArray(['name' => 'pihole', 'kind' => 'lxc', 'readOnly' => true])
        ->and($guests['100'])->toMatchArray(['name' => 'web-1', 'kind' => 'qemu', 'readOnly' => false])
        ->and($inventory['data']['total'])->toBe(2);

    $one = mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests', ['limit' => 1]);
    expect($one['data'])->toMatchArray(['total' => 2, 'count' => 1, 'more' => true])
        ->and($one['data']['guests'][0]['name'])->toBe('pihole');
    $next = mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests', ['limit' => 1, 'offset' => 1]);
    expect($next['data'])->toMatchArray(['total' => 2, 'count' => 1, 'more' => false])
        ->and($next['data']['guests'][0]['name'])->toBe('web-1');
    expect(mcpCall($workspace, mcpKey($workspace), 'list_proxmox_guests', ['limit' => 1000])['error'])->toBeTrue()
        ->and($pve->calls)->toBe([]);
});

test('identical VMIDs stay scoped to their own workspace', function () {
    $pve = FakeProxmox::install()->vm(100, 'alpha-vm');
    $alphaWorkspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $betaWorkspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $alphaIntegration = guestInventoryIntegration($alphaWorkspace, 'alpha-pve');
    $betaIntegration = guestInventoryIntegration($betaWorkspace, 'beta-pve');

    app(CloudServers::class)->sync($alphaIntegration);
    $pve->guests[100]['name'] = 'beta-vm';
    app(CloudServers::class)->sync($betaIntegration);
    $pve->calls = [];

    $alpha = mcpCall($alphaWorkspace, mcpKey($alphaWorkspace), 'list_proxmox_guests');
    $beta = mcpCall($betaWorkspace, mcpKey($betaWorkspace), 'list_proxmox_guests');
    expect($alpha['data']['guests'])->toHaveCount(1)
        ->and($alpha['data']['guests'][0])->toMatchArray([
            'vmid' => '100', 'name' => 'alpha-vm', 'integrationId' => $alphaIntegration->id,
        ])
        ->and($beta['data']['guests'])->toHaveCount(1)
        ->and($beta['data']['guests'][0])->toMatchArray([
            'vmid' => '100', 'name' => 'beta-vm', 'integrationId' => $betaIntegration->id,
        ])
        ->and(IntegrationServer::query()->where('server_id', '100')->count())->toBe(2)
        ->and($pve->calls)->toBe([]);
});

test('reading inventory never links machines to guests by IP', function () {
    $pve = FakeProxmox::install()
        ->vm(100, 'web-1')
        ->withAgentAddresses(100, ['198.51.100.7/24']);
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $integration = guestInventoryIntegration($workspace);
    app(CloudServers::class)->sync($integration);
    $row = IntegrationServer::query()->sole();
    expect($row->machine_id)->toBeNull();

    Machine::factory()->for($workspace)->create(['name' => 'web-1', 'ip_address' => '198.51.100.7']);
    $pve->calls = [];

    $inventory = app(ProxmoxGuestInventory::class)->forWorkspace($workspace);
    expect($inventory['guests'])->toHaveCount(1)
        ->and($inventory['guests'][0])->not->toHaveKey('machineId')
        ->and($inventory['guests'][0])->not->toHaveKey('machine')
        ->and($row->fresh()->machine_id)->toBeNull()
        ->and(IntegrationServer::query()->whereNotNull('machine_id')->count())->toBe(0)
        ->and($pve->calls)->toBe([]);
});

test('the read tool is workspace scoped and works for read-only keys and viewers', function () {
    $pve = FakeProxmox::install()->vm(100, 'web-1');
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create();
    $other = Workspace::factory()->onPlan(Plan::Pro)->create();
    $integration = guestInventoryIntegration($workspace);
    app(CloudServers::class)->sync($integration);
    $pve->calls = [];

    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);
    $keys = [mcpKey($workspace, $viewer), mcpKey($workspace, scopes: [Scopes::READ])];

    foreach ($keys as $key) {
        $result = mcpCall($workspace, $key, 'list_proxmox_guests');
        expect($result['error'])->toBeFalse()
            ->and(collect($result['data']['guests'])->pluck('name')->all())->toBe(['web-1']);
    }

    mcpRequest($other, mcpKey($workspace), 'tools/call', [
        'name' => 'list_proxmox_guests',
        'arguments' => (object) [],
    ])->assertUnauthorized();
    expect($pve->calls)->toBe([]);
});
