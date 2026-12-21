<?php

namespace App\Refresh;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps one account's trouble inside that account. State is shared by all workers through the cache store.
 *
 *  - pause: after a 429 nobody calls upstream for this account until a randomised time has passed
 *  - slots: an account can hold only a few workers at once, so slow responses cannot take them all
 *  - after a pause only one call at a time is allowed until one succeeds, so recovery is not a stampede
 */
class AccountGate
{
    public function pausedForMs(int $accountId): int
    {
        return max(0, (int) Cache::get($this->key($accountId, 'paused_until'), 0) - now()->getTimestampMs());
    }

    /** @return int milliseconds until the account may be called again */
    public function rateLimited(int $accountId, ?int $retryAfterSeconds): int
    {
        // Several in-flight calls can hit the same limit. Only the first one of a pause escalates it.
        if ($remaining = $this->pausedForMs($accountId)) {
            return $remaining;
        }

        $strikesKey = $this->key($accountId, 'strikes');
        Cache::add($strikesKey, 0, now()->addHour());
        $strikes = (int) Cache::increment($strikesKey);

        $base = (int) (config('refresh.account.pause_base_seconds') * 1000);
        $max = (int) (config('refresh.account.pause_max_seconds') * 1000);

        if ($retryAfterSeconds !== null) {
            // Never earlier than upstream asked, and not all at the same moment.
            return $this->pause($accountId, min($retryAfterSeconds * 1000, 3_600_000) + random_int(0, $base));
        }

        $ceiling = min($max, $base * 2 ** min($strikes - 1, 10));

        return $this->pause($accountId, random_int(intdiv($ceiling, 2), $ceiling));
    }

    public function blocked(int $accountId): int
    {
        return $this->pause($accountId, (int) (config('refresh.account.blocked_pause_seconds') * 1000));
    }

    public function succeeded(int $accountId): void
    {
        Cache::forget($this->key($accountId, 'strikes'));
    }

    /**
     * Run the callback in one of the account's worker slots.
     *
     * @return bool false when every slot is taken
     */
    public function withSlot(int $accountId, Closure $callback): bool
    {
        $recovering = (int) Cache::get($this->key($accountId, 'strikes'), 0) > 0;

        return Cache::funnel($this->key($accountId, 'slots'))
            ->limit($recovering ? 1 : config('refresh.account.concurrency'))
            ->releaseAfter(config('refresh.job_timeout') + 5) // frees the slot of a worker that was killed
            ->block(0)
            ->then(function () use ($callback) {
                $callback();

                return true;
            }, fn () => false);
    }

    private function pause(int $accountId, int $ms): int
    {
        $key = $this->key($accountId, 'paused_until');
        Cache::put($key, now()->getTimestampMs() + $ms, now()->addMilliseconds($ms)->addSeconds(5));

        return $ms;
    }

    private function key(int $accountId, string $name): string
    {
        return "account:{$accountId}:{$name}";
    }
}
