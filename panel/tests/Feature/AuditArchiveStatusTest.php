<?php

use App\Enums\Plan;
use App\Models\Activity;
use App\Models\AuditArchive;
use App\Models\Workspace;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\PlanEntitlements;
use App\Support\Entitlements\SelfHostedEntitlements;
use Illuminate\Contracts\Filesystem\Filesystem as FilesystemContract;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config([
        'athelnos.edition' => 'self-hosted',
        'athelnos.audit_archive.disk' => null,
        'athelnos.audit_archive.prefix' => 'audit',
        'athelnos.audit_archive.after_days' => 1,
        'athelnos.audit_archive.batch' => 10,
    ]);
});

/**
 * @return array{exit: int, output: string, json: array<string, mixed>}
 */
function auditArchiveStatusResult(): array
{
    $exit = Artisan::call('audit:archive-status');
    $output = Artisan::output();

    return [
        'exit' => $exit,
        'output' => $output,
        'json' => json_decode($output, true, flags: JSON_THROW_ON_ERROR),
    ];
}

function auditArchiveHealthKey(string $disk, string $prefix): string
{
    return 'audit-archive:health:'.hash('sha256', $disk."\0".$prefix);
}

function auditStatusActivity(Workspace $workspace, string $action, int $daysAgo = 2, array $extra = []): Activity
{
    return Activity::query()->create([
        'workspace_id' => $workspace->id,
        'action' => $action,
        'subject' => $extra['subject'] ?? 'example',
        'meta' => $extra['meta'] ?? ['source' => 'test'],
        'actor_email' => $extra['actor_email'] ?? null,
        'ip' => $extra['ip'] ?? null,
        'created_at' => now()->subDays($daysAgo),
    ]);
}

test('it reports disabled defaults honestly even with old history', function () {
    $workspace = Workspace::factory()->create();
    $old = auditStatusActivity($workspace, 'old.action');
    AuditArchive::query()->create([
        'from_id' => $old->id,
        'through_id' => $old->id,
        'disk' => 'old-archive',
        'path' => 'old/2026/01/01/audit-1-1.jsonl.gz',
        'sha256' => str_repeat('a', 64),
        'format' => 'jsonl-v1',
        'entries' => 1,
        'bytes' => 100,
    ]);

    $result = auditArchiveStatusResult();

    expect($result['exit'])->toBe(0)
        ->and($result['json']['configured'])->toBeFalse()
        ->and($result['json']['enabled'])->toBeFalse()
        ->and($result['json']['state'])->toBe('disabled')
        ->and($result['json']['schedule'])->toMatchArray([
            'configured' => false,
            'edition' => 'self-hosted',
        ])
        ->and($result['json']['storage'])->toMatchArray([
            'configured' => false,
            'resolvable' => false,
        ])
        ->and($result['json']['run']['state'])->toBe('unknown')
        ->and($result['json']['run']['last_run_at'])->toBeNull()
        ->and($result['json']['last_successful_export'])->toBeNull()
        ->and($result['json']['retention']['archive_after_days'])->toBe(1)
        ->and($result['json']['retention']['local_activity']['policy'])->toBe('per_workspace')
        ->and($result['json']['retention']['archived_objects']['application_expiry'])->toBeFalse()
        ->and($result['json']['checks']['bucket'])->toBeFalse()
        ->and(Activity::query()->whereKey($old->id)->exists())->toBeTrue()
        ->and(AuditArchive::query()->count())->toBe(1);
});

test('configured before a run reports unknown and reflects the edition schedule', function () {
    config(['athelnos.audit_archive.disk' => 'archive']);
    $spy = Mockery::mock(FilesystemContract::class);
    Storage::set('archive', $spy);

    $result = auditArchiveStatusResult();

    expect($result['json']['configured'])->toBeTrue()
        ->and($result['json']['enabled'])->toBeTrue()
        ->and($result['json']['state'])->toBe('unknown')
        ->and($result['json']['schedule']['configured'])->toBeTrue()
        ->and($result['json']['run'])->toMatchArray([
            'state' => 'unknown',
            'last_run_at' => null,
            'last_result' => null,
            'last_success_at' => null,
            'last_failure_at' => null,
            'last_failure_reason' => null,
            'stale' => false,
        ])
        ->and($result['json']['last_successful_export'])->toBeNull();

    config(['athelnos.edition' => 'cloud']);
    $cloud = auditArchiveStatusResult();

    expect($cloud['json']['schedule'])->toMatchArray([
        'configured' => false,
        'edition' => 'cloud',
    ])->and($cloud['json']['enabled'])->toBeTrue();
});

