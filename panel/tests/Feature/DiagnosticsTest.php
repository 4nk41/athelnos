<?php

use App\Enums\Plan;
use App\Mcp\Scopes;
use App\Mcp\ToolRegistry;
use App\Mcp\Tools\DiagnosticsTools;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\DiagnosticCheckResult;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\Workspace;
use App\Support\Diagnostics\CheckResults;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config()->set('mcp.groups', [DiagnosticsTools::class]);
    config()->set('daemon.commands_enabled', false);
    Http::fake();
});

/** @return array{0: Workspace, 1: Machine, 2: string} */
function diagWorkspace(string $name = 'Acme'): array
{
    $workspace = Workspace::factory()->onPlan(Plan::Pro)->create(['name' => $name]);
    $machine = Machine::factory()->for($workspace)->create(['name' => Str::lower(str_replace(' ', '-', $name)).'-1']);
    $machine->forceFill([
        'uid' => (string) Str::uuid(),
        'last_seen_at' => now(),
        'daemon_version' => 'v0.2.0',
        'inventory' => ['scanned_at' => now()->getTimestamp(), 'complete' => true, 'listeners' => [], 'services' => [
            ['key' => 'docker:aaa', 'name' => 'shop', 'kind' => 'app', 'manager' => 'docker', 'status' => 'running', 'ports' => [], 'details' => ['managed' => 'true']],
        ]],
    ])->save();

    return [$workspace, $machine, mcpKey($workspace)];
}

function diagApiKey(Workspace $workspace): string
{
    return McpToken::issueKey($workspace, $workspace->owner, 'Diagnostics API', Scopes::ALL, McpToken::API)[1];
}

test('typed check result ingestion is bounded, passive and readable through MCP and the API', function () {
    [$workspace, $machine, $key] = diagWorkspace();
    $observed = now()->subMinutes(2)->startOfSecond();
    $payload = [
        'machine' => 'acme-1',
        'source' => 'uptime',
        'external_id' => 'check-42',
        'check_key' => 'api-tls',
        'check_name' => 'API TLS certificate',
        'check_type' => 'http',
        'status' => 'warn',
        'service' => 'docker:aaa',
        'summary' => 'Certificate expires in 12 days.',
        'observed_at' => $observed->toIso8601String(),
        'details' => [
            ['key' => 'days_left', 'value' => '12'],
            ['key' => 'issuer', 'value' => 'Example CA'],
        ],
    ];

    $result = mcpCall($workspace, $key, 'ingest_check_result', $payload);
    expect($result['error'])->toBeFalse()
        ->and($result['data']['readOnly'])->toBeTrue()
        ->and($result['data']['note'])->toContain('read-only diagnostic evidence')
        ->and($result['data']['result'])->toMatchArray([
            'source' => 'uptime',
            'externalId' => 'check-42',
            'checkKey' => 'api-tls',
            'checkName' => 'API TLS certificate',
            'checkType' => 'http',
            'status' => 'warn',
            'service' => 'docker:aaa',
            'summary' => 'Certificate expires in 12 days.',
            'readOnly' => true,
            'machine' => ['id' => $machine->id, 'name' => 'acme-1'],
        ])
        ->and($result['data']['result']['details'])->toBe(['days_left' => '12', 'issuer' => 'Example CA'])
        ->and($result['data']['result']['observedAt'])->toBe($observed->copy()->utc()->toIso8601String());

    $stored = DiagnosticCheckResult::query()->sole();
    expect($stored->workspace_id)->toBe($workspace->id)
        ->and($stored->machine_id)->toBe($machine->id)
        ->and($stored->received_at)->not->toBeNull()
        ->and($stored->observed_at->toIso8601String())->toBe($observed->copy()->utc()->toIso8601String())
        ->and(DaemonJob::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'diagnostic.ingest')->sole()->subject)->toBe('api-tls');
    Http::assertNothingSent();

    [$otherWorkspace, , $otherKey] = diagWorkspace('Other');
    $otherStored = CheckResults::ingest($otherWorkspace, [
        'source' => 'monitoring',
        'check_key' => 'db-replication',
        'check_type' => 'tcp',
        'status' => 'pass',
        'observed_at' => $observed->copy()->subMinute()->toIso8601String(),
    ]);

    $list = mcpCall($workspace, $key, 'list_check_results', [
        'machine' => $machine->id,
        'source' => 'uptime',
        'check_type' => 'http',
        'status' => 'warn',
        'check_key' => 'api-tls',
        'service' => 'docker:aaa',
        'from' => $observed->copy()->subMinute()->toIso8601String(),
        'to' => $observed->copy()->addMinute()->toIso8601String(),
        'limit' => 10,
        'offset' => 0,
    ]);
    expect($list['error'])->toBeFalse()
        ->and($list['data']['readOnly'])->toBeTrue()
        ->and($list['data']['total'])->toBe(1)
        ->and($list['data']['count'])->toBe(1)
        ->and($list['data']['more'])->toBeFalse()
        ->and($list['data']['results'][0]['id'])->toBe($stored->id);

    $get = mcpCall($workspace, $key, 'get_check_result', ['result' => $stored->id]);
    expect($get['error'])->toBeFalse()
        ->and($get['data']['readOnly'])->toBeTrue()
        ->and($get['data']['result']['id'])->toBe($stored->id)
        ->and($get['data']['result']['source'])->toBe('uptime');

    $apiKey = diagApiKey($workspace);
    $apiIngest = $this->withHeader('Authorization', "Bearer {$apiKey}")->postJson('/api/v1/check-results', [
        'source' => 'backup',
        'check_key' => 'nightly-backup',
        'check_type' => 'backup',
        'status' => 'pass',
        'observed_at' => $observed->copy()->addSeconds(30)->toIso8601String(),
    ]);
    $apiIngest->assertOk()
        ->assertJsonPath('data.readOnly', true)
        ->assertJsonPath('data.result.source', 'backup')
        ->assertJsonPath('data.result.checkType', 'backup');

    $apiList = $this->withHeader('Authorization', "Bearer {$apiKey}")
        ->getJson("/api/v1/machines/{$machine->id}/check-results?limit=5");
    $apiList->assertOk()
        ->assertJsonPath('data.readOnly', true)
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.results.0.id', $stored->id);

    $this->withHeader('Authorization', "Bearer {$apiKey}")
        ->getJson("/api/v1/check-results/{$stored->id}")
        ->assertOk()
        ->assertJsonPath('data.readOnly', true)
        ->assertJsonPath('data.result.id', $stored->id);

    expect($otherStored->workspace_id)->toBe($otherWorkspace->id);
});

