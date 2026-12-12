<?php

namespace App\Support\Licensing;

/**
 * The install-wide license state. Every installation includes two managed
 * servers; a valid signed license raises that total. Existing servers are
 * never removed when a license expires or is removed.
 */
final class LicenseStatus
{
    public const string FREE = 'free';

    public const string VALID = 'valid';

    public const string EXPIRED = 'expired';

    public const string INVALID = 'invalid';

    public const int FREE_SEATS = 2;

    public function __construct(
        public readonly string $state,
        public readonly int $seats,
        public readonly string $installId,
        public readonly ?string $licenseId,
        public readonly ?string $customer,
        public readonly ?int $expiresAt,
    ) {}
}
