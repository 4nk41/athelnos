<?php

namespace App\Support\Integrations;

use App\Enums\DestinationFeature;
use App\Support\Edition;
use App\Support\Network\DestinationDenied;
use App\Support\Network\DestinationPolicy;

/**
 * An address a workspace typed for a service it runs itself, like its own
 * n8n or Grafana. It's https (http too on a self-hosted panel), resolved for
 * every request and the connection pinned to that answer, with no
 * redirects, so it can't be pointed into the panel's own network between
 * the check and the call. Private addresses work only when that exact origin
 * is allowlisted for the caller's feature in ATHELNOS_ALLOWED_<FEATURE>_ORIGINS;
 * loopback, link-local and other special ranges are always refused.
 */
final class PinnedAddress
{
    /**
     * The address as it's kept: a scheme, a host, an optional port and path,
     * no trailing slash. A path matching $strip (like /api/v1) is dropped.
     * Null when it isn't one.
     */
    public static function normalise(?string $url, string $strip = ''): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://'.$url;
        }
        $parts = parse_url($url);
        $scheme = strtolower(is_array($parts) ? (string) ($parts['scheme'] ?? '') : '');
        if (! is_array($parts) || ! in_array($scheme, self::schemes(), true) || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        if (preg_match('/^(?:\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*)$/', $host) !== 1) {
            return null;
        }
        $path = rtrim($parts['path'] ?? '', '/');
        if ($strip !== '') {
            $path = rtrim((string) preg_replace($strip, '', $path), '/');
        }
        if ($path !== '' && preg_match('#^(?:/[A-Za-z0-9._~-]+){1,5}$#', $path) !== 1) {
            return null;
        }
        $default = $scheme === 'https' ? 443 : 80;
        $port = isset($parts['port']) && $parts['port'] !== $default ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}{$path}";
    }

    public static function host(string $address): string
    {
        return (string) parse_url($address, PHP_URL_HOST);
    }

    /**
     * Guzzle options that pin a request to $url's host to the address it
     * resolves to now.
     *
     * @return array<string, mixed>
     *
     * @throws IntegrationFailed when the host can't be found or points somewhere AthelnOS won't go
     */
    public static function options(string $url, ?string $field = 'url', ?DestinationFeature $feature = null): array
    {
        $parts = parse_url($url);
        $scheme = strtolower(is_array($parts) ? (string) ($parts['scheme'] ?? '') : '');
        $host = trim(is_array($parts) ? (string) ($parts['host'] ?? '') : '', '[]');
        if ($host === '' || ! in_array($scheme, self::schemes(), true)) {
            throw new IntegrationFailed(self::t('That isn’t an address AthelnOS can call. Use one that starts with https://.'), IntegrationFailed::INVALID, null, $field);
        }

        $feature ??= DestinationFeature::IntegrationAi;
        try {
            $destination = app(DestinationPolicy::class)->resolve($feature, $url);
        } catch (DestinationDenied) {
            throw new IntegrationFailed(self::t('AthelnOS can’t reach :host, or it points into a private network.', ['host' => $host])
                .(Edition::selfHosted() ? ' '.self::t('To allow a private address, add its exact scheme://host[:port] to :env.', ['env' => $feature->envKey()]) : ''), IntegrationFailed::INVALID, null, $field);
        }

        return ['allow_redirects' => false, ...$destination->curlOptions()];
    }

    /** @return list<string> */
    private static function schemes(): array
    {
        return Edition::selfHosted() ? ['https', 'http'] : ['https'];
    }

    /** @param  array<string, string|int>  $replace */
    private static function t(string $text, array $replace = []): string
    {
        return is_string($line = __($text, $replace)) ? $line : $text;
    }
}
