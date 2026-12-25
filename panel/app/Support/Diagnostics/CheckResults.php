<?php

namespace App\Support\Diagnostics;

use App\Models\DiagnosticCheckResult;
use App\Models\Machine;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Typed ingestion and passive reads for external check results.
 *
 * Ingested rows are observation evidence only. Nothing in this class creates
 * a daemon job, calls the gateway, executes a command, opens a socket or
 * enables a lifecycle action. Reads are always scoped to the given workspace.
 */
final class CheckResults
{
    /** @var list<string> */
    public const array STATUSES = ['pass', 'warn', 'fail', 'unknown'];

    /** @var list<string> */
    public const array TYPES = ['http', 'tcp', 'dns', 'heartbeat', 'process', 'backup', 'security', 'custom'];

    public const int MAX_DETAILS = 20;

    public const int MAX_DETAIL_KEY = 64;

    public const int MAX_DETAIL_VALUE = 500;

    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 200;

    public const int MAX_OFFSET = 10000;

    private const array INGEST_FIELDS = [
        'source', 'external_id', 'check_key', 'check_name', 'check_type', 'status',
        'service', 'summary', 'details', 'observed_at', 'machine_id',
    ];

    private const array LIST_FIELDS = [
        'machine_id', 'source', 'check_key', 'check_type', 'status', 'service',
        'from', 'to', 'limit', 'offset',
    ];

    /** @param  array<string, mixed>  $input */
    public static function ingest(Workspace $workspace, array $input, ?Machine $machine = null): DiagnosticCheckResult
    {
        self::rejectUnexpected($input, self::INGEST_FIELDS);

        $validator = Validator::make($input, [
            'source' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9_.-]*$/'],
            'external_id' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/'],
            'check_key' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9_.:-]*$/'],
            'check_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'check_type' => ['sometimes', 'nullable', 'string', Rule::in(self::TYPES)],
            'status' => ['required', 'string', Rule::in(self::STATUSES)],
            'service' => ['sometimes', 'nullable', 'string', 'max:300'],
            'summary' => ['sometimes', 'nullable', 'string', 'max:500'],
            'details' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_DETAILS],
            'observed_at' => ['required', 'string', 'max:40'],
            'machine_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ], [
            'source.required' => 'Say where this check result came from (source), like uptime or monitoring.',
            'source.regex' => 'source must start with a lowercase letter or digit and use only lowercase letters, digits, dots, underscores or dashes.',
            'check_key.required' => 'Say which check this result is for (check_key).',
            'check_key.regex' => 'check_key must start with a lowercase letter or digit and use only lowercase letters, digits, colons, dots, underscores or dashes.',
            'status.required' => 'Say the check result status: pass, warn, fail or unknown.',
            'status.in' => 'status must be one of: pass, warn, fail, unknown.',
            'check_type.in' => 'check_type must be one of: '.implode(', ', self::TYPES).'.',
            'summary.max' => 'summary may be at most 500 characters.',
            'details.max' => 'details may have at most '.self::MAX_DETAILS.' entries.',
            'observed_at.required' => 'Say when the check observed this result (observed_at, ISO 8601).',
            'machine_id.integer' => 'machine_id must be a machine id in this workspace.',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> $data */
        $data = $validator->validated();

        $machineId = isset($data['machine_id']) ? (int) $data['machine_id'] : null;
        if ($machine !== null && $machineId !== null && $machine->id !== $machineId) {
            throw ValidationException::withMessages(['machine' => 'Send one machine, not two different ones.']);
        }
        if ($machine === null && $machineId !== null) {
            $machine = Machine::query()->where('workspace_id', $workspace->id)->find($machineId);
            if ($machine === null) {
                throw ValidationException::withMessages(['machine' => "No machine #{$machineId} exists in {$workspace->name}."]);
            }
        }
        if ($machine !== null && $machine->workspace_id !== $workspace->id) {
            throw ValidationException::withMessages(['machine' => 'That machine is not in this workspace.']);
        }

        $observedAt = self::timestamp((string) $data['observed_at'], 'observed_at');
        $details = self::details($data['details'] ?? null);

