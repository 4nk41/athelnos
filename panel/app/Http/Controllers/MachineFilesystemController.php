<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Machines\FilesystemCapacity;
use Illuminate\Http\JsonResponse;

class MachineFilesystemController extends Controller
{
    public function show(Workspace $workspace, Machine $machine): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);

        return response()->json(FilesystemCapacity::of($machine))
            ->header('Cache-Control', 'no-store');
    }
}