test('a stale successful run is reported as stale while not yet run stays unknown', function () {
    config(['athelnos.audit_archive.disk' => 'archive', 'athelnos.audit_archive.prefix' => 'audit']);
    Storage::fake('archive');
    $old = now()->subDays(3)->toIso8601String();
    Cache::forever(auditArchiveHealthKey('archive', 'audit'), [
        'last_run_at' => $old,
        'last_result' => 'success',
        'last_success_at' => $old,
        'last_success_kind' => 'export',
    ]);

    $stale = auditArchiveStatusResult();

    expect($stale['json']['state'])->toBe('stale')
        ->and($stale['json']['stale'])->toBeTrue()
        ->and($stale['json']['run'])->toMatchArray([
            'state' => 'stale',
            'last_result' => 'success',
            'last_run_at' => $old,
            'stale' => true,
        ])
        ->and($stale['json']['last_successful_export'])->toBeNull();

    Cache::forget(auditArchiveHealthKey('archive', 'audit'));
    $never = auditArchiveStatusResult();

    expect($never['json']['state'])->toBe('unknown')
        ->and($never['json']['run']['state'])->toBe('unknown')
        ->and($never['json']['run']['stale'])->toBeFalse();
});

test('a configured disk missing from filesystems is not reported healthy', function () {
    config(['athelnos.audit_archive.disk' => 'missing-disk']);

    $result = auditArchiveStatusResult();

    expect($result['json']['configured'])->toBeTrue()
        ->and($result['json']['enabled'])->toBeFalse()
        ->and($result['json']['state'])->toBe('misconfigured')
        ->and($result['json']['storage'])->toMatchArray([
            'configured' => true,
            'resolvable' => false,
        ])
        ->and($result['json']['schedule']['configured'])->toBeTrue()
        ->and($result['json']['last_successful_export'])->toBeNull();
});

test('an empty completed run is not an export and a private write becomes one', function () {
    config(['athelnos.audit_archive.disk' => 'archive', 'athelnos.audit_archive.after_days' => 0]);
    Storage::fake('archive');

    $this->artisan('audit:archive')->assertExitCode(0);

    $empty = auditArchiveStatusResult();

    expect($empty['json']['state'])->toBe('ok')
        ->and($empty['json']['run']['last_result'])->toBe('success')
        ->and($empty['json']['run']['last_success_kind'])->toBe('empty')
        ->and($empty['json']['run']['last_run_at'])->not->toBeNull()
        ->and($empty['json']['last_successful_export'])->toBeNull()
        ->and(AuditArchive::query()->count())->toBe(0)
        ->and(Storage::disk('archive')->allFiles())->toBe([]);

    $workspace = Workspace::factory()->create();
    $old = auditStatusActivity($workspace, 'old.action');

    $this->artisan('audit:archive')->assertExitCode(0);

    $files = Storage::disk('archive')->allFiles();
    $exported = auditArchiveStatusResult();

    expect($files)->toHaveCount(1)
        ->and(Storage::disk('archive')->getVisibility($files[0]))->toBe('private')
        ->and($exported['json']['state'])->toBe('ok')
        ->and($exported['json']['run']['last_result'])->toBe('success')
        ->and($exported['json']['run']['last_success_kind'])->toBe('export')
        ->and($exported['json']['last_successful_export'])->toMatchArray([
            'through_id' => $old->id,
            'entries' => 1,
            'format' => 'jsonl-v1',
        ])
        ->and(Activity::query()->whereKey($old->id)->exists())->toBeTrue();
});

