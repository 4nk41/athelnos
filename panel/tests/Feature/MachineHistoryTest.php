<?php

use App\Enums\WorkspaceRole;
use App\Models\Machine;
use App\Models\MachineSample;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;

function machineHistoryNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-10-05 12:00:30', 'UTC');
}

function machineHistorySample(Machine $machine, int $ts, array $attributes = []): MachineSample
{
    return MachineSample::query()->create([
        'machine_id' => $machine->id,
        'ts' => $ts,
        'samples' => 1,
        'cpu' => 10,
        'cpu_max' => 20,
        'mem_used' => 100,
        'mem_max' => 200,
        'disk_percent' => 30,
        'load_1' => 0.5,
        'load_5' => 0.4,
        'load_15' => 0.3,
        'processes' => 5,
        'net_rx' => 1000,
        'net_tx' => 2000,
        ...$attributes,
    ]);
}

function machineHistoryUrl(Workspace $workspace, Machine $machine, string $suffix = '', array $query = []): string
{
    return $workspace->url().'/machines/'.$machine->id.'/history'.$suffix.($query === [] ? '' : '?'.http_build_query($query));
}

test('minute history returns observed rows in order with explicit unit labels', function () {
    $this->travelTo(machineHistoryNow());
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'web-1']);
    $minute = machineHistoryNow()->startOfMinute();
    $earlier = $minute->subMinute();
    $later = machineHistorySample($machine, $minute->getTimestamp(), [
        'samples' => 4, 'cpu' => 40, 'cpu_max' => 90, 'mem_used' => 300, 'mem_max' => 400,
        'disk_percent' => 50, 'load_1' => 1.25, 'load_5' => 0.75, 'load_15' => 0.5,
        'processes' => 12, 'net_rx' => 3000, 'net_tx' => 4000,
    ]);
    machineHistorySample($machine, $earlier->getTimestamp(), [
        'samples' => 2, 'cpu' => 10, 'cpu_max' => 30, 'mem_used' => 100, 'mem_max' => 200,
        'disk_percent' => 25, 'load_1' => 0.5, 'load_5' => 0.4, 'load_15' => 0.3,
        'processes' => 7, 'net_rx' => 1000, 'net_tx' => 2000,
    ]);

    $query = [
        'from' => machineHistoryNow()->subHour()->toIso8601String(),
        'to' => machineHistoryNow()->toIso8601String(),
        'bucket' => 'minute',
    ];
    $data = $this->actingAs($workspace->owner)
        ->getJson(machineHistoryUrl($workspace, $machine, '', $query))
        ->assertOk()
        ->json('data');

    expect($data)->toMatchArray([
        'machine' => ['id' => $machine->id, 'name' => 'web-1'],
        'from' => machineHistoryNow()->subHour()->toIso8601String(),
        'to' => machineHistoryNow()->toIso8601String(),
        'bucket' => 'minute',
        'bucketSeconds' => 60,
        'count' => 2,
        'limit' => 500,
    ])
        ->and($data['units'])->toMatchArray(['cpuPercent' => 'percent', 'memoryBytes' => 'bytes', 'diskPercent' => 'percent', 'networkBytes' => 'bytes'])
        ->and(array_column($data['points'], 'ts'))->toBe([$earlier->getTimestamp(), $minute->getTimestamp()])
        ->and($data['points'][1])->toBe([
            'at' => CarbonImmutable::createFromTimestampUTC($minute->getTimestamp())->toIso8601String(),
            'ts' => $minute->getTimestamp(),
            'cpuPercent' => 40,
            'cpuMaxPercent' => 90,
            'memoryBytes' => ['used' => 300, 'max' => 400],
            'diskPercent' => 50,
            'load1' => 1.25,
            'load5' => 0.75,
            'load15' => 0.5,
            'processes' => 12,
            'networkBytes' => ['rx' => 3000, 'tx' => 4000],
            'samples' => 4,
        ])
        ->and($later->ts)->toBe($minute->getTimestamp());
});

