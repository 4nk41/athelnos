<?php

use App\Models\DaemonRelease;
use App\Support\DaemonUpdates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

const RELEASE_FEED = 'https://panel.example.test/api/releases/daemon/latest';

beforeEach(function () {
    config()->set('daemon.release_feed_url', RELEASE_FEED);
    config()->set('daemon.releases_url', 'https://panel.example.test/releases');
});

function feedRelease(string $version, string $channel = 'stable'): array
{
    return [
        'version' => $version,
        'url' => "https://panel.example.test/releases/{$version}/athelnosd-{$version}-linux-amd64",
        'sha256' => hash('sha256', $version),
        'signature' => base64_encode(str_repeat('s', 64)),
        'channel' => $channel,
        'min_from' => null,
        'notes_url' => null,
    ];
}

test('a self-hosted panel copies the release feed its operator configures', function () {
    Http::fake(function ($request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return match ([$query['channel'], $query['arch']]) {
            ['stable', 'amd64'] => Http::response(feedRelease('v0.1.1-pre.36')),
            ['canary', 'amd64'] => Http::response(feedRelease('v0.1.2-canary.1', 'canary')),
            default => Http::response(['message' => 'Not found'], 404),
        };
    });
    $this->mock(DaemonUpdates::class, fn ($mock) => $mock->shouldReceive('push')->once()->with('amd64')->andReturn(['offered' => [], 'failed' => [], 'waiting' => []]));

    $this->artisan('daemon:sync-releases')->assertSuccessful();

    expect(DaemonRelease::query()->count())->toBe(2)
        ->and(DaemonRelease::latest('stable', 'amd64')?->toCandidate())->toMatchArray([
            'version' => 'v0.1.1-pre.36',
            'url' => 'https://panel.example.test/releases/v0.1.1-pre.36/athelnosd-v0.1.1-pre.36-linux-amd64',
            'sha256' => hash('sha256', 'v0.1.1-pre.36'),
            'channel' => 'stable',
        ])
        ->and(DaemonRelease::latest('canary', 'amd64')?->version)->toBe('v0.1.2-canary.1')
        ->and(DaemonRelease::latest('stable', 'arm64'))->toBeNull();

    $this->getJson('/api/daemon/releases/latest?channel=stable&arch=x86_64')
        ->assertOk()
        ->assertJsonPath('version', 'v0.1.1-pre.36');

    $this->artisan('daemon:sync-releases')->assertSuccessful();
    expect(DaemonRelease::query()->count())->toBe(2);
});

test('an answer that isn’t a release is skipped, and an unreachable feed fails', function () {
    Http::fake([RELEASE_FEED.'*' => Http::response(['version' => 'latest', 'sha256' => 'nope'])]);
    $this->mock(DaemonUpdates::class, fn ($mock) => $mock->shouldNotReceive('push'));

    $this->artisan('daemon:sync-releases')->assertSuccessful();
    expect(DaemonRelease::query()->count())->toBe(0);

    Http::fake(fn () => throw new ConnectionException('down'));
    $this->artisan('daemon:sync-releases')->assertFailed();
});

test('the release feed is only copied on self-hosted installs', function () {
    $scheduled = fn () => collect(app(Schedule::class)->events())
        ->contains(fn ($event) => str_contains((string) $event->command, 'daemon:sync-releases'));

    expect($scheduled())->toBeFalse();
});