test('a failing fake storage is recorded with a safe code and a clean run recovers without erasing failure history', function () {
    config(['athelnos.audit_archive.disk' => 'archive', 'athelnos.audit_archive.after_days' => 0]);
    $workspace = Workspace::factory()->create();
    $old = auditStatusActivity($workspace, 'old.action');

    $failing = Mockery::mock(FilesystemContract::class);
    $failing->shouldReceive('put')->once()->andThrow(new RuntimeException('fixture-secret-exception /secret/path bucket-secret'));
    Storage::set('archive', $failing);

    $this->artisan('audit:archive')
        ->doesntExpectOutputToContain('fixture-secret-exception')
        ->doesntExpectOutputToContain('/secret/path')
        ->doesntExpectOutputToContain('bucket-secret')
        ->assertExitCode(1);

    $failed = auditArchiveStatusResult();

    expect($failed['json']['state'])->toBe('failed')
        ->and($failed['json']['run'])->toMatchArray([
            'state' => 'failed',
            'last_result' => 'failure',
            'last_failure_reason' => 'storage_error',
        ])
        ->and($failed['json']['run']['last_failure_at'])->not->toBeNull()
        ->and($failed['json']['run']['last_success_at'])->toBeNull()
        ->and($failed['json']['last_successful_export'])->toBeNull()
        ->and($failed['output'])->not->toContain('fixture-secret-exception')
        ->and($failed['output'])->not->toContain('/secret/path')
        ->and($failed['output'])->not->toContain('bucket-secret')
        ->and(AuditArchive::query()->count())->toBe(0)
        ->and(Activity::query()->whereKey($old->id)->exists())->toBeTrue();

    $failedAt = $failed['json']['run']['last_failure_at'];

    Storage::fake('archive');
    $this->artisan('audit:archive')->assertExitCode(0);

    $recovered = auditArchiveStatusResult();

    expect($recovered['json']['state'])->toBe('ok')
        ->and($recovered['json']['run']['last_result'])->toBe('success')
        ->and($recovered['json']['run']['last_success_kind'])->toBe('export')
        ->and($recovered['json']['run']['last_failure_at'])->toBe($failedAt)
        ->and($recovered['json']['run']['last_failure_reason'])->toBe('storage_error')
        ->and($recovered['json']['last_successful_export']['through_id'])->toBe($old->id)
        ->and(AuditArchive::query()->count())->toBe(1);
});

test('write and readback failures use allowlisted reasons', function () {
    config(['athelnos.audit_archive.disk' => 'archive', 'athelnos.audit_archive.after_days' => 0]);
    $workspace = Workspace::factory()->create();
    auditStatusActivity($workspace, 'old.action');

    $write = Mockery::mock(FilesystemContract::class);
    $write->shouldReceive('put')->once()->andReturn(false);
    Storage::set('archive', $write);

    $this->artisan('audit:archive')->assertExitCode(1);
    expect(auditArchiveStatusResult()['json']['run']['last_failure_reason'])->toBe('write_failed');

    $readback = Mockery::mock(FilesystemContract::class);
    $readback->shouldReceive('put')->once()->andReturn(true);
    $readback->shouldReceive('exists')->once()->andReturn(false);
    Storage::set('archive', $readback);

    $this->artisan('audit:archive')->assertExitCode(1);
    expect(auditArchiveStatusResult()['json']['run']['last_failure_reason'])->toBe('readback_failed');
});

test('a cursor failure is recorded once and a later clean run recovers', function () {
    config(['athelnos.audit_archive.disk' => 'archive', 'athelnos.audit_archive.after_days' => 0]);
    Storage::fake('archive');
    $workspace = Workspace::factory()->create();
    $old = auditStatusActivity($workspace, 'old.action');

    DB::unprepared("CREATE TRIGGER fail_audit_archive_insert BEFORE INSERT ON audit_archives BEGIN SELECT RAISE(ABORT, 'fixture-secret-cursor'); END");

    $this->artisan('audit:archive')
        ->doesntExpectOutputToContain('fixture-secret-cursor')
        ->assertExitCode(1);

    $failed = auditArchiveStatusResult();

    expect($failed['json']['state'])->toBe('failed')
        ->and($failed['json']['run']['last_failure_reason'])->toBe('cursor_failed')
        ->and($failed['json']['last_successful_export'])->toBeNull()
        ->and(AuditArchive::query()->count())->toBe(0);

    DB::unprepared('DROP TRIGGER fail_audit_archive_insert');
    $this->artisan('audit:archive')->assertExitCode(0);

    $recovered = auditArchiveStatusResult();

    expect($recovered['json']['state'])->toBe('ok')
        ->and($recovered['json']['run']['last_result'])->toBe('success')
        ->and($recovered['json']['run']['last_failure_reason'])->toBe('cursor_failed')
        ->and($recovered['json']['last_successful_export']['through_id'])->toBe($old->id)
        ->and(AuditArchive::query()->count())->toBe(1);
});

