<?php

namespace App\Support\Alerts;

final readonly class AlertSendResult
{
    private function __construct(
        public string $status,
        public ?string $code = null,
        public ?string $reason = null,
    ) {}

    public static function accepted(): self
    {
        return new self('accepted');
    }

    public static function skipped(string $code, string $reason): self
    {
        return new self('skipped', $code, $reason);
    }

    public static function transient(string $code, string $reason): self
    {
        return new self('transient', $code, $reason);
    }

    public static function permanent(string $code, string $reason): self
    {
        return new self('permanent', $code, $reason);
    }

    public function isAccepted(): bool
    {
        return $this->status === 'accepted';
    }

    public function isSkipped(): bool
    {
        return $this->status === 'skipped';
    }

    public function isPermanent(): bool
    {
        return $this->status === 'permanent';
    }

    public function isTransient(): bool
    {
        return $this->status === 'transient';
    }
}