test('check result schemas and ingestion enforce only bounded typed read-only fields', function () {
    [$workspace, , $key] = diagWorkspace();
    $tools = app(ToolRegistry::class);
    $ingest = $tools->find('ingest_check_result')->inputSchema();
    $list = $tools->find('list_check_results')->inputSchema();

    expect($ingest['additionalProperties'])->toBeFalse()
        ->and($ingest['required'])->toBe(['source', 'check_key', 'status', 'observed_at'])
        ->and($ingest['properties']['source']['maxLength'])->toBe(40)
        ->and($ingest['properties']['check_key']['maxLength'])->toBe(120)
        ->and($ingest['properties']['check_type']['enum'])->toBe(CheckResults::TYPES)
        ->and($ingest['properties']['status']['enum'])->toBe(CheckResults::STATUSES)
        ->and($ingest['properties']['details']['maxItems'])->toBe(20)
        ->and($ingest['properties']['details']['items']['additionalProperties'])->toBeFalse()
        ->and($ingest['properties']['details']['items']['properties']['key']['maxLength'])->toBe(64)
        ->and($ingest['properties']['details']['items']['properties']['value']['maxLength'])->toBe(500)
        ->and($list['additionalProperties'])->toBeFalse()
        ->and($list['properties']['limit']['maximum'])->toBe(200)
        ->and($list['properties']['offset']['maximum'])->toBe(10000);

    $base = [
        'source' => 'uptime',
        'check_key' => 'api',
        'status' => 'pass',
        'observed_at' => now()->subMinute()->toIso8601String(),
    ];

    $cases = [
        'missing source' => [array_diff_key($base, ['source' => true]), 'source'],
        'bad source' => [['source' => '../UPPER'] + $base, 'source'],
        'bad status' => [['status' => 'ok'] + $base, 'status'],
        'bad check type' => [['check_type' => 'shell'] + $base, 'check_type'],
        'no timezone' => [['observed_at' => '2026-12-25T10:00:00'] + $base, 'observed_at'],
        'future timestamp' => [['observed_at' => now()->addMinutes(10)->toIso8601String()] + $base, 'observed_at'],
        'too many details' => [['details' => array_map(fn (int $i) => ['key' => "k{$i}", 'value' => 'v'], range(1, 21))] + $base, 'details'],
        'extra detail field' => [['details' => [['key' => 'latency_ms', 'value' => '42', 'command' => 'id']]] + $base, 'details'],
        'bad detail key' => [['details' => [['key' => 'Bad Key', 'value' => '42']]] + $base, 'details'],
        'long detail value' => [['details' => [['key' => 'summary', 'value' => str_repeat('x', 501)]]] + $base, 'details'],
        'duplicate detail key' => [['details' => [['key' => 'latency_ms', 'value' => '1'], ['key' => 'latency_ms', 'value' => '2']]] + $base, 'details'],
        'unknown shell field' => [['command' => 'id'] + $base, 'Unexpected field'],
        'unknown lifecycle field' => [['action' => 'restart'] + $base, 'Unexpected field'],
    ];

    foreach ($cases as $label => [$arguments, $needle]) {
        $response = mcpCall($workspace, $key, 'ingest_check_result', $arguments);
        expect($response['error'])->toBeTrue($label)
            ->and(mb_strtolower($response['text']))->toContain(mb_strtolower((string) $needle));
    }

    expect(DiagnosticCheckResult::query()->count())->toBe(0)
        ->and(DaemonJob::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('diagnostics are isolated by workspace for listing, lookup, ingestion and machine filters', function () {
    [$workspace, $machine, $key] = diagWorkspace('Acme');
    [$other, $otherMachine, $otherKey] = diagWorkspace('Other');

    $mine = CheckResults::ingest($workspace, [
        'source' => 'uptime',
        'check_key' => 'mine',
        'status' => 'pass',
        'observed_at' => now()->subMinute()->toIso8601String(),
        'machine_id' => $machine->id,
    ]);
    $theirs = CheckResults::ingest($other, [
        'source' => 'uptime',
        'check_key' => 'theirs',
        'status' => 'fail',
        'observed_at' => now()->subMinute()->toIso8601String(),
        'machine_id' => $otherMachine->id,
    ]);

    expect(collect(mcpCall($workspace, $key, 'list_check_results')['data']['results'])->pluck('id')->all())->toBe([$mine->id])
        ->and(collect(mcpCall($other, $otherKey, 'list_check_results')['data']['results'])->pluck('id')->all())->toBe([$theirs->id]);

    expect(mcpCall($workspace, $key, 'get_check_result', ['result' => $theirs->id])['error'])->toBeTrue()
        ->and(mcpCall($workspace, $key, 'get_check_result', ['result' => $theirs->id])['text'])->toContain('No check result')
        ->and(mcpCall($workspace, $key, 'list_check_results', ['machine' => $otherMachine->id])['error'])->toBeTrue()
        ->and(mcpCall($other, $otherKey, 'ingest_check_result', [
            'machine' => $machine->id,
            'source' => 'uptime',
            'check_key' => 'cross',
            'status' => 'pass',
            'observed_at' => now()->subMinute()->toIso8601String(),
        ])['error'])->toBeTrue();

    expect(fn () => CheckResults::ingest($workspace, [
        'source' => 'uptime',
        'check_key' => 'cross-id',
        'status' => 'pass',
        'observed_at' => now()->subMinute()->toIso8601String(),
        'machine_id' => $otherMachine->id,
    ]))->toThrow(ValidationException::class);

    expect(fn () => CheckResults::listing($workspace, ['machine_id' => $otherMachine->id]))
        ->toThrow(ValidationException::class);

    $otherApi = diagApiKey($other);
    $this->withHeader('Authorization', "Bearer {$otherApi}")
        ->getJson("/api/v1/check-results/{$mine->id}")
        ->assertStatus(422)
        ->assertJsonPath('error.type', 'unprocessable');
    $this->withHeader('Authorization', "Bearer {$otherApi}")
        ->getJson("/api/v1/machines/{$machine->id}/check-results")
        ->assertStatus(422);

    expect(DiagnosticCheckResult::query()->count())->toBe(2);
});

test('the diagnostic check results migration rolls back and migrates again cleanly', function () {
    $schema = DB::getSchemaBuilder();
    $migration = require database_path('migrations/2026_12_31_020400_create_diagnostic_check_results_table.php');
    expect($schema->hasTable('diagnostic_check_results'))->toBeTrue();

    $migration->down();
    expect($schema->hasTable('diagnostic_check_results'))->toBeFalse();

    $migration->up();
    expect($schema->hasTable('diagnostic_check_results'))->toBeTrue();
});
