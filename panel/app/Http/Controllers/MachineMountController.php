<?php

namespace App\Http\Controllers;

use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Machines\MountHealth;
use Illuminate\Http\JsonResponse;

class MachineMountController extends Controller
{
    public function show(Workspace $workspace, Machine $machine): JsonResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);

        return response()->json(MountHealth::of($machine))
            ->header('Cache-Control', 'no-store');
    }
}
