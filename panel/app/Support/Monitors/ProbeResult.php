<?php

namespace App\Support\Monitors;

final class ProbeResult
{
    /** @param  array<string, mixed>  $details */
    public function __construct(
        public readonly bool $ok,
        public readonly ?int $responseMs = null,
        public readonly ?int $statusCode = null,
        public readonly ?string $error = null,
        public readonly array $details = [],
    ) {}

    /** @param  array<string, mixed>  $details */
    public static function fail(string $error, ?int $responseMs = null, ?int $statusCode = null, array $details = []): self
    {
        return new self(false, $responseMs, $statusCode, mb_substr($error, 0, 300), $details);
    }
}