test('auto history aggregates averages and peaks and fills gaps with at most 120 points', function () {
    $this->travelTo(machineHistoryNow());
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $start = machineHistoryNow()->subDay();
    $first = CarbonImmutable::createFromTimestamp(intdiv($start->getTimestamp(), 720) * 720 + 720, 'UTC');
    $second = $first->addMinutes(6);
    $last = CarbonImmutable::createFromTimestamp(intdiv(machineHistoryNow()->getTimestamp(), 720) * 720, 'UTC');

    machineHistorySample($machine, $first->getTimestamp(), [
        'samples' => 2, 'cpu' => 10, 'cpu_max' => 80, 'mem_used' => 100, 'mem_max' => 200,
        'disk_percent' => 40, 'load_1' => 1, 'load_5' => 2, 'load_15' => 3,
        'processes' => 10, 'net_rx' => 100, 'net_tx' => 200,
    ]);
    machineHistorySample($machine, $second->getTimestamp(), [
        'samples' => 3, 'cpu' => 30, 'cpu_max' => 90, 'mem_used' => 300, 'mem_max' => 500,
        'disk_percent' => 60, 'load_1' => 3, 'load_5' => 4, 'load_15' => 5,
        'processes' => 20, 'net_rx' => 50, 'net_tx' => 70,
    ]);
    machineHistorySample($machine, $last->getTimestamp(), ['samples' => 4, 'cpu' => 50, 'cpu_max' => 60]);
    machineHistorySample($machine, $first->subMinutes(12)->getTimestamp(), ['samples' => 1, 'cpu' => 99]);

    $query = [
        'from' => $start->toIso8601String(),
        'to' => machineHistoryNow()->toIso8601String(),
    ];
    $data = $this->actingAs($workspace->owner)
        ->getJson(machineHistoryUrl($workspace, $machine, '', $query))
        ->assertOk()
        ->json('data');

    expect($data['bucket'])->toBe('auto')
        ->and($data['bucketSeconds'])->toBe(720)
        ->and($data['count'])->toBe(120)
        ->and($data['points'])->toHaveCount(120)
        ->and($data['limit'])->toBeNull()
        ->and($data['points'][0])->toBe([
            'at' => $first->toIso8601String(),
            'ts' => $first->getTimestamp(),
            'cpuPercent' => 20,
            'cpuMaxPercent' => 90,
            'memoryBytes' => ['used' => 200, 'max' => 500],
            'diskPercent' => 60,
            'load1' => 2,
            'load5' => 3,
            'load15' => 4,
            'processes' => 15,
            'networkBytes' => ['rx' => 150, 'tx' => 270],
            'samples' => 5,
        ])
        ->and($data['points'][1])->toMatchArray([
            'at' => $first->addSeconds(720)->toIso8601String(),
            'ts' => $first->addSeconds(720)->getTimestamp(),
            'cpuPercent' => null,
            'memoryBytes' => ['used' => null, 'max' => null],
            'samples' => 0,
        ])
        ->and($data['points'][119])->toMatchArray([
            'ts' => $last->getTimestamp(),
            'cpuPercent' => 50,
            'samples' => 4,
        ]);
});

test('auto history chooses a minute bucket for short windows and keeps at most 120 points', function () {
    $this->travelTo(machineHistoryNow());
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();

    $data = $this->actingAs($workspace->owner)
        ->getJson(machineHistoryUrl($workspace, $machine, '', [
            'from' => machineHistoryNow()->subHours(2)->toIso8601String(),
            'to' => machineHistoryNow()->toIso8601String(),
        ]))
        ->assertOk()
        ->json('data');

    expect($data['bucket'])->toBe('auto')
        ->and($data['bucketSeconds'])->toBe(60)
        ->and($data['points'])->toHaveCount(120);
});