        $result = new DiagnosticCheckResult;
        $result->forceFill([
            'workspace_id' => $workspace->id,
            'machine_id' => $machine?->id,
            'source' => (string) $data['source'],
            'external_id' => self::nullableText($data['external_id'] ?? null),
            'check_key' => (string) $data['check_key'],
            'check_name' => self::nullableText($data['check_name'] ?? null),
            'check_type' => self::nullableText($data['check_type'] ?? null) ?? 'custom',
            'status' => (string) $data['status'],
            'service' => self::nullableText($data['service'] ?? null),
            'summary' => self::nullableText($data['summary'] ?? null),
            'details' => $details === [] ? null : $details,
            'observed_at' => $observedAt,
            'received_at' => now(),
        ])->save();

        return $result->load('machine:id,name');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function listing(Workspace $workspace, array $input = []): array
    {
        self::rejectUnexpected($input, self::LIST_FIELDS);

        $validator = Validator::make($input, [
            'machine_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'source' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9_.-]*$/'],
            'check_key' => ['sometimes', 'nullable', 'string', 'max:120'],
            'check_type' => ['sometimes', 'nullable', 'string', Rule::in(self::TYPES)],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(self::STATUSES)],
            'service' => ['sometimes', 'nullable', 'string', 'max:300'],
            'from' => ['sometimes', 'nullable', 'string', 'max:40'],
            'to' => ['sometimes', 'nullable', 'string', 'max:40'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            'offset' => ['sometimes', 'integer', 'min:0', 'max:'.self::MAX_OFFSET],
        ], [
            'source.regex' => 'source must start with a lowercase letter or digit and use only lowercase letters, digits, dots, underscores or dashes.',
            'status.in' => 'status must be one of: pass, warn, fail, unknown.',
            'check_type.in' => 'check_type must be one of: '.implode(', ', self::TYPES).'.',
            'limit.max' => 'limit may be at most '.self::MAX_LIMIT.'.',
            'offset.max' => 'offset may be at most '.self::MAX_OFFSET.'.',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /** @var array<string, mixed> $data */
        $data = $validator->validated();
        $machineId = isset($data['machine_id']) ? (int) $data['machine_id'] : null;
        if ($machineId !== null && ! Machine::query()->where('workspace_id', $workspace->id)->whereKey($machineId)->exists()) {
            throw ValidationException::withMessages(['machine' => "No machine #{$machineId} exists in {$workspace->name}."]);
        }

        $from = filled($data['from'] ?? null) ? self::timestamp((string) $data['from'], 'from') : null;
        $to = filled($data['to'] ?? null) ? self::timestamp((string) $data['to'], 'to') : null;
        if ($from !== null && $to !== null && $from->gt($to)) {
            throw ValidationException::withMessages(['from' => 'from must be before or equal to to.']);
        }
        if ($from !== null && $to !== null && $from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['to' => 'from and to may span at most 366 days.']);
        }

        $limit = (int) ($data['limit'] ?? self::DEFAULT_LIMIT);
        $offset = (int) ($data['offset'] ?? 0);

        $query = DiagnosticCheckResult::query()
            ->where('workspace_id', $workspace->id)
            ->with('machine:id,name')
            ->when($machineId !== null, fn ($q) => $q->where('machine_id', $machineId))
            ->when(filled($data['source'] ?? null), fn ($q) => $q->where('source', (string) $data['source']))
            ->when(filled($data['check_key'] ?? null), fn ($q) => $q->where('check_key', (string) $data['check_key']))
            ->when(filled($data['check_type'] ?? null), fn ($q) => $q->where('check_type', (string) $data['check_type']))
            ->when(filled($data['status'] ?? null), fn ($q) => $q->where('status', (string) $data['status']))
            ->when(filled($data['service'] ?? null), fn ($q) => $q->where('service', (string) $data['service']))
            ->when($from !== null, fn ($q) => $q->where('observed_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('observed_at', '<=', $to));

        $total = (clone $query)->count();
        $rows = $query
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        return [
            'as_of' => now()->toIso8601String(),
            'total' => $total,
            'count' => $rows->count(),
            'offset' => $offset,
            'limit' => $limit,
            'more' => $offset + $rows->count() < $total,
            'readOnly' => true,
            'results' => $rows->map(fn (DiagnosticCheckResult $result) => self::present($result))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function present(DiagnosticCheckResult $result): array
    {
        $machine = $result->relationLoaded('machine') ? $result->machine : null;
        $received = $result->received_at;
        $observed = $result->observed_at;

        return [
            'id' => $result->id,
            'source' => $result->source,
            'externalId' => $result->external_id,
            'checkKey' => $result->check_key,
            'checkName' => $result->check_name,
            'checkType' => $result->check_type,
            'status' => $result->status,
            'service' => $result->service,
            'summary' => $result->summary,
            'details' => $result->details ?? [],
            'readOnly' => true,
            'machine' => $result->machine_id === null ? null : [
                'id' => $result->machine_id,
                'name' => $machine?->name,
            ],
            'observedAt' => $observed->toIso8601String(),
            'receivedAt' => $received->toIso8601String(),
            'ageSeconds' => max(0, now()->getTimestamp() - $observed->getTimestamp()),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     */
    private static function rejectUnexpected(array $input, array $allowed): void
    {
        $extra = array_values(array_diff(array_map('strval', array_keys($input)), $allowed));
        if ($extra !== []) {
            $field = mb_substr((string) $extra[0], 0, 60);

            throw ValidationException::withMessages([
                'arguments' => "Unexpected field “{$field}”. Check results accept only typed, read-only observation fields: ".implode(', ', $allowed).'.',
            ]);
        }
    }

    private static function timestamp(string $raw, string $field): CarbonImmutable
    {
        $raw = trim($raw);
        if ($raw === '' || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/', $raw) !== 1) {
            throw ValidationException::withMessages([
                $field => "{$field} must be an ISO 8601 timestamp with a time and timezone, like 2026-12-25T10:00:00Z.",
            ]);
        }

        try {
            $at = CarbonImmutable::parse($raw)->utc();
        } catch (Throwable) {
            throw ValidationException::withMessages([
                $field => "{$field} must be a valid ISO 8601 timestamp, like 2026-12-25T10:00:00Z.",
            ]);
        }

        if ($at->greaterThan(now()->addMinutes(5))) {
            throw ValidationException::withMessages([
                $field => "{$field} can’t be more than 5 minutes in the future.",
            ]);
        }

        return $at;
    }

    /** @return array<string, string>|null */
    private static function details(mixed $raw): ?array
    {
        if ($raw === null || $raw === []) {
            return null;
        }
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['details' => 'details must be a list of key and value text entries, or a small string map.']);
        }

        $entries = [];
        if (array_is_list($raw)) {
            foreach ($raw as $index => $entry) {
                $extra = is_array($entry)
                    ? array_values(array_diff(array_map('strval', array_keys($entry)), ['key', 'value']))
                    : [];
                if (! is_array($entry) || ! array_key_exists('key', $entry) || ! array_key_exists('value', $entry)
                    || ! is_string($entry['key']) || ! is_string($entry['value']) || $extra !== []) {
                    throw ValidationException::withMessages([
                        'details' => 'details entry '.((int) $index + 1).' needs only a text key and a text value, like {"key":"latency_ms","value":"42"}.',
                    ]);
                }
                $entries[] = [$entry['key'], $entry['value']];
            }
        } else {
            foreach ($raw as $key => $value) {
                if (! is_string($key) || ! is_string($value)) {
                    throw ValidationException::withMessages([
                        'details' => 'details keys and values must be text.',
                    ]);
                }
                $entries[] = [$key, $value];
            }
        }

        if (count($entries) > self::MAX_DETAILS) {
            throw ValidationException::withMessages(['details' => 'details may have at most '.self::MAX_DETAILS.' entries.']);
        }

        $clean = [];
        foreach ($entries as [$key, $value]) {
            $key = trim($key);
            if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,'.(self::MAX_DETAIL_KEY - 1).'}$/', $key) !== 1) {
                throw ValidationException::withMessages([
                    'details' => 'details keys must start with a lowercase letter or digit and use only lowercase letters, digits, dots, underscores or dashes (max '.self::MAX_DETAIL_KEY.' characters).',
                ]);
            }
            if (mb_strlen($value) > self::MAX_DETAIL_VALUE) {
                throw ValidationException::withMessages([
                    'details' => 'details values may be at most '.self::MAX_DETAIL_VALUE.' characters.',
                ]);
            }
            if (array_key_exists($key, $clean)) {
                throw ValidationException::withMessages(['details' => "details key “{$key}” is repeated."]);
            }
            $clean[$key] = $value;
        }

        return $clean;
    }

    private static function nullableText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
