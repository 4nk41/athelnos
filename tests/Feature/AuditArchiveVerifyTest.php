<?php

use App\Models\Activity;
use App\Models\AuditArchive;
use App\Models\Workspace;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('archive');
    config([
        'athelnos.audit_archive.disk' => 'archive',
        'athelnos.audit_archive.prefix' => 'audit',
        'athelnos.audit_archive.after_days' => 0,
        'athelnos.audit_archive.batch' => 10,
    ]);
});

function archivedActivityForVerify(Workspace $workspace, string $action, int $minutesAgo = 5): Activity
{
    return Activity::query()->create([
        'workspace_id' => $workspace->id,
        'action' => $action,
        'subject' => 'example',
        'meta' => ['source' => 'test'],
        'created_at' => now()->subMinutes($minutesAgo),
    ]);
}

/**
 * @param  list<Activity>  $entries
 */
function auditArchivePayload(array $entries): string
{
    $json = collect($entries)->map(fn (Activity $entry) => json_encode([
        'id' => $entry->id,
        'workspace_id' => $entry->workspace_id,
        'user_id' => $entry->user_id,
        'impersonation_session_id' => $entry->impersonation_session_id,
        'actor_name' => $entry->actor_name,
        'actor_email' => $entry->actor_email,
        'machine_id' => $entry->machine_id,
        'action' => $entry->action,
        'subject' => $entry->subject,
        'meta' => $entry->meta,
        'source' => $entry->source,
        'ip' => $entry->ip,
        'user_agent' => $entry->user_agent,
        'request_id' => $entry->request_id,
        'created_at' => $entry->created_at->toIso8601String(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->implode("\n")."\n";

    $payload = gzencode($json, 9);
    if ($payload === false) {
        throw new RuntimeException('Could not compress test payload.');
    }

    return $payload;
}

/**
 * @param  list<Activity>  $entries
 */
function createAuditArchiveRecord(array $entries, array $overrides = [], ?string $payload = null): AuditArchive
{
    $payload ??= auditArchivePayload($entries);
    $path = $overrides['path'] ?? 'audit/2026/12/31/audit-'.($entries[0]->id ?? 1).'-'.($entries[array_key_last($entries)]->id ?? 1).'.jsonl.gz';
    $disk = $overrides['disk'] ?? 'archive';

    Storage::disk($disk)->put($path, $payload, ['visibility' => 'private']);

    return AuditArchive::query()->create(array_merge([
        'from_id' => $entries[0]->id,
        'through_id' => $entries[array_key_last($entries)]->id,
        'disk' => $disk,
        'path' => $path,
        'sha256' => hash('sha256', $payload),
        'format' => 'jsonl-v1',
        'entries' => count($entries),
        'bytes' => strlen($payload),
    ], $overrides));
}

test('a fresh archive verifies successfully in normal and json modes', function () {
    $workspace = Workspace::factory()->create();
    $first = archivedActivityForVerify($workspace, 'machine.restart');
    $second = archivedActivityForVerify($workspace, 'machine.reboot', 4);

    $this->artisan('audit:archive')->assertExitCode(0);

    $archive = AuditArchive::query()->sole();

    $this->artisan('audit:verify-archive')
        ->expectsOutputToContain("OK #{$archive->id} {$archive->path} (2 entries, {$archive->bytes} bytes)")
        ->expectsOutputToContain('Verified 1 archive(s): 1 passed, 0 failed.')
        ->assertExitCode(0);

    $exitCode = Artisan::call('audit:verify-archive', ['--json' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($output)->toBe([
            'ok' => true,
            'checked' => 1,
            'passed' => 1,
            'failed' => 0,
            'archives' => [[
                'id' => $archive->id,
                'path' => $archive->path,
                'ok' => true,
                'errors' => [],
            ]],
        ]);

    expect($first->id)->toBeLessThan($second->id);
});

test('a missing object fails and names the path', function () {
    $workspace = Workspace::factory()->create();
    $entry = archivedActivityForVerify($workspace, 'machine.restart');
    $archive = createAuditArchiveRecord([$entry]);
    Storage::disk('archive')->delete($archive->path);

    $this->artisan('audit:verify-archive')
        ->expectsOutputToContain("FAIL #{$archive->id} {$archive->path}: Missing object {$archive->path}")
        ->expectsOutputToContain('Verified 1 archive(s): 0 passed, 1 failed.')
        ->assertExitCode(1);
});

test('a tampered object fails on byte size and sha256', function () {
    $workspace = Workspace::factory()->create();
    $entry = archivedActivityForVerify($workspace, 'machine.restart');
    $archive = createAuditArchiveRecord([$entry]);

    Storage::disk('archive')->put($archive->path, 'tampered', ['visibility' => 'private']);

    $exitCode = Artisan::call('audit:verify-archive', ['--json' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(1);

    expect($output['archives'][0]['errors'])
        ->toContain('size 8 does not match '.$archive->bytes)
        ->toContain('sha256 does not match')
        ->toContain('could not decompress gzip payload');
});

test('a valid gzip whose decoded line count does not match entries fails', function () {
    $workspace = Workspace::factory()->create();
    $first = archivedActivityForVerify($workspace, 'machine.restart');
    $second = archivedActivityForVerify($workspace, 'machine.reboot', 4);
    $payload = auditArchivePayload([$first]);

    $archive = createAuditArchiveRecord([$first, $second], [
        'path' => 'audit/2026/12/31/audit-count.jsonl.gz',
        'entries' => 2,
        'bytes' => strlen($payload),
        'sha256' => hash('sha256', $payload),
        'through_id' => $second->id,
    ], $payload);

    $exitCode = Artisan::call('audit:verify-archive', ['--id' => [$archive->id], '--json' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(1);

    expect($output['archives'][0]['errors'])
        ->toContain('entry count 1 does not match 2')
        ->toContain('last id '.$first->id.' does not match '.$second->id);
});

test('a corrupt gzip payload fails with a compression error', function () {
    $workspace = Workspace::factory()->create();
    $entry = archivedActivityForVerify($workspace, 'machine.restart');
    $payload = 'not-gzip';

    $archive = createAuditArchiveRecord([$entry], [
        'path' => 'audit/2026/12/31/audit-corrupt.jsonl.gz',
        'bytes' => strlen($payload),
        'sha256' => hash('sha256', $payload),
    ], $payload);

    $this->artisan('audit:verify-archive', ['--id' => [$archive->id]])
        ->expectsOutputToContain("FAIL #{$archive->id} {$archive->path}: could not decompress gzip payload")
        ->assertExitCode(1);
});

test('a legacy row with a null sha256 still verifies when content and size are valid', function () {
    $workspace = Workspace::factory()->create();
    $entry = archivedActivityForVerify($workspace, 'machine.restart');
    $archive = createAuditArchiveRecord([$entry], [
        'path' => 'audit/2026/12/31/audit-legacy.jsonl.gz',
        'sha256' => null,
    ]);

    $this->artisan('audit:verify-archive', ['--json' => true])
        ->expectsOutputToContain('"ok":true')
        ->assertExitCode(0);

    expect($archive->fresh()->sha256)->toBeNull();
});

test('disk and id filters select only intended rows and missing ids are not errors', function () {
    $workspace = Workspace::factory()->create();
    $first = archivedActivityForVerify($workspace, 'machine.restart');
    $second = archivedActivityForVerify($workspace, 'machine.reboot', 4);
    $third = archivedActivityForVerify($workspace, 'backup.run', 3);

    Storage::fake('other');

    $archive = createAuditArchiveRecord([$first], ['path' => 'audit/2026/12/31/a.jsonl.gz']);
    $otherDisk = createAuditArchiveRecord([$second], ['disk' => 'other', 'path' => 'audit/2026/12/31/b.jsonl.gz']);
    $thirdArchive = createAuditArchiveRecord([$third], ['path' => 'audit/2026/12/31/c.jsonl.gz']);

    $exitCode = Artisan::call('audit:verify-archive', ['--disk' => 'other', '--json' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($output['checked'])->toBe(1)
        ->and($output['archives'])->toHaveCount(1)
        ->and($output['archives'][0]['id'])->toBe($otherDisk->id)
        ->and($output['archives'][0]['path'])->toBe($otherDisk->path)
        ->and($output['archives'][0]['id'])->not->toBe($archive->id);

    $exitCode = Artisan::call('audit:verify-archive', ['--id' => [$archive->id, 999999], '--json' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($output['checked'])->toBe(1)
        ->and($output['archives'])->toHaveCount(1)
        ->and($output['archives'][0]['id'])->toBe($archive->id)
        ->and($output['archives'][0]['path'])->toBe($archive->path)
        ->and($output['archives'][0]['id'])->not->toBe($thirdArchive->id);

    $exitCode = Artisan::call('audit:verify-archive', ['--id' => [999999]]);

    expect($exitCode)->toBe(0)
        ->and(trim(Artisan::output()))->toBe('No audit archives matched.');

    $exitCode = Artisan::call('audit:verify-archive', ['--id' => [999999], '--json' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($output)->toBe([
            'ok' => true,
            'checked' => 0,
            'passed' => 0,
            'failed' => 0,
            'archives' => [],
        ]);
});

test('limit verifies at most the requested number of rows', function () {
    $workspace = Workspace::factory()->create();
    $first = archivedActivityForVerify($workspace, 'machine.restart');
    $second = archivedActivityForVerify($workspace, 'machine.reboot', 4);

    $firstArchive = createAuditArchiveRecord([$first], ['path' => 'audit/2026/12/31/limit-a.jsonl.gz']);
    createAuditArchiveRecord([$second], ['path' => 'audit/2026/12/31/limit-b.jsonl.gz']);

    $exitCode = Artisan::call('audit:verify-archive', ['--limit' => 1, '--json' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($output['checked'])->toBe(1)
        ->and($output['archives'][0]['id'])->toBe($firstArchive->id)
        ->and($output['archives'][0]['path'])->toBe($firstArchive->path);
});

test('an unsupported format fails', function () {
    $workspace = Workspace::factory()->create();
    $entry = archivedActivityForVerify($workspace, 'machine.restart');
    $archive = createAuditArchiveRecord([$entry], [
        'path' => 'audit/2026/12/31/format.jsonl.gz',
        'format' => 'csv-v1',
    ]);

    $this->artisan('audit:verify-archive', ['--id' => [$archive->id], '--json' => true])
        ->expectsOutputToContain('unsupported format [csv-v1]')
        ->assertExitCode(1);
});
