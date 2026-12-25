<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Export\CsvCell;
use App\Support\Machines\MachineHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MachineHistoryController extends Controller
{
    private const HEADERS = [
        'machine',
        'at (UTC ISO-8601)',
        'ts (Unix seconds)',
        'cpuPercent (avg percent)',
        'cpuMaxPercent (max percent)',
        'memoryBytes.used (avg bytes)',
        'memoryBytes.max (max bytes)',
        'diskPercent (max percent)',
        'load1 (avg load)',
        'load5 (avg load)',
        'load15 (avg load)',
        'processes (count)',
        'networkBytes.rx (bytes)',
        'networkBytes.tx (bytes)',
        'samples (count)',
    ];

    public function show(Request $request, Workspace $workspace, Machine $machine): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);

        try {
            return response()->json(['data' => MachineHistory::report($machine, $request->query())]);
        } catch (ValidationException $e) {
            return self::invalid($e);
        }
    }

    public function export(Request $request, Workspace $workspace, Machine $machine): StreamedResponse|JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);

        try {
            $report = MachineHistory::report($machine, $request->query());
        } catch (ValidationException $e) {
            return self::invalid($e);
        }

        /** @var list<array<string, mixed>> $points */
        $points = $report['points'];
        $file = 'machine-history-'.$machine->id.'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($machine, $points): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                throw new RuntimeException('Couldn’t open the output stream for the export.');
            }

            fputcsv($out, array_map(CsvCell::cell(...), self::HEADERS), escape: '');

            foreach ($points as $point) {
                fputcsv($out, array_map(CsvCell::cell(...), self::row($machine, $point)), escape: '');
            }

            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private static function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
    }

    /**
     * @param  array<string, mixed>  $point
     * @return list<mixed>
     */
    private static function row(Machine $machine, array $point): array
    {
        $memory = is_array($point['memoryBytes'] ?? null) ? $point['memoryBytes'] : [];
        $network = is_array($point['networkBytes'] ?? null) ? $point['networkBytes'] : [];

        return [
            $machine->name,
            $point['at'] ?? null,
            $point['ts'] ?? null,
            $point['cpuPercent'] ?? null,
            $point['cpuMaxPercent'] ?? null,
            $memory['used'] ?? null,
            $memory['max'] ?? null,
            $point['diskPercent'] ?? null,
            $point['load1'] ?? null,
            $point['load5'] ?? null,
            $point['load15'] ?? null,
            $point['processes'] ?? null,
            $network['rx'] ?? null,
            $network['tx'] ?? null,
            $point['samples'] ?? null,
        ];
    }
}