test('history rejects invalid ranges, invalid timestamps and invalid limits', function () {
    $this->travelTo(machineHistoryNow());
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $now = machineHistoryNow();
    $valid = ['from' => $now->subHour()->toIso8601String(), 'to' => $now->toIso8601String()];
    $get = fn (array $query) => $this->actingAs($workspace->owner)
        ->getJson(machineHistoryUrl($workspace, $machine, '', $query));

    $get(['to' => $valid['to']])->assertStatus(422)->assertJsonValidationErrors('from');
    $get(['from' => $valid['from']])->assertStatus(422)->assertJsonValidationErrors('to');
    $get(['from' => 'yesterday', 'to' => $valid['to']])->assertStatus(422)->assertJsonValidationErrors('from');
    $get(['from' => '2026-02-30T12:00:00Z', 'to' => $valid['to']])->assertStatus(422)->assertJsonValidationErrors('from');
    $get(['from' => $valid['from'], 'to' => 'not-a-time'])->assertStatus(422)->assertJsonValidationErrors('to');
    $get(['from' => $valid['to'], 'to' => $valid['from']])->assertStatus(422)->assertJsonValidationErrors('to');
    $get(['from' => $now->subDays(30)->subSecond()->toIso8601String(), 'to' => $valid['to']])
        ->assertStatus(422)->assertJsonValidationErrors('from');
    $get(['from' => $now->subDays(20)->toIso8601String(), 'to' => $now->addDays(11)->toIso8601String()])
        ->assertStatus(422)->assertJsonValidationErrors('to');
    $get([...$valid, 'bucket' => 'hour'])->assertStatus(422)->assertJsonValidationErrors('bucket');
    $get([...$valid, 'bucket' => 'minute', 'limit' => 0])->assertStatus(422)->assertJsonValidationErrors('limit');
    $get([...$valid, 'bucket' => 'minute', 'limit' => 2001])->assertStatus(422)->assertJsonValidationErrors('limit');

    foreach ([1, 2, 3] as $minute) {
        machineHistorySample($machine, $now->startOfMinute()->subMinutes($minute)->getTimestamp());
    }
    $get([...$valid, 'bucket' => 'minute', 'limit' => 2])
        ->assertStatus(422)
        ->assertJsonValidationErrors('limit');
    expect($get([...$valid, 'bucket' => 'minute', 'limit' => 3])->assertOk()->json('data.count'))->toBe(3);
});

test('history export streams bounded CSV with unit headers and inert formula cells', function () {
    $this->travelTo(machineHistoryNow());
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => '=1+1']);
    $minute = machineHistoryNow()->startOfMinute();
    machineHistorySample($machine, $minute->getTimestamp(), [
        'samples' => 4, 'cpu' => 40, 'cpu_max' => 90, 'mem_used' => 300, 'mem_max' => 400,
        'disk_percent' => 50, 'load_1' => 1.25, 'load_5' => 0.75, 'load_15' => 0.5,
        'processes' => 12, 'net_rx' => 3000, 'net_tx' => 4000,
    ]);
    machineHistorySample($machine, $minute->subMinute()->getTimestamp());
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => WorkspaceRole::Viewer->value]);
    $query = [
        'from' => machineHistoryNow()->subHour()->toIso8601String(),
        'to' => machineHistoryNow()->toIso8601String(),
        'bucket' => 'minute',
    ];

    $this->actingAs($viewer)
        ->getJson(machineHistoryUrl($workspace, $machine, '', $query))
        ->assertOk()
        ->assertJsonPath('data.count', 2);

    $response = $this->actingAs($viewer)
        ->get(machineHistoryUrl($workspace, $machine, '/export', $query))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    $csv = $response->streamedContent();
    $lines = preg_split('/\r\n|\n|\r/', trim($csv)) ?: [];

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toContain('at (UTC ISO-8601)')
        ->and($lines[0])->toContain('cpuPercent (avg percent)')
        ->and($lines[0])->toContain('memoryBytes.used (avg bytes)')
        ->and($lines[0])->toContain('networkBytes.rx (bytes)')
        ->and($lines[0])->toContain('samples (count)')
        ->and($lines[1])->toStartWith("'=1+1,")
        ->and($lines[1])->toContain((string) $minute->subMinute()->getTimestamp())
        ->and($lines[2])->toStartWith("'=1+1,")
        ->and($lines[2])->toContain((string) $minute->getTimestamp())
        ->and($lines[2])->toContain(',40,90,300,400,50,1.25,0.75,0.5,12,3000,4000,4');

    $this->actingAs($viewer)
        ->get(machineHistoryUrl($workspace, $machine, '/export', [...$query, 'limit' => 1]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('limit');
});

test('history routes stay inside their workspace and viewers may read and export', function () {
    $this->travelTo(machineHistoryNow());
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $other = Workspace::factory()->create();
    $query = [
        'from' => machineHistoryNow()->subHour()->toIso8601String(),
        'to' => machineHistoryNow()->toIso8601String(),
        'bucket' => 'minute',
    ];

    $this->actingAs($other->owner)
        ->getJson(machineHistoryUrl($other, $machine, '', $query))
        ->assertNotFound();
    $this->actingAs($other->owner)
        ->get(machineHistoryUrl($other, $machine, '/export', $query))
        ->assertNotFound();

    expect(route('workspace.machines.history', ['workspace' => $workspace->slug, 'machine' => $machine->id]))
        ->toContain('/machines/'.$machine->id.'/history')
        ->and(route('workspace.machines.history.export', ['workspace' => $workspace->slug, 'machine' => $machine->id]))
        ->toContain('/machines/'.$machine->id.'/history/export');
});
