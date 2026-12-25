<?php

namespace App\Support\Network;

use RuntimeException;

final class DestinationDenied extends RuntimeException
{
    public const string UNRESOLVED = 'unresolved';

    public const string DENIED = 'denied';

    public const string HARD_DENIED = 'hard_denied';

    public const string INVALID = 'invalid';

    public function __construct(string $message, public readonly string $reason = self::DENIED)
    {
        parent::__construct($message);
    }
}
