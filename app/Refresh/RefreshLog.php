<?php

namespace App\Refresh;

use Illuminate\Support\Facades\Log;

/** One JSON line per event in storage/logs/refresh.log. Callers pass ids and outcomes, never requests or bodies. */
class RefreshLog
{
    public static function write(string $event, array $context, string $level = 'info'): void
    {
        Log::channel('refresh')->log($level, $event, array_filter($context, fn ($v) => $v !== null) + [
            'pid' => getmypid(),
        ]);
    }
}
