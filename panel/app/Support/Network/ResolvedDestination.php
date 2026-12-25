<?php

namespace App\Support\Network;

final class ResolvedDestination
{
    /**
     * @param  list<string>  $addresses
     */
    public function __construct(
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly array $addresses,
    ) {}

    public function address(): string
    {
        return $this->addresses[0];
    }

    public function bracketedAddress(): string
    {
        $address = $this->address();

        return str_contains($address, ':') ? "[{$address}]" : $address;
    }

    public function isIpLiteral(): bool
    {
        return filter_var($this->host, FILTER_VALIDATE_IP) !== false;
    }

    public function origin(): string
    {
        $host = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;

        return "{$this->scheme}://{$host}:{$this->port}";
    }

    /** @return array<string, mixed> */
    public function curlOptions(): array
    {
        if ($this->isIpLiteral()) {
            return [];
        }

        return ['curl' => [CURLOPT_RESOLVE => ["{$this->host}:{$this->port}:{$this->bracketedAddress()}"]]];
    }

    public function resolveEntry(): string
    {
        return "{$this->host}:{$this->port}:{$this->bracketedAddress()}";
    }
}