test('dry runs and manual overrides do not certify the configured target', function () {
    config(['athelnos.audit_archive.disk' => 'archive', 'athelnos.audit_archive.prefix' => 'audit', 'athelnos.audit_archive.after_days' => 0]);
    Storage::fake('archive');
    $workspace = Workspace::factory()->create();
    auditStatusActivity($workspace, 'old.action');

    $this->artisan('audit:archive', ['--dry-run' => true])->assertExitCode(0);

    $afterDryRun = auditArchiveStatusResult();

    expect($afterDryRun['json']['state'])->toBe('unknown')
        ->and($afterDryRun['json']['run']['last_run_at'])->toBeNull()
        ->and(Storage::disk('archive')->allFiles())->toBe([])
        ->and(AuditArchive::query()->count())->toBe(0);

    $this->artisan('audit:archive', ['--prefix' => 'other'])->assertExitCode(0);

    $afterOverride = auditArchiveStatusResult();

    expect($afterOverride['json']['state'])->toBe('unknown')
        ->and($afterOverride['json']['run']['last_run_at'])->toBeNull()
        ->and($afterOverride['json']['last_successful_export'])->toBeNull()
        ->and(AuditArchive::query()->count())->toBe(1);

    $this->artisan('audit:archive', ['--days' => 0])->assertExitCode(0);

    $afterDaysOverride = auditArchiveStatusResult();

    expect($afterDaysOverride['json']['run']['last_run_at'])->toBeNull()
        ->and($afterDaysOverride['json']['state'])->toBe('unknown');
});

test('health and exports are scoped to the current destination and prefix', function () {
    config(['athelnos.audit_archive.disk' => 'archive', 'athelnos.audit_archive.prefix' => 'audit', 'athelnos.audit_archive.after_days' => 0]);
    Storage::fake('archive');
    Storage::fake('other');
    $workspace = Workspace::factory()->create();
    $first = auditStatusActivity($workspace, 'first.action');

    $this->artisan('audit:archive')->assertExitCode(0);
    expect(auditArchiveStatusResult()['json']['last_successful_export']['through_id'])->toBe($first->id);

    config(['athelnos.audit_archive.disk' => 'other', 'athelnos.audit_archive.prefix' => 'different']);
    $other = auditArchiveStatusResult();

    expect($other['json']['state'])->toBe('unknown')
        ->and($other['json']['run']['last_run_at'])->toBeNull()
        ->and($other['json']['last_successful_export'])->toBeNull();

    config(['athelnos.audit_archive.disk' => 'archive', 'athelnos.audit_archive.prefix' => 'changed']);
    $prefix = auditArchiveStatusResult();

    expect($prefix['json']['state'])->toBe('unknown')
        ->and($prefix['json']['run']['last_run_at'])->toBeNull()
        ->and($prefix['json']['last_successful_export'])->toBeNull();

    $this->artisan('audit:archive')->assertExitCode(0);
    $empty = auditArchiveStatusResult();

    expect($empty['json']['state'])->toBe('ok')
        ->and($empty['json']['run']['last_success_kind'])->toBe('empty')
        ->and($empty['json']['last_successful_export'])->toBeNull();
});

test('retention is read only, reflects per workspace activity policy and disclaims object expiry', function () {
    config(['athelnos.edition' => 'cloud', 'athelnos.audit_archive.after_days' => 7]);
    app()->forgetInstance(Entitlements::class);
    app()->instance(Entitlements::class, new PlanEntitlements);

    $essential = Workspace::factory()->onPlan(Plan::Essential)->create();
    $pro = Workspace::factory()->onPlan(Plan::Pro)->create();
    $business = Workspace::factory()->onPlan(Plan::Business)->create();
    $old = auditStatusActivity($essential, 'old.action');
    auditStatusActivity($pro, 'old.action');
    auditStatusActivity($business, 'old.action');
    $archive = AuditArchive::query()->create([
        'from_id' => $old->id,
        'through_id' => $old->id,
        'disk' => 'archive',
        'path' => 'audit/2026/01/01/audit-1-1.jsonl.gz',
        'sha256' => str_repeat('b', 64),
        'format' => 'jsonl-v1',
        'entries' => 1,
        'bytes' => 100,
    ]);

    $beforeActivities = Activity::query()->count();
    $beforeArchives = AuditArchive::query()->count();
    $result = auditArchiveStatusResult();
    $retention = $result['json']['retention'];

    expect($retention['archive_after_days'])->toBe(7)
        ->and($retention['local_activity'])->toMatchArray([
            'enforced_by' => 'logs:prune',
            'policy' => 'per_workspace',
            'workspace_count' => 3,
            'min_days' => 90,
            'max_days' => 365,
        ])
        ->and($retention['local_activity']['by_days'])->toBe([90 => 1, 180 => 1, 365 => 1])
        ->and($retention['local_activity']['note'])->toContain('logs:prune')
        ->and($retention['archived_objects'])->toMatchArray([
            'application_expiry' => false,
            'enforced_by' => 'storage_provider_lifecycle',
        ])
        ->and($retention['archived_objects']['note'])->toContain('no expiry')
        ->and($retention['archived_objects']['note'])->toContain('lifecycle')
        ->and(Activity::query()->count())->toBe($beforeActivities)
        ->and(AuditArchive::query()->count())->toBe($beforeArchives)
        ->and(AuditArchive::query()->whereKey($archive->id)->exists())->toBeTrue();
});

