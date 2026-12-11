<?php

namespace App\Support;

use App\Models\Machine;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DaemonGatewayClient
{
    /** @param  array<string, mixed>  $control */
    public function control(Machine $machine, array $control): void
    {
        $base = self::baseUrl();
        $secret = config('daemon.gateway_secret');
        if (! is_string($secret) || $secret === '' || $machine->uid === null) {
            throw new RuntimeException('Daemon controls are not configured on this panel.');
        }

        try {
            $response = Http::timeout(5)->acceptJson()->withHeaders(['X-Gateway-Secret' => $secret])
                ->post($base.'/machines/'.$machine->uid.'/control', ['control' => $control]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('The daemon gateway is unreachable.', previous: $e);
        }
        if (! $response->successful()) {
            throw new RuntimeException($response->status() === 404 ? 'The daemon is offline.' : 'The gateway turned it down ('.$response->status().').');
        }
    }

    /** @param array<string, mixed> $command */
    public function dispatch(Machine $machine, string $id, array $command): void
    {
        $base = self::baseUrl();
        if (! config('daemon.commands_enabled')) {
            throw new RuntimeException('Daemon commands are not configured on this panel.');
        }
        $secret = config('daemon.gateway_secret');
        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException('Daemon commands are not configured on this panel.');
        }
        if ($machine->uid === null) {
            throw new RuntimeException('This machine has no connected daemon.');
        }

        $client = Http::timeout(5)->acceptJson()->withHeaders(['X-Gateway-Secret' => $secret]);
        $url = $base.'/machines/'.$machine->uid;

        try {
            $mode = $client->post($url.'/control', [
                'control' => ['type' => 'reconfigure', 'mode' => 'managed'],
            ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('The daemon gateway is unreachable.', previous: $e);
        }
        if (! $mode->successful()) {
            throw new RuntimeException($mode->status() === 404 ? 'The daemon is offline. Reconnect it before deploying.' : 'The gateway could not enable daemon commands.');
        }

        // From here the job may have reached the machine: only a clear
        // rejection means it did not. A lost or ambiguous answer leaves it
        // queued, and it is never sent a second time.
        try {
            $response = $client->post($url.'/commands', ['id' => $id, 'command' => $command]);
        } catch (ConnectionException $e) {
            throw new DaemonDispatchUnconfirmed('The gateway did not confirm the job was queued.', previous: $e);
        }

        if ($response->status() === 202) {
            return;
        }
        $status = $response->status();
        if ($status === 404) {
            throw new RuntimeException('The daemon disconnected before the job could be queued.');
        }
        // The gateway's full queue is a definite rejection. An arbitrary
        // server/proxy error is not proof the command wasn't handed off.
        if (($status >= 400 && $status < 500 && ! in_array($status, [408, 429], true))
            || ($status === 503 && $response->json('error') === 'busy')) {
            throw new RuntimeException('The gateway could not queue the deploy job.');
        }

        throw new DaemonDispatchUnconfirmed('The gateway did not confirm the job was queued (HTTP '.$status.').');
    }

    private static function baseUrl(): string
    {
        $url = config('daemon.gateway_internal_url');
        $url = is_string($url) ? rtrim(trim($url), '/') : '';

        if ($url === '') {
            throw new RuntimeException('The daemon gateway URL is not configured.');
        }

        return $url;
    }
}
