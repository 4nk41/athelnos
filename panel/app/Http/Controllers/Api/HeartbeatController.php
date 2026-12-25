<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit\NotAudited;
use App\Support\Monitors\Heartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class HeartbeatController extends Controller
{
    #[NotAudited('Public authenticated heartbeat beacon; the receipt is recorded on the monitor')]
    public function __invoke(Request $request): JsonResponse
    {
        $monitor = Heartbeat::authenticate($request->bearerToken());
        if ($monitor === null) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $body = (string) $request->getContent();
        if (strlen($body) > Heartbeat::MAX_PAYLOAD_BYTES) {
            return response()->json(['error' => 'invalid_payload'], 422);
        }

        $validator = Validator::make($request->all(), [
            'status' => ['nullable', 'string', 'in:pass,fail'],
            'result' => ['nullable', 'string', 'in:pass,fail'],
            'ok' => ['nullable', 'boolean'],
            'source' => ['nullable', 'string', 'max:'.Heartbeat::MAX_SOURCE],
            'reporter' => ['nullable', 'string', 'max:'.Heartbeat::MAX_SOURCE],
            'message' => ['nullable', 'string', 'max:'.Heartbeat::MAX_MESSAGE],
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'invalid_payload'], 422);
        }

        $data = $validator->validated();
        $result = is_string($data['status'] ?? null)
            ? $data['status']
            : (is_string($data['result'] ?? null)
                ? $data['result']
                : (array_key_exists('ok', $data) ? ($data['ok'] ? Heartbeat::RESULT_PASS : Heartbeat::RESULT_FAIL) : null));

        if (! in_array($result, Heartbeat::results(), true)) {
            return response()->json(['error' => 'invalid_payload'], 422);
        }

        Heartbeat::record(
            $monitor,
            $result,
            is_string($data['source'] ?? null) ? $data['source'] : (is_string($data['reporter'] ?? null) ? $data['reporter'] : null),
            is_string($data['message'] ?? null) ? $data['message'] : null,
        );

        return response()->json(['ok' => true], 202);
    }
}
