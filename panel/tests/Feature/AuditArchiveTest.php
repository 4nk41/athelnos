<?php

use App\Models\Activity;
use App\Models\AuditArchive;
use App\Models\Workspace;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('archive');
    config([
        'athelnos.audit_archive.disk' => 'archive',
        'athelnos.audit_archive.prefix' => 'audit',
        'athelnos.audit_archive.after_days' => 0,
        'athelnos.audit_archive.batch' => 2,
    ]);
});

function archivedActivity(Workspace $workspace, string $action, int $minutesAgo = 5): Activity
{
    return Activity::query()->create([
        'workspace_id' => $workspace->id,
        'action' => $action,
        'subject' => 'example',
        'meta' => ['source' => 'test'],
        'created_at' => now()->subMinutes($minutesAgo),
    ]);
}

test('it uploads old activity once and advances the cursor', function () {
    $workspace = Workspace::factory()->create();
    $first = archivedActivity($workspace, 'machine.restart');
    $second = archivedActivity($workspace, 'machine.reboot');
    $third = archivedActivity($workspace, 'backup.run');

    $this->artisan('audit:archive')->assertExitCode(0);

    $files = Storage::disk('archive')->allFiles();
    expect($files)->toHaveCount(1)
        ->and($files[0])->toStartWith('audit/')
        ->and($files[0])->toEndWith('.jsonl.gz');

    $json = gzdecode(Storage::disk('archive')->get($files[0]));
    expect($json)->not->toBeFalse();
    $lines = array_values(array_filter(explode("\n", (string) $json)));
    expect($lines)->toHaveCount(2);

    $rows = array_map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    expect($rows[0]['id'])->toBe($first->id)
        ->and($rows[1]['id'])->toBe($second->id)
        ->and($rows[0]['action'])->toBe('machine.restart')
        ->and($rows[0]['workspace_id'])->toBe($workspace->id)
        ->and($rows[0]['meta'])->toBe(['source' => 'test']);

    $archive = AuditArchive::query()->sole();
    expect($archive->from_id)->toBe($first->id)
        ->and($archive->through_id)->toBe($second->id)
        ->and($archive->entries)->toBe(2)
        ->and($archive->disk)->toBe('archive')
        ->and($archive->bytes)->toBe(strlen(Storage::disk('archive')->get($files[0])))
        ->and($archive->sha256)->toBe(hash('sha256', (string) Storage::disk('archive')->get($files[0])))
        ->and($archive->format)->toBe('jsonl-v1');

    $this->artisan('audit:archive')->assertExitCode(0);
    expect(Storage::disk('archive')->allFiles())->toHaveCount(2)
        ->and(AuditArchive::query()->orderBy('id')->pluck('through_id')->all())->toBe([$second->id, $third->id]);
});

test('the cutoff and batch size are respected, and a dry run writes nothing', function () {
    $workspace = Workspace::factory()->create();
    archivedActivity($workspace, 'recent', 0);
    $old = archivedActivity($workspace, 'old', 2 * 24 * 60);

    config(['athelnos.audit_archive.after_days' => 1]);

    $this->artisan('audit:archive', ['--dry-run' => true])->assertExitCode(0);

    expect(Storage::disk('archive')->allFiles())->toBe([])
        ->and(AuditArchive::query()->count())->toBe(0);

    $this->artisan('audit:archive')->assertExitCode(0);

    $files = Storage::disk('archive')->allFiles();
    expect($files)->toHaveCount(1);
    $json = (string) gzdecode(Storage::disk('archive')->get($files[0]));
    expect($json)->toContain('"action":"old"')
        ->and($json)->not->toContain('"action":"recent"')
        ->and(AuditArchive::query()->sole()->through_id)->toBe($old->id);
});

test('old activity is kept by default until an archive covers it', function () {
    $workspace = Workspace::factory()->create();
    $old = archivedActivity($workspace, 'old', 400 * 24 * 60);
    $fresh = archivedActivity($workspace, 'fresh', 1);

    $this->artisan('logs:prune')->assertSuccessful();

    expect(Activity::query()->orderBy('id')->pluck('id')->all())->toBe([$old->id, $fresh->id])
        ->and(AuditArchive::query()->count())->toBe(0);
});

test('old activity covered by a completed archive is pruned', function () {
    $workspace = Workspace::factory()->create();
    $old = archivedActivity($workspace, 'old', 400 * 24 * 60);
    $fresh = archivedActivity($workspace, 'fresh', 1);

    config(['athelnos.audit_archive.after_days' => 1]);
    $this->artisan('audit:archive')->assertExitCode(0);

    expect(AuditArchive::query()->sole()->from_id)->toBe($old->id);

    $this->artisan('logs:prune')->assertSuccessful();

    expect(Activity::query()->orderBy('id')->pluck('id')->all())->toBe([$fresh->id])
        ->and(Storage::disk('archive')->allFiles())->toHaveCount(1);
});

test('activity in an incomplete archive range is left alone', function () {
    $workspace = Workspace::factory()->create();
    $first = archivedActivity($workspace, 'first', 400 * 24 * 60);
    $recent = archivedActivity($workspace, 'recent', 1);
    $second = archivedActivity($workspace, 'second', 399 * 24 * 60);

    config(['athelnos.audit_archive.after_days' => 1]);
    $this->artisan('audit:archive')->assertExitCode(0);

    $archive = AuditArchive::query()->sole();
    expect($archive->from_id)->toBe($first->id)
        ->and($archive->through_id)->toBe($second->id)
        ->and($archive->entries)->toBe(2)
        ->and($archive->through_id - $archive->from_id + 1)->toBe(3);

    $this->artisan('logs:prune')->assertSuccessful();

    expect(Activity::query()->orderBy('id')->pluck('id')->all())->toBe([$first->id, $recent->id, $second->id]);
});

test('activity in a gap between completed archives is kept', function () {
    $workspace = Workspace::factory()->create();
    $first = archivedActivity($workspace, 'first', 400 * 24 * 60);
    $gap = Activity::query()->create([
        'workspace_id' => $workspace->id,
        'action' => 'gap',
        'created_at' => now()->addDay(),
    ]);
    $last = archivedActivity($workspace, 'last', 400 * 24 * 60);

    config(['athelnos.audit_archive.after_days' => 1, 'athelnos.audit_archive.batch' => 1]);
    $this->artisan('audit:archive')->assertExitCode(0);
    $this->artisan('audit:archive')->assertExitCode(0);

    expect(AuditArchive::query()->orderBy('id')->pluck('through_id')->all())->toBe([$first->id, $last->id]);

    $gap->getConnection()->table('activities')->where('id', $gap->id)->update(['created_at' => now()->subDays(400)]);

    $this->artisan('logs:prune')->assertSuccessful();

    expect(Activity::query()->orderBy('id')->pluck('id')->all())->toBe([$gap->id]);
});

test('old activity is pruned on explicit force without an archive', function () {
    $workspace = Workspace::factory()->create();
    $old = archivedActivity($workspace, 'old', 400 * 24 * 60);
    $fresh = archivedActivity($workspace, 'fresh', 1);

    $this->artisan('logs:prune', ['--force' => true])->assertSuccessful();

    expect(Activity::query()->orderBy('id')->pluck('id')->all())->toBe([$fresh->id])
        ->and(AuditArchive::query()->count())->toBe(0);
});

test('it refuses to run without a disk', function () {
    config(['athelnos.audit_archive.disk' => null]);

    $this->artisan('audit:archive')
        ->expectsOutputToContain('No archive disk is configured')
        ->assertExitCode(1);
});
