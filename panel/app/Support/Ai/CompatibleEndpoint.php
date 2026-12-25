<?php

namespace App\Support\Ai;

use App\Enums\DestinationFeature;
use App\Support\Edition;
use App\Support\Network\DestinationDenied;
use App\Support\Network\DestinationPolicy;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * An OpenAI-compatible API at an address the workspace chose, like OpenRouter,
 * DeepSeek, Groq or Ollama. The address is resolved once per request and the
 * connection pinned to that answer, so it can't be pointed into the panel's
 * own network. Private addresses are refused unless that exact origin is
 * listed for integration_ai in ATHELNOS_ALLOWED_INTEGRATION_AI_ORIGINS;
 * loopback, link-local and other special ranges are always refused.
 */
class CompatibleEndpoint
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(private readonly DestinationPolicy $destinations) {}

    /** The address as it's kept: http or https, a host, an optional path, nothing else. */
    public static function normalise(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        if (! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        return $url;
    }

    /** @throws RuntimeException */
    public function request(string $base, string $key, int $timeout): PendingRequest
    {
        $parts = parse_url($base);
        $scheme = strtolower(is_array($parts) ? (string) ($parts['scheme'] ?? '') : '');
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if ($host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('That isn’t a web address.');
        }
        if ($scheme !== 'https' && ! Edition::selfHosted()) {
            throw new RuntimeException('The address has to start with https://.');
        }

        $bare = trim($host, '[]');
        try {
            $destination = $this->destinations->resolve(DestinationFeature::IntegrationAi, $base);
        } catch (DestinationDenied) {
            throw new RuntimeException("Couldn’t find {$bare}, or it points into a private network."
                .(Edition::selfHosted() ? ' To allow one, set ATHELNOS_ALLOWED_INTEGRATION_AI_ORIGINS to its exact scheme://host[:port].' : ''));
        }

        $options = [
            'allow_redirects' => false,
            'progress' => function (int $total, int $downloaded) use ($bare): void {
                if ($total > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
                    throw self::tooLarge($bare);
                }
            },
        ];
        $options = [...$options, ...$destination->curlOptions()];

        $request = Http::connectTimeout(10)->timeout($timeout)->withOptions($options);
        if ($key !== '') {
            $request->withToken($key);
        }

        return $request
            ->withResponseMiddleware(function (ResponseInterface $response) use ($bare): ResponseInterface {
                if ($response->getBody()->getSize() > self::MAX_BYTES) {
                    throw self::tooLarge($bare);
                }

                return $response;
            });
    }

    private static function tooLarge(string $host): RuntimeException
    {
        return new RuntimeException("{$host} sent back more than ".(self::MAX_BYTES / 1024 / 1024).' MB. Check the address.');
    }

    public static function url(string $base, string $path): string
    {
        return rtrim($base, '/').'/'.ltrim($path, '/');
    }

    public static function host(string $base): string
    {
        return (string) parse_url($base, PHP_URL_HOST);
    }
}
