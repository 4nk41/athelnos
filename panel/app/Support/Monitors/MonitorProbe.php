<?php

namespace App\Support\Monitors;

use App\Enums\DestinationFeature;
use App\Models\Monitor;
use App\Support\Network\DestinationDenied;
use App\Support\Network\DestinationPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class MonitorProbe
{
    public const USER_AGENT = 'AthelnOS-Monitor/1.0';

    public const MAX_REDIRECTS = 3;

    public const DNS_RECORD_LIMIT = 10;

    public function __construct(
        private readonly DestinationPolicy $destinations,
        private readonly HostResolver $resolver,
    ) {}

    /**
     * @param  iterable<Monitor>  $monitors
     * @return array<int, ProbeResult>
     */
    public function check(iterable $monitors): array
    {
        $results = [];
        $http = [];

        foreach ($monitors as $monitor) {
            if ($monitor->type === 'tcp') {
                $results[$monitor->id] = $this->tcp($monitor);

                continue;
            }

            if ($monitor->type === 'dns') {
                $results[$monitor->id] = $this->dns($monitor);

                continue;
            }

            $target = $this->httpTarget($monitor);
            if ($target instanceof ProbeResult) {
                $results[$monitor->id] = $target;
            } else {
                $http[$monitor->id] = [$monitor, $target];
            }
        }

        if ($http !== []) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (array $item) => $pool->as((string) $item[0]->id)
                    ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => '*/*'])
                    ->withOptions([
                        'allow_redirects' => false,
                        'http_errors' => false,
                        'timeout' => $item[0]->timeout_seconds,
                        'connect_timeout' => min(10, $item[0]->timeout_seconds),
                        'curl' => [CURLOPT_RESOLVE => [$item[1]]],
                    ])
                    ->get((string) $item[0]->url),
                $http,
            ));

            foreach ($http as $id => [$monitor]) {
                $results[$id] = $this->httpResult($monitor, $responses[(string) $id] ?? null);
            }
        }

        return $results;
    }

    private function httpTarget(Monitor $monitor): string|ProbeResult
    {
        $parts = parse_url((string) $monitor->url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? null;

        if (! in_array($scheme, ['http', 'https'], true) || ! is_string($host) || $host === '') {
            return ProbeResult::fail('Not a valid http or https address.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ProbeResult::fail('Addresses with credentials aren’t supported.');
        }

        try {
            $destination = $this->destinations->resolve(DestinationFeature::MonitorProbe, (string) $monitor->url);
        } catch (DestinationDenied $e) {
            return ProbeResult::fail($e->reason === DestinationDenied::UNRESOLVED
                ? "Couldn’t find {$host} in DNS."
                : 'Private and internal addresses can’t be monitored from the panel.');
        }

        return $destination->resolveEntry();
    }

    private function httpResult(Monitor $monitor, mixed $response): ProbeResult
    {
        if ($response instanceof Throwable) {
            return ProbeResult::fail($this->describe($response->getMessage(), $monitor->timeout_seconds));
        }
        if (! $response instanceof Response) {
            return ProbeResult::fail('No response.');
        }

        $meta = [
            'chain' => [],
            'finalUrl' => (string) $monitor->url,
            'firstLocation' => null,
            'ms' => $this->responseMs($response),
        ];

        if ($monitor->follow_redirects) {
            $followed = $this->followRedirects($monitor, $response);
            if ($followed['response'] instanceof ProbeResult) {
                return $followed['response'];
            }
            $response = $followed['response'];
            $meta = [
                'chain' => $followed['chain'],
                'finalUrl' => $followed['finalUrl'],
                'firstLocation' => $followed['firstLocation'],
                'ms' => $followed['ms'],
            ];
        } else {
            $location = $response->header('Location');
            if ($response->status() >= 300 && $response->status() < 400 && trim($location) !== '') {
                $meta['firstLocation'] = trim($location);
            }
        }

        $ms = $meta['ms'];
        $status = $response->status();
        $details = $this->httpDetails($monitor, $meta);

        $expected = $monitor->expected_status;
        if ($expected !== null ? $status !== $expected : ($status < 200 || $status >= 400)) {
            return ProbeResult::fail(
                $expected !== null ? "Returned {$status}, expected {$expected}." : "Returned {$status}.",
                $ms,
                $status,
                $details,
            );
        }

        if ($monitor->keyword !== null && $monitor->keyword !== ''
            && ! str_contains(mb_strtolower($response->body()), mb_strtolower($monitor->keyword))) {
            return ProbeResult::fail("“{$monitor->keyword}” isn’t on the page.", $ms, $status, $details);
        }

        if ($monitor->expected_header_name !== null && $monitor->expected_header_name !== ''
            && $monitor->expected_header_value !== null) {
            $name = $monitor->expected_header_name;
            $expectedHeader = trim($monitor->expected_header_value);
            $raw = $response->header($name);
            $actual = trim($raw) !== '' ? trim($raw) : null;
            $matched = $actual !== null && $actual === $expectedHeader;
            $details['header'] = [
                'name' => mb_substr($name, 0, 100),
                'expected' => mb_substr($expectedHeader, 0, 200),
                'actual' => $actual === null ? null : mb_substr($actual, 0, 200),
                'matched' => $matched,
            ];
            if (! $matched) {
                return ProbeResult::fail(
                    $actual === null
                        ? "Expected header {$name}, but it wasn’t sent."
                        : "Expected header {$name} to be “{$expectedHeader}”, got “".mb_substr($actual, 0, 80).'”.',
                    $ms,
                    $status,
                    $details,
                );
            }
        }

        if ($monitor->expected_redirect_location !== null && $monitor->expected_redirect_location !== '') {
            $expectedLocation = trim($monitor->expected_redirect_location);
            $actualLocation = $meta['firstLocation'];
            $resolvedActual = $actualLocation !== null ? $this->resolveUrl((string) $monitor->url, $actualLocation) : null;
            $expectedAbsolute = preg_match('~^[a-z][a-z0-9+.\-]*:~i', $expectedLocation)
                ? $expectedLocation
                : $this->resolveUrl((string) $monitor->url, $expectedLocation);
            $matched = $actualLocation !== null && (
                $actualLocation === $expectedLocation
                || ($resolvedActual !== null && $resolvedActual === $expectedLocation)
                || ($resolvedActual !== null && $expectedAbsolute !== null && $resolvedActual === $expectedAbsolute)
            );
            $details['redirectLocation'] = [
                'expected' => mb_substr($expectedLocation, 0, 2048),
                'actual' => $actualLocation === null ? null : mb_substr($actualLocation, 0, 2048),
                'matched' => $matched,
            ];
            if (! $matched) {
                return ProbeResult::fail(
                    $actualLocation === null
                        ? "Expected a redirect to {$expectedLocation}, but none happened."
                        : "Expected a redirect to {$expectedLocation}, got “".mb_substr($actualLocation, 0, 120).'”.',
                    $ms,
                    $status,
                    $details,
                );
            }
        }

        if ($monitor->expected_final_url !== null && $monitor->expected_final_url !== '') {
            $expectedFinal = trim($monitor->expected_final_url);
            $matched = $meta['finalUrl'] === $expectedFinal;
            $details['finalUrlAssertion'] = [
                'expected' => mb_substr($expectedFinal, 0, 2048),
                'actual' => mb_substr($meta['finalUrl'], 0, 2048),
                'matched' => $matched,
            ];
            if (! $matched) {
                return ProbeResult::fail(
                    "Expected final URL to be {$expectedFinal}, got {$meta['finalUrl']}.",
                    $ms,
                    $status,
                    $details,
                );
            }
        }

        if ($monitor->expected_final_origin !== null && $monitor->expected_final_origin !== '') {
            $expectedOrigin = trim($monitor->expected_final_origin);
            $actualOrigin = $this->origin($meta['finalUrl']);
            $matched = $actualOrigin !== null
                && strtolower(rtrim($actualOrigin, '/')) === strtolower(rtrim($expectedOrigin, '/'));
            $details['finalOriginAssertion'] = [
                'expected' => mb_substr($expectedOrigin, 0, 255),
                'actual' => $actualOrigin,
                'matched' => $matched,
            ];
            if (! $matched) {
                return ProbeResult::fail(
                    "Expected final origin to be {$expectedOrigin}, got ".($actualOrigin ?? 'none').'.',
                    $ms,
                    $status,
                    $details,
                );
            }
        }

        return new ProbeResult(true, $ms, $status, null, $details);
    }

    /**
     * @param  array{chain: list<array{status: int, location: string, url: string}>, finalUrl: string, firstLocation: string|null, ms: int|null}  $meta
     * @return array<string, mixed>
     */
    private function httpDetails(Monitor $monitor, array $meta): array
    {
        if (! $monitor->follow_redirects
            && ($monitor->expected_redirect_location === null || $monitor->expected_redirect_location === '')
            && ($monitor->expected_final_url === null || $monitor->expected_final_url === '')
            && ($monitor->expected_final_origin === null || $monitor->expected_final_origin === '')) {
            return [];
        }

        return [
            'redirects' => $meta['chain'],
            'redirectCount' => count($meta['chain']),
            'finalUrl' => mb_substr($meta['finalUrl'], 0, 2048),
            'finalOrigin' => $this->origin($meta['finalUrl']),
        ];
    }

    /**
     * @return array{response: Response|ProbeResult, chain: list<array{status: int, location: string, url: string}>, finalUrl: string, firstLocation: string|null, ms: int|null}
     */
    private function followRedirects(Monitor $monitor, Response $response): array
    {
        $currentUrl = (string) $monitor->url;
        $firstLocation = null;
        $chain = [];
        $ms = $this->responseMs($response);

        while (true) {
            $status = $response->status();
            if ($status < 300 || $status >= 400) {
                break;
            }
            $location = trim($response->header('Location'));
            if ($location === '') {
                break;
            }
            if ($firstLocation === null) {
                $firstLocation = $location;
            }
            if (count($chain) >= self::MAX_REDIRECTS) {
                return $this->followFailure(
                    'Too many redirects (more than '.self::MAX_REDIRECTS.').',
                    $ms,
                    $status,
                    $chain,
                    $currentUrl,
                    $firstLocation,
                );
            }

            $nextUrl = $this->resolveUrl($currentUrl, $location);
            $parts = $nextUrl !== null ? parse_url($nextUrl) : false;
            $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
            $host = is_array($parts) ? ($parts['host'] ?? null) : null;
            if ($nextUrl === null || ! in_array($scheme, ['http', 'https'], true) || ! is_string($host) || $host === '') {
                return $this->followFailure(
                    'Redirected to an invalid address.',
                    $ms,
                    $status,
                    $chain,
                    $currentUrl,
                    $firstLocation,
                );
            }
            if (isset($parts['user']) || isset($parts['pass'])) {
                return $this->followFailure(
                    'Redirects with credentials aren’t followed.',
                    $ms,
                    $status,
                    $chain,
                    $currentUrl,
                    $firstLocation,
                );
            }

            try {
                $destination = $this->destinations->resolve(DestinationFeature::MonitorProbe, $nextUrl);
            } catch (DestinationDenied $e) {
                return $this->followFailure(
                    $e->reason === DestinationDenied::UNRESOLVED
                        ? $this->unresolved($host)
                        : 'Private and internal addresses can’t be monitored from the panel.',
                    $ms,
                    $status,
                    $chain,
                    $currentUrl,
                    $firstLocation,
                );
            }

            $chain[] = [
                'status' => $status,
                'location' => mb_substr($location, 0, 2048),
                'url' => mb_substr($nextUrl, 0, 2048),
            ];

            try {
                $next = Http::withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => '*/*'])
                    ->withOptions([
                        'allow_redirects' => false,
                        'http_errors' => false,
                        'timeout' => $monitor->timeout_seconds,
                        'connect_timeout' => min(10, $monitor->timeout_seconds),
                        ...$destination->curlOptions(),
                    ])
                    ->get($nextUrl);
            } catch (Throwable $e) {
                return $this->followFailure(
                    $this->describe($e->getMessage(), $monitor->timeout_seconds),
                    $ms,
                    $status,
                    $chain,
                    $nextUrl,
                    $firstLocation,
                );
            }

            if ($next instanceof Throwable) {
                return $this->followFailure(
                    $this->describe($next->getMessage(), $monitor->timeout_seconds),
                    $ms,
                    $status,
                    $chain,
                    $nextUrl,
                    $firstLocation,
                );
            }

            $nextMs = $this->responseMs($next);
            if ($nextMs !== null) {
                $ms = ($ms ?? 0) + $nextMs;
            }
            $currentUrl = $nextUrl;
            $response = $next;
        }

        return [
            'response' => $response,
            'chain' => $chain,
            'finalUrl' => $currentUrl,
            'firstLocation' => $firstLocation,
            'ms' => $ms,
        ];
    }

    /**
     * @param  list<array{status: int, location: string, url: string}>  $chain
     * @return array{response: ProbeResult, chain: list<array{status: int, location: string, url: string}>, finalUrl: string, firstLocation: string|null, ms: int|null}
     */
    private function followFailure(string $error, ?int $ms, ?int $status, array $chain, string $finalUrl, ?string $firstLocation): array
    {
        $details = [
            'redirects' => $chain,
            'redirectCount' => count($chain),
            'finalUrl' => mb_substr($finalUrl, 0, 2048),
            'finalOrigin' => $this->origin($finalUrl),
        ];

        return [
            'response' => ProbeResult::fail($error, $ms, $status, $details),
            'chain' => $chain,
            'finalUrl' => $finalUrl,
            'firstLocation' => $firstLocation,
            'ms' => $ms,
        ];
    }

    private function resolveUrl(string $base, string $location): ?string
    {
        $parts = parse_url($base);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $origin = $scheme.'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $location)) {
            return $location;
        }
        $path = (string) ($parts['path'] ?? '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        if (str_starts_with($location, '?')) {
            return $origin.$path.$location;
        }
        if (str_starts_with($location, '#')) {
            return $origin.$path.$query.$location;
        }
        $slash = strrpos($path, '/');
        $dir = $slash === false ? '/' : substr($path, 0, $slash + 1);

        return $origin.$dir.$location;
    }

    private function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower((string) $parts['host']);
        if (! str_starts_with($host, '[') && str_contains($host, ':')) {
            $host = '['.$host.']';
        }
        $port = $parts['port'] ?? null;
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        return $scheme.'://'.$host.($port !== null ? ':'.$port : '');
    }

    private function responseMs(Response $response): ?int
    {
        $seconds = $response->handlerStats()['total_time'] ?? null;

        return is_numeric($seconds) ? (int) round($seconds * 1000) : null;
    }

    private function dns(Monitor $monitor): ProbeResult
    {
        $host = trim((string) $monitor->host);
        $type = strtoupper(trim((string) $monitor->dns_record_type));
        if ($host === '' || ! in_array($type, Monitor::DNS_RECORD_TYPES, true)) {
            return ProbeResult::fail('Not a valid DNS check.');
        }

        $start = hrtime(true);
        try {
            $raw = $this->resolver->records($host, $type);
        } catch (Throwable) {
            $raw = null;
        }
        $ms = (int) round((hrtime(true) - $start) / 1_000_000);
        if ($raw === null) {
            return ProbeResult::fail('DNS lookup failed.', $ms);
        }

        $records = [];
        foreach ($raw as $row) {
            if (trim($row['value']) === '') {
                continue;
            }
            $record = [
                'value' => mb_substr(trim($row['value']), 0, 500),
                'ttl' => isset($row['ttl']) ? $row['ttl'] : null,
            ];
            if (isset($row['priority'])) {
                $record['priority'] = $row['priority'];
            }
            $records[] = $record;
            if (count($records) >= self::DNS_RECORD_LIMIT) {
                break;
            }
        }

        $values = array_values(array_unique(array_column($records, 'value')));
        $ttls = array_values(array_filter(array_column($records, 'ttl'), fn ($ttl) => is_int($ttl)));
        $ttl = $ttls === [] ? null : min($ttls);
        $expected = trim((string) ($monitor->expected_dns_value ?? ''));
        $expected = $expected === '' ? null : $expected;
        $matched = $expected === null ? null : false;
        if ($expected !== null) {
            foreach ($values as $value) {
                if ($this->dnsValueMatches($type, $expected, $value)) {
                    $matched = true;
                    break;
                }
            }
        }

        $details = ['dns' => [
            'host' => $host,
            'recordType' => $type,
            'records' => $records,
            'values' => $values,
            'expected' => $expected,
            'matched' => $matched,
            'ttl' => $ttl,
            'durationMs' => $ms,
        ]];

        if ($records === []) {
            return ProbeResult::fail("No {$type} records found for {$host}.", $ms, null, $details);
        }
        if ($matched === false) {
            return ProbeResult::fail("No {$type} record for {$host} matches “{$expected}”.", $ms, null, $details);
        }

        return new ProbeResult(true, $ms, null, null, $details);
    }

    private function dnsValueMatches(string $type, string $expected, string $actual): bool
    {
        $expected = trim($expected);
        $actual = trim($actual);
        if ($type === 'TXT') {
            return trim($expected, "\"'") === trim($actual, "\"'");
        }

        return rtrim(strtolower($expected), '.') === rtrim(strtolower($actual), '.');
    }

    private function tcp(Monitor $monitor): ProbeResult
    {
        $host = (string) $monitor->host;
        if ($monitor->port === null) {
            return ProbeResult::fail($this->unresolved($host));
        }
        try {
            $destination = $this->destinations->resolve(DestinationFeature::MonitorProbe, 'tcp://'.trim($host, '[]').':'.$monitor->port);
        } catch (DestinationDenied $e) {
            return ProbeResult::fail($e->reason === DestinationDenied::UNRESOLVED
                ? "Couldn’t find {$host} in DNS."
                : 'Private and internal addresses can’t be monitored from the panel.');
        }

        $ip = $destination->bracketedAddress();
        $start = hrtime(true);
        $socket = @stream_socket_client("tcp://{$ip}:{$monitor->port}", $errno, $error, $monitor->timeout_seconds);
        $ms = (int) round((hrtime(true) - $start) / 1_000_000);

        if ($socket === false) {
            return ProbeResult::fail(match (true) {
                $errno === 110 || str_contains(strtolower($error), 'timed out') => "Timed out after {$monitor->timeout_seconds} s.",
                $errno === 111 || str_contains(strtolower($error), 'refused') => 'Connection refused.',
                default => $error !== '' ? ucfirst($error).'.' : 'Could not connect.',
            });
        }
        fclose($socket);

        return new ProbeResult(true, $ms);
    }

    public function certificateExpiry(Monitor $monitor): ?CarbonImmutable
    {
        $parts = parse_url((string) $monitor->url);
        $host = $parts['host'] ?? null;
        if (! is_string($host) || ! $monitor->isHttps()) {
            return null;
        }

        try {
            $destination = $this->destinations->resolve(DestinationFeature::MonitorProbe, (string) $monitor->url);
        } catch (DestinationDenied) {
            return null;
        }

        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'SNI_enabled' => true,
            'peer_name' => trim($host, '[]'),
        ]]);
        $socket = @stream_socket_client('ssl://'.$destination->bracketedAddress().':'.$destination->port, $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return null;
        }

        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);
        $parsed = $certificate ? openssl_x509_parse($certificate) : false;

        return is_array($parsed) && isset($parsed['validTo_time_t'])
            ? CarbonImmutable::createFromTimestamp($parsed['validTo_time_t'])
            : null;
    }

    private function unresolved(string $host): string
    {
        return "Couldn’t find {$host} in DNS.";
    }

    private function describe(string $message, int $timeout): string
    {
        return match (true) {
            str_contains($message, 'cURL error 28') => "Timed out after {$timeout} s.",
            str_contains($message, 'cURL error 7') => 'Connection refused.',
            str_contains($message, 'cURL error 6') => 'Couldn’t resolve the host.',
            str_contains($message, 'cURL error 60'), str_contains($message, 'cURL error 51') => 'The certificate isn’t valid for this address.',
            str_contains($message, 'cURL error 35') => 'The TLS handshake failed.',
            str_contains($message, 'cURL error 52') => 'The server closed the connection without replying.',
            str_contains($message, 'cURL error 56') => 'The connection was reset.',
            default => preg_replace('/^cURL error \d+: /', '', strtok($message, '(') ?: $message) ?? $message,
        };
    }
}
