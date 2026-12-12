<?php

namespace App\Console\Commands;

use App\Models\AuditArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use JsonException;
use Throwable;

class VerifyAuditArchive extends Command
{
    protected $signature = 'audit:verify-archive
        {--disk= : Only verify rows for this filesystem disk}
        {--id=* : Only verify these audit_archives ids}
        {--limit= : Verify at most this many rows}
        {--json : Emit one machine-readable JSON object}';

    protected $description = 'Verify stored audit archive objects match their recorded metadata';

    public function handle(): int
    {
        $json = (bool) $this->option('json');
        $disk = $this->option('disk');
        $ids = $this->ids();
        $limit = $this->limit();

        $query = AuditArchive::query()->orderBy('id');

        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }

        if (is_string($disk) && trim($disk) !== '') {
            $query->where('disk', $disk);
        }

        if ($limit !== null) {
            $query->limit($limit);
        }

        $archives = $query->get();

        if ($archives->isEmpty()) {
            if ($json) {
                $this->line($this->jsonOutput(true, 0, 0, 0, []));
            } elseif ($ids !== []) {
                $this->info('No audit archives matched.');
            } else {
                $this->info('No audit archives to verify.');
            }

            return self::SUCCESS;
        }

        $results = [];
        $passed = 0;
        $failed = 0;

        foreach ($archives as $archive) {
            $errors = $this->verify($archive);
            $ok = $errors === [];

            if ($ok) {
                $passed++;
            } else {
                $failed++;
            }

            $result = [
                'id' => $archive->id,
                'path' => $archive->path,
                'ok' => $ok,
                'errors' => $errors,
            ];
            $results[] = $result;

            if (! $json) {
                $this->line($this->formatLine($archive, $result));
            }
        }

        $checked = count($results);
        $ok = $failed === 0;

        if ($json) {
            $this->line($this->jsonOutput($ok, $checked, $passed, $failed, $results));
        } else {
            $this->info("Verified {$checked} archive(s): {$passed} passed, {$failed} failed.");
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<int>
     */
    private function ids(): array
    {
        $ids = [];

        foreach ((array) $this->option('id') as $id) {
            if (is_int($id) || (is_string($id) && preg_match('/^\d+$/', $id) === 1)) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function limit(): ?int
    {
        $limit = $this->option('limit');

        if ($limit === null || $limit === '') {
            return null;
        }

        if (is_int($limit) || (is_string($limit) && preg_match('/^-?\d+$/', $limit) === 1)) {
            $limit = (int) $limit;

            return $limit >= 1 ? $limit : null;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function verify(AuditArchive $archive): array
    {
        $errors = [];

        try {
            $disk = Storage::disk($archive->disk);
        } catch (Throwable $e) {
            return ["Could not resolve disk [{$archive->disk}]: {$e->getMessage()}"];
        }

        try {
            $exists = $disk->exists($archive->path);
        } catch (Throwable $e) {
            $errors[] = "Could not check {$archive->path}: {$e->getMessage()}";

            return $errors;
        }

        if (! $exists) {
            $errors[] = "Missing object {$archive->path}";

            return $errors;
        }

        try {
            $payload = $disk->get($archive->path);
        } catch (Throwable $e) {
            $errors[] = "Could not read {$archive->path}: {$e->getMessage()}";

            return $errors;
        }

        if (! is_string($payload)) {
            $errors[] = "Could not read {$archive->path}: payload was not a string";

            return $errors;
        }

        $bytes = strlen($payload);
        if ($bytes !== $archive->bytes) {
            $errors[] = "size {$bytes} does not match {$archive->bytes}";
        }

        if ($archive->sha256 !== null) {
            $sha256 = hash('sha256', $payload);
            if (! hash_equals($archive->sha256, $sha256)) {
                $errors[] = 'sha256 does not match';
            }
        }

        if ($archive->format !== 'jsonl-v1') {
            $errors[] = "unsupported format [{$archive->format}]";
        }

        $decoded = $payload;
        if (str_ends_with($archive->path, '.gz')) {
            $decoded = @gzdecode($payload);
            if ($decoded === false) {
                $errors[] = 'could not decompress gzip payload';

                return $errors;
            }
        }

        $lines = $this->lines($decoded);

        if (count($lines) !== $archive->entries) {
            $errors[] = 'entry count '.count($lines)." does not match {$archive->entries}";
        }

        $firstId = null;
        $lastId = null;

        foreach ($lines as $index => $line) {
            $rowNumber = $index + 1;

            try {
                $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $errors[] = "line {$rowNumber} is not valid JSON: {$e->getMessage()}";

                continue;
            }

            if (! is_array($entry)) {
                $errors[] = "line {$rowNumber} is not a JSON object";

                continue;
            }

            if (! array_key_exists('id', $entry) || ! is_int($entry['id'])) {
                $errors[] = "line {$rowNumber} does not have an integer id";

                continue;
            }

            $id = $entry['id'];

            if ($firstId === null) {
                $firstId = $id;
            }

            if ($lastId !== null && $id <= $lastId) {
                $errors[] = "line {$rowNumber} id {$id} is not greater than {$lastId}";
            }

            if ($id < $archive->from_id || $id > $archive->through_id) {
                $errors[] = "line {$rowNumber} id {$id} is outside {$archive->from_id}-{$archive->through_id}";
            }

            $lastId = $id;
        }

        if ($firstId !== null && $firstId !== $archive->from_id) {
            $errors[] = "first id {$firstId} does not match {$archive->from_id}";
        }

        if ($lastId !== null && $lastId !== $archive->through_id) {
            $errors[] = "last id {$lastId} does not match {$archive->through_id}";
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function lines(string $payload): array
    {
        if ($payload === '') {
            return [];
        }

        $lines = preg_split("/\n/", $payload);
        if ($lines === false) {
            return [];
        }

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /**
     * @param  array{id:int,path:string,ok:bool,errors:list<string>}  $result
     */
    private function formatLine(AuditArchive $archive, array $result): string
    {
        $prefix = $result['ok'] ? 'OK' : 'FAIL';
        $line = "{$prefix} #{$archive->id} {$archive->path}";

        if ($result['ok']) {
            $line .= " ({$archive->entries} entries, {$archive->bytes} bytes)";

            return $line;
        }

        return $line.': '.implode('; ', $result['errors']);
    }

    /**
     * @param  list<array{id:int,path:string,ok:bool,errors:list<string>}>  $archives
     */
    private function jsonOutput(bool $ok, int $checked, int $passed, int $failed, array $archives): string
    {
        return (string) json_encode([
            'ok' => $ok,
            'checked' => $checked,
            'passed' => $passed,
            'failed' => $failed,
            'archives' => $archives,
        ], JSON_UNESCAPED_SLASHES);
    }
}
