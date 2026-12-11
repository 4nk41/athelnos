<?php

namespace App\Mcp\Install;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The panel's releases for the install MCP: which version to install, and
 * where its install script is. Releases come from a configured feed; with
 * none configured it fails closed instead of calling a built-in upstream.
 */
class PanelReleases
{
    public const IMAGE = 'ghcr.io/4nk41/athelnos-panel';

    /** @return array{version: string, tag: string, published_at: string|null, url: string, notes: string}|null */
    public function latest(): ?array
    {
        $feed = (string) config('athelnos.updates.feed_url');
        if (filter_var($feed, FILTER_VALIDATE_URL) === false || parse_url($feed, PHP_URL_SCHEME) !== 'https') {
            return null;
        }

        /** @var array{version: string, tag: string, published_at: string|null, url: string, notes: string}|false $release */
        $release = Cache::remember('install-mcp:latest-release:'.sha1($feed), now()->addMinutes(10), function () use ($feed): array|false {
            try {
                $response = Http::timeout(5)
                    ->acceptJson()
                    ->withHeaders(['User-Agent' => 'AthelnOS install MCP'])
                    ->get($feed);
            } catch (Throwable) {
                return false;
            }

            $tag = $response->json('tag_name');
            if (! $response->successful() || ! is_string($tag) || ! preg_match('/^v?(\d+\.\d+\.\d+)$/', $tag, $m)) {
                return false;
            }
            if ($response->json('draft') === true || $response->json('prerelease') === true) {
                return false;
            }

            $published = $response->json('published_at');
            $url = $response->json('html_url');
            $notes = $response->json('body');

            return [
                'version' => $m[1],
                'tag' => $tag,
                'published_at' => is_string($published) ? $published : null,
                'url' => is_string($url) && str_starts_with($url, 'https://') ? $url : self::source().'/releases/tag/'.$tag,
                'notes' => is_string($notes) ? Str::limit(trim($notes), 1500) : '',
            ];
        });

        return $release === false ? null : $release;
    }

    public static function source(): string
    {
        $source = rtrim((string) config('athelnos.brand.source_url'), '/');

        return $source !== '' ? $source : 'https://github.com/4nk41/athelnos-panel';
    }

    public static function script(): string
    {
        return rtrim((string) config('app.url'), '/').'/panel.sh';
    }
}
