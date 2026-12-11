<?php

namespace App\Support;

use RuntimeException;

/**
 * The gateway did not say whether it took the command. The request may have
 * reached the machine, so the job is left queued and is never sent again.
 */
class DaemonDispatchUnconfirmed extends RuntimeException
{
    public const string PHASE = 'waiting';
}
