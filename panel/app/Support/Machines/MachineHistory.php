<?php

namespace App\Support\Machines;

use App\Models\Machine;
use App\Models\MachineSample;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MachineHistory
{
    public const KEEP_DAYS = 30;

    public const MAX_POINTS = 120;

    public const DEFAULT_LIMIT = 500;

    public const MAX_LIMIT = 2000;

    public const BUCKETS = ['auto', 'minute'];

    /** @return array<string, string> */
    public static function units(): array
    {
        return [
            'cpuPercent' => 'percent',
            'cpuMaxPercent' => 'percent',
            'memoryBytes' => 'bytes',
            'diskPercent' => 'percent',
            'load1' => 'load average',
            'load5' => 'load average',
            'load15' => 'load average',
            'processes' => 'count',
            'networkBytes' => 'bytes',
            'samples' => 'count',
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{machine: array{id: int, name: string}, from: string, to: string, bucket: string, bucketSeconds: int, units: array<string, string>, count: int, limit: int|null, points: list<array<string, mixed>>}
     */
    public static function report(Machine $machine, array $input): array
    {
        $input = self::normalize($input);
        $data = Validator::make($input, [
            'from' => ['required', 'string', 'max:40'],
            'to' => ['required', 'string', 'max:40'],
            'bucket' => ['sometimes', 'nullable', 'string', Rule::in(self::BUCKETS)],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ])->validate();

        $from = self::timestamp('from', (string) $data['from']);
        $to = self::timestamp('to', (string) $data['to']);
        if ($to->lessThanOrEqualTo($from)) {
            throw ValidationException::withMessages(['to' => 'to must be after from.']);
        }

        $oldest = CarbonImmutable::now('UTC')->subDays(self::KEEP_DAYS);
        if ($from->lessThan($oldest)) {
            throw ValidationException::withMessages([
                'from' => 'History is kept for 30 days; from can’t be earlier than '.$oldest->toIso8601String().'.',
            ]);
        }

        $span = $to->getTimestamp() - $from->getTimestamp();
        if ($span > self::KEEP_DAYS * 86400) {
            throw ValidationException::withMessages(['to' => 'The range can be at most 30 days.']);
        }

        $bucket = (string) ($data['bucket'] ?? 'auto');
        $limit = $data['limit'] ?? self::DEFAULT_LIMIT;
        $limit = (int) $limit;

        if ($bucket === 'minute') {
            $bucketSeconds = 60;
            $points = self::minutePoints($machine, $from->getTimestamp(), $to->getTimestamp(), $limit);
        } else {
            $bucketSeconds = max(60, (int) ceil($span / self::MAX_POINTS / 60) * 60);
            $points = self::autoPoints($machine, $from->getTimestamp(), $to->getTimestamp(), $bucketSeconds);
        }

        return [
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'bucket' => $bucket,
            'bucketSeconds' => $bucketSeconds,
            'units' => self::units(),
            'count' => count($points),
            'limit' => $bucket === 'minute' ? $limit : null,
            'points' => $points,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function normalize(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_string($value)) {
                $value = trim($value);
                if ($value === '') {
                    continue;
                }
                if ($key === 'bucket') {
                    $value = strtolower($value);
                }
            }
            $out[$key] = $value;
        }

        return $out;
    }

    private static function timestamp(string $field, string $value): CarbonImmutable
    {
        $value = trim($value);
        $parts = [];
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/', $value, $parts) === 1;
        if ($valid) {
            $valid = checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
                && (int) $parts[4] <= 23
                && (int) $parts[5] <= 59
                && (int) $parts[6] <= 59;
        }
        $zoneToken = $parts[7] ?? '';
        if ($valid && strlen($zoneToken) === 6) {
            $valid = (int) substr($zoneToken, 1, 2) <= 23 && (int) substr($zoneToken, 4, 2) <= 59;
        }
        if (! $valid) {
            throw ValidationException::withMessages([
                $field => "{$field} must be an ISO 8601 UTC timestamp, like 2026-10-05T12:00:00Z.",
            ]);
        }

        $zone = $zoneToken === 'Z' ? '+00:00' : $zoneToken;
        $year = $parts[1] ?? '';
        $month = $parts[2] ?? '';
        $day = $parts[3] ?? '';
        $hour = $parts[4] ?? '';
        $minute = $parts[5] ?? '';
        $second = $parts[6] ?? '';
        $clean = "{$year}-{$month}-{$day}T{$hour}:{$minute}:{$second}{$zone}";
        $at = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:sP', $clean);
        if (! $at instanceof CarbonImmutable) {
            throw ValidationException::withMessages([
                $field => "{$field} must be an ISO 8601 UTC timestamp, like 2026-10-05T12:00:00Z.",
            ]);
        }

        return $at->utc();
    }

    /** @return list<array<string, mixed>> */
    private static function minutePoints(Machine $machine, int $from, int $to, int $limit): array
    {
        $rows = MachineSample::query()
            ->where('machine_id', $machine->id)
            ->where('ts', '>=', $from)
            ->where('ts', '<=', $to)
            ->orderBy('ts')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        if ($rows->count() > $limit) {
            throw ValidationException::withMessages([
                'limit' => "This range has more than {$limit} samples in minute buckets. Narrow the range, raise limit up to ".self::MAX_LIMIT.', or use bucket=auto.',
            ]);
        }

        $points = [];
        foreach ($rows as $row) {
            $points[] = self::rowPoint($row);
        }

        return $points;
    }

    /** @return list<array<string, mixed>> */
    private static function autoPoints(Machine $machine, int $from, int $to, int $bucketSeconds): array
    {
        $first = intdiv($from, $bucketSeconds) * $bucketSeconds + $bucketSeconds;
        if ($first > $to) {
            return [];
        }

        $rows = MachineSample::query()
            ->where('machine_id', $machine->id)
            ->where('ts', '>=', $first)
            ->where('ts', '<=', $to)
            ->selectRaw('ts - (ts % ?) as bucket', [$bucketSeconds])
            ->selectRaw('avg(cpu) as cpu, max(cpu_max) as cpu_max, avg(mem_used) as mem_used, max(mem_max) as mem_max, max(disk_percent) as disk_percent')
            ->selectRaw('avg(load_1) as load_1, avg(load_5) as load_5, avg(load_15) as load_15')
            ->selectRaw('avg(processes) as processes, sum(net_rx) as net_rx, sum(net_tx) as net_tx, sum(samples) as samples')
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn (MachineSample $row) => (int) $row->getAttribute('bucket'));

        $points = [];
        for ($ts = $first; $ts <= $to; $ts += $bucketSeconds) {
            $row = $rows->get($ts);
            $points[] = $row instanceof MachineSample ? self::aggregatePoint($ts, $row) : self::gapPoint($ts);
        }

        return $points;
    }

    /** @return array<string, mixed> */
    private static function rowPoint(MachineSample $row): array
    {
        $ts = (int) $row->ts;

        return [
            'at' => self::at($ts),
            'ts' => $ts,
            'cpuPercent' => self::number($row->cpu),
            'cpuMaxPercent' => self::number($row->cpu_max),
            'memoryBytes' => [
                'used' => self::integer($row->mem_used),
                'max' => self::integer($row->mem_max),
            ],
            'diskPercent' => self::integer($row->disk_percent),
            'load1' => self::number($row->load_1),
            'load5' => self::number($row->load_5),
            'load15' => self::number($row->load_15),
            'processes' => self::integer($row->processes),
            'networkBytes' => [
                'rx' => self::integer($row->net_rx),
                'tx' => self::integer($row->net_tx),
            ],
            'samples' => max(0, (int) $row->samples),
        ];
    }

    /** @return array<string, mixed> */
    private static function aggregatePoint(int $ts, MachineSample $row): array
    {
        return [
            'at' => self::at($ts),
            'ts' => $ts,
            'cpuPercent' => self::number($row->getAttribute('cpu')),
            'cpuMaxPercent' => self::number($row->getAttribute('cpu_max')),
            'memoryBytes' => [
                'used' => self::integer($row->getAttribute('mem_used')),
                'max' => self::integer($row->getAttribute('mem_max')),
            ],
            'diskPercent' => self::integer($row->getAttribute('disk_percent')),
            'load1' => self::number($row->getAttribute('load_1')),
            'load5' => self::number($row->getAttribute('load_5')),
            'load15' => self::number($row->getAttribute('load_15')),
            'processes' => self::integer($row->getAttribute('processes')),
            'networkBytes' => [
                'rx' => self::integer($row->getAttribute('net_rx')),
                'tx' => self::integer($row->getAttribute('net_tx')),
            ],
            'samples' => max(0, (int) $row->getAttribute('samples')),
        ];
    }

    /** @return array<string, mixed> */
    private static function gapPoint(int $ts): array
    {
        return [
            'at' => self::at($ts),
            'ts' => $ts,
            'cpuPercent' => null,
            'cpuMaxPercent' => null,
            'memoryBytes' => ['used' => null, 'max' => null],
            'diskPercent' => null,
            'load1' => null,
            'load5' => null,
            'load15' => null,
            'processes' => null,
            'networkBytes' => ['rx' => null, 'tx' => null],
            'samples' => 0,
        ];
    }

    private static function at(int $ts): string
    {
        return CarbonImmutable::createFromTimestampUTC($ts)->toIso8601String();
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    private static function integer(mixed $value, bool $round = false): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return $round ? (int) round((float) $value) : (int) $value;
    }
}