test('self hosted local activity retention uses the configured self hosted limit', function () {
    config([
        'athelnos.edition' => 'self-hosted',
        'athelnos.self_hosted.activity_retention_days' => 45,
    ]);
    app()->forgetInstance(Entitlements::class);
    app()->instance(Entitlements::class, new SelfHostedEntitlements);
    Workspace::factory()->count(2)->create();

    $retention = auditArchiveStatusResult()['json']['retention']['local_activity'];

    expect($retention['by_days'])->toBe([45 => 2])
        ->and($retention['min_days'])->toBe(45)
        ->and($retention['max_days'])->toBe(45);
});

test('status output does not leak archive content, paths, bucket secrets or cache identity', function () {
    $secretDisk = 'archive-secret-disk';
    $secretPrefix = 'secret-prefix-9f3';
    config([
        'athelnos.audit_archive.disk' => $secretDisk,
        'athelnos.audit_archive.prefix' => $secretPrefix,
        'athelnos.audit_archive.after_days' => 0,
        'filesystems.disks.'.$secretDisk => [
            'driver' => 's3',
            'key' => 'key-secret-value',
            'secret' => 'credential-secret-value',
            'bucket' => 'bucket-secret-value',
            'endpoint' => 'https://endpoint-secret-value.example',
            'region' => 'region-secret-value',
        ],
    ]);
    Storage::fake($secretDisk);

    $workspace = Workspace::factory()->create();
    $old = auditStatusActivity($workspace, 'secret-action-value', 2, [
        'subject' => 'secret-subject-value',
        'meta' => ['token' => 'meta-secret-value'],
        'actor_email' => 'actor-secret@example.test',
        'ip' => '203.0.113.77',
    ]);

    $this->artisan('audit:archive')->assertExitCode(0);

    $result = auditArchiveStatusResult();
    $cacheKey = auditArchiveHealthKey($secretDisk, $secretPrefix);
    $output = $result['output'];

    expect($result['json']['enabled'])->toBeTrue()
        ->and($result['json']['last_successful_export']['through_id'])->toBe($old->id)
        ->and($output)->not->toContain($secretDisk)
        ->and($output)->not->toContain($secretPrefix)
        ->and($output)->not->toContain('key-secret-value')
        ->and($output)->not->toContain('credential-secret-value')
        ->and($output)->not->toContain('bucket-secret-value')
        ->and($output)->not->toContain('endpoint-secret-value')
        ->and($output)->not->toContain('region-secret-value')
        ->and($output)->not->toContain('secret-action-value')
        ->and($output)->not->toContain('secret-subject-value')
        ->and($output)->not->toContain('meta-secret-value')
        ->and($output)->not->toContain('actor-secret@example.test')
        ->and($output)->not->toContain('203.0.113.77')
        ->and($output)->not->toContain('.jsonl')
        ->and($output)->not->toContain('audit-archive:health:')
        ->and($output)->not->toContain($cacheKey)
        ->and($output)->toContain('audit:verify-archive');
});

test('a poisoned cache reason is sanitized to an allowlisted code', function () {
    $secretDisk = 'archive-poison-disk';
    $secretPrefix = 'poison-prefix';
    config([
        'athelnos.audit_archive.disk' => $secretDisk,
        'athelnos.audit_archive.prefix' => $secretPrefix,
    ]);
    Storage::fake($secretDisk);
    $cacheKey = auditArchiveHealthKey($secretDisk, $secretPrefix);
    Cache::forever($cacheKey, [
        'last_run_at' => now()->toIso8601String(),
        'last_result' => 'failure',
        'last_failure_at' => now()->toIso8601String(),
        'last_failure_reason' => 'raw-exception-secret /bucket/path',
    ]);

    $result = auditArchiveStatusResult();

    expect($result['json']['state'])->toBe('failed')
        ->and($result['json']['run']['last_failure_reason'])->toBeNull()
        ->and($result['output'])->not->toContain('raw-exception-secret')
        ->and($result['output'])->not->toContain('/bucket/path');
});
