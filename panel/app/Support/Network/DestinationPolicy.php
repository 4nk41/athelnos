<?php

namespace App\Support\Network;

use App\Enums\DestinationFeature;
use App\Support\Monitors\HostResolver;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

final class DestinationPolicy
{
    private const array HARD_DENIED = [
        // IPv4: unspecified, loopback, link-local/metadata, multicast, reserved/broadcast,
        // documentation, protocol assignments and benchmarking.
        '0.0.0.0/8',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '198.18.0.0/15',
        '192.88.99.0/24',
        // IPv6: unspecified/loopback, IPv4-compatible and mapped/translated,
        // NAT64, discard, Teredo/ORCHID/benchmarking, documentation, 6to4,
        // site-local, link-local, multicast.
        '::/128',
        '::1/128',
        '::/96',
        '::ffff:0:0/96',
        '::ffff:0:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        'fec0::/10',
        'fe80::/10',
        'ff00::/8',
    ];

    private const array PRIVATE = [
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '100.64.0.0/10',
        'fc00::/7',
    ];

    private const array DEFAULT_PORTS = [
        'http' => 80,
        'https' => 443,
        'postgres' => 5432,
        'postgresql' => 5432,
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    public function resolve(DestinationFeature $feature, string $url): ResolvedDestination
    {
        $target = $this->parseUrl($url);
        $origin = "{$target['scheme']}://{$target['host']}:{$target['port']}";
        $allowed = $this->originAllowed($feature, $target['scheme'], $target['host'], $target['port']);

        if (filter_var($target['host'], FILTER_VALIDATE_IP) !== false) {
            $addresses = [$this->normaliseIp($target['host'])];
        } else {
            $addresses = $this->resolver->resolve($target['host']);
            if ($addresses === []) {
                throw new DestinationDenied("Couldn’t find {$target['host']} in DNS.", DestinationDenied::UNRESOLVED);
            }
        }

        $pinned = [];
        foreach ($addresses as $address) {
            $ip = $this->normaliseIp((string) $address);
            if (! $this->permitted($ip, $allowed)) {
                throw new DestinationDenied("AthelnOS won’t reach {$target['host']} ({$origin}).", $this->deniedReason($ip));
            }
            $pinned[] = $ip;
        }

        $pinned = array_values(array_unique($pinned));
        usort($pinned, fn (string $a, string $b): int => str_contains($a, ':') <=> str_contains($b, ':'));

        return new ResolvedDestination($target['scheme'], $target['host'], $target['port'], $pinned);
    }

    /**
     * @return array{scheme: string, host: string, port: int}
     */
    public function parseUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\s\x00-\x1f\x7f]/', $url) === 1) {
            throw new DestinationDenied('That isn’t a valid address.', DestinationDenied::INVALID);
        }
        $parts = @parse_url($url);
        if (! is_array($parts)) {
            throw new DestinationDenied('That isn’t a valid address.', DestinationDenied::INVALID);
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new DestinationDenied('Addresses with a username or password aren’t accepted.', DestinationDenied::INVALID);
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) !== 1) {
            throw new DestinationDenied('That isn’t a valid address.', DestinationDenied::INVALID);
        }
        $host = $this->normaliseHost((string) ($parts['host'] ?? ''));
        $port = $this->normalisePort($parts['port'] ?? null, $scheme);

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    /**
     * @return array{scheme: string, host: string, port: int}
     */
    private function parseOrigin(string $origin): array
    {
        $origin = trim($origin);
        if ($origin === '' || preg_match('/[\s\x00-\x1f\x7f]/', $origin) === 1) {
            throw new InvalidArgumentException("Invalid allowed origin “{$origin}”.");
        }
        $parts = @parse_url($origin);
        if (! is_array($parts) || array_key_exists('path', $parts)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException("Invalid allowed origin “{$origin}”. Use scheme://host[:port] only.");
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) !== 1) {
            throw new InvalidArgumentException("Invalid allowed origin “{$origin}”.");
        }
        $rawHost = (string) ($parts['host'] ?? '');
        if ($rawHost === '' || str_contains($rawHost, '*') || str_contains($rawHost, '/')) {
            throw new InvalidArgumentException("Invalid allowed origin “{$origin}”. Wildcards and CIDR ranges aren’t allowed.");
        }
        try {
            $host = $this->normaliseHost($rawHost);
        } catch (DestinationDenied $e) {
            throw new InvalidArgumentException("Invalid allowed origin “{$origin}”: ".$e->getMessage());
        }
        $port = $this->normalisePort($parts['port'] ?? null, $scheme, $origin);

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    private function normaliseHost(string $host): string
    {
        $host = trim($host);
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if ($host === '') {
            throw new DestinationDenied('That address has no host.', DestinationDenied::INVALID);
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->normaliseIp($host);
        }
        $host = strtolower(rtrim($host, '.'));
        if (strlen($host) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) !== 1) {
            throw new DestinationDenied('That address has an invalid host.', DestinationDenied::INVALID);
        }

        return $host;
    }

    private function normalisePort(mixed $port, string $scheme, ?string $origin = null): int
    {
        if ($port === null || $port === '') {
            $default = self::DEFAULT_PORTS[$scheme] ?? null;
            if ($default === null) {
                throw new InvalidArgumentException($origin !== null
                    ? "Invalid allowed origin “{$origin}”. Include a port for {$scheme}."
                    : "That {$scheme} address needs a port.");
            }

            return $default;
        }
        if (! is_int($port) && ! (is_string($port) && ctype_digit($port))) {
            throw new InvalidArgumentException($origin !== null ? "Invalid allowed origin “{$origin}”." : 'That address has an invalid port.');
        }
        $port = (int) $port;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException($origin !== null ? "Invalid allowed origin “{$origin}”." : 'That address has an invalid port.');
        }

        return $port;
    }

    private function normaliseIp(string $ip): string
    {
        $ip = trim($ip, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new DestinationDenied("That address resolved to an invalid IP ({$ip}).", DestinationDenied::INVALID);
        }
        $packed = @inet_pton($ip);
        $normalised = $packed === false ? false : @inet_ntop($packed);

        return is_string($normalised) ? $normalised : $ip;
    }

    private function originAllowed(DestinationFeature $feature, string $scheme, string $host, int $port): bool
    {
        $configured = config('destinations.allowed.'.$feature->value, []);
        if (is_string($configured)) {
            $configured = array_values(array_filter(array_map('trim', explode(',', $configured)), fn (string $v): bool => $v !== ''));
        }
        if (! is_array($configured)) {
            throw new InvalidArgumentException("Allowed origins for {$feature->value} must be a list.");
        }

        $allowed = false;
        foreach ($configured as $entry) {
            if (! is_string($entry)) {
                throw new InvalidArgumentException("Invalid allowed origin for {$feature->value}.");
            }
            $parsed = $this->parseOrigin($entry);
            if ($parsed['scheme'] === $scheme && $parsed['host'] === $host && $parsed['port'] === $port) {
                $allowed = true;
            }
        }

        return $allowed;
    }

    private function permitted(string $ip, bool $originAllowed): bool
    {
        if ($this->matches($ip, self::HARD_DENIED)) {
            return false;
        }
        if ($this->matches($ip, self::PRIVATE)) {
            return $originAllowed;
        }

        return true;
    }

    private function deniedReason(string $ip): string
    {
        return $this->matches($ip, self::HARD_DENIED) ? DestinationDenied::HARD_DENIED : DestinationDenied::DENIED;
    }

    /**
     * @param  list<string>  $ranges
     */
    private function matches(string $ip, array $ranges): bool
    {
        return IpUtils::checkIp($ip, $ranges);
    }
}
