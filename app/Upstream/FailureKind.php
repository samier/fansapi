<?php

namespace App\Upstream;

enum FailureKind: string
{
    case RateLimited = 'rate_limited';         // 429: the account waits, not just this job
    case Timeout = 'timeout';                  // no answer in time: retry this job
    case ServerError = 'server_error';         // 5xx: retry this job
    case InvalidResponse = 'invalid_response'; // 2xx we cannot trust: do not retry, alert
    case AccountBlocked = 'account_blocked';   // 401/402/403: the account's credentials or credits
    case Misconfigured = 'misconfigured';     // our own setup is incomplete; no request was sent
    case Permanent = 'permanent';              // 404 and other 4xx: do not retry
    case Exhausted = 'exhausted';              // our own retry budget or deadline ran out

    public function isTransient(): bool
    {
        return in_array($this, [self::RateLimited, self::Timeout, self::ServerError], true);
    }
}
