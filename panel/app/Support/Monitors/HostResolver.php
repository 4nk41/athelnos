<?php

namespace App\Support\Monitors;

use Throwable;

class HostResolver
{
    /**
     * Explicit DNS records for a hostname and record type, bounded by the
     * caller. The default resolver never throws; tests bind a fake.
     *
     * @return list<array{value: string, ttl: int|null, priority?: int}>
     */
    public function records(string $host, string $type): array
    {
        $type = strtoupper($type);
        $flag = match ($type) {
            'A' => DNS_A,
            'AAAA' => DNS_AAAA,
            'CNAME' => DNS_CNAME,
            'MX' => DNS_MX,
            'TXT' => DNS_TXT,
            default => null,
        };
        if ($flag === null || trim($host) === '') {
            return [];
        }

        try {
            $raw = @dns_get_record(trim($host), $flag) ?: [];
        } catch (Throwable) {
            return [];
        }

        $records = [];
        foreach ($raw as $row) {
            $value = null;
            if ($type === 'A') {
                $value = $row['ip'] ?? null;
            } elseif ($type === 'AAAA') {
                $value = $row['ipv6'] ?? null;
            } elseif ($type === 'CNAME' || $type === 'MX') {
                $value = $row['target'] ?? null;
            } elseif ($type === 'TXT') {
                $value = $row['txt'] ?? (isset($row['entries']) && is_array($row['entries']) ? implode('', $row['entries']) : null);
            }
            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $record = [
                'value' => trim($value),
                'ttl' => isset($row['ttl']) && is_numeric($row['ttl']) ? (int) $row['ttl'] : null,
            ];
            if ($type === 'MX' && isset($row['pri']) && is_numeric($row['pri'])) {
                $record['priority'] = (int) $row['pri'];
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * Resolve a host to its A and AAAA answers, IPv4 first. No policy is
     * applied here; App\Support\Network\DestinationPolicy decides what may
     * be reached for each feature.
     *
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $packed = @inet_pton($host);
            $normalised = $packed === false ? false : @inet_ntop($packed);

            return [is_string($normalised) ? $normalised : $host];
        }

        $addresses = $this->addresses($host);
        $addresses = array_values(array_unique($addresses));
        usort($addresses, fn (string $a, string $b): int => str_contains($a, ':') <=> str_contains($b, ':'));

        return $addresses;
    }

    /** @return list<string> */
    protected function addresses(string $host): array
    {
        $v4 = array_values(array_filter(array_column(@dns_get_record($host, DNS_A) ?: [], 'ip')));
        $v6 = array_values(array_filter(array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')));
        if ($v4 === []) {
            $v4 = array_values(array_filter((array) @gethostbynamel($host)));
        }

        return [...$v4, ...$v6];
    }
}
