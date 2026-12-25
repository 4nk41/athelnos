<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Diagnostics\GetCheckResult;
use App\Mcp\Tools\Diagnostics\IngestCheckResult;
use App\Mcp\Tools\Diagnostics\ListCheckResults;

final class DiagnosticsTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            IngestCheckResult::class,
            ListCheckResults::class,
            GetCheckResult::class,
        ];
    }
}
