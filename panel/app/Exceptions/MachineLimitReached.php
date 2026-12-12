<?php

namespace App\Exceptions;

use App\Models\Workspace;
use App\Support\Edition;
use RuntimeException;

class MachineLimitReached extends RuntimeException
{
    public static function for(Workspace $workspace): self
    {
        if (Edition::selfHosted()) {
            return new self(self::selfHostedMessage($workspace)
                ?? 'This install has no free managed server places.');
        }

        $limit = $workspace->machineLimit();

        return new self($limit === 0
            ? "Workspace [{$workspace->slug}] needs a plan before connecting machines."
            : "Workspace [{$workspace->slug}] has reached its limit of {$limit} machines.");
    }

    public static function selfHostedMessage(Workspace $workspace): ?string
    {
        if (! Edition::selfHosted()) {
            return null;
        }

        $message = __('All server seats are in use or reserved. Wait for a reservation to expire, remove a retired machine or ask the installation administrator to update the license.');

        return is_string($message) ? $message : null;
    }
}
