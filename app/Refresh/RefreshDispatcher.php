<?php

namespace App\Refresh;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Throwable;

class RefreshDispatcher
{
    public function __construct(
        private readonly ProfileStore $store,
        private readonly AccountGate $gate,
    ) {}

    /** @return bool false if a refresh of this profile is already pending */
    public function request(Profile $profile): bool
    {
        if (($token = $this->store->claim($profile->id)) === null) {
            return false;
        }

        try {
            dispatch(new RefreshProfile($profile->account_id, $profile->id, $token));
        } catch (Throwable $e) {
            $this->store->releaseClaim($profile->id, $token); // Redis is down: leave the profile schedulable
            throw $e;
        }

        return true;
    }

    /**
     * Queue due profiles, per account. The backlog stays in the database: each account gets a bounded number of
     * pending jobs and a paused account gets none, so a huge account cannot flood Redis.
     */
    public function scheduleDue(): int
    {
        $queued = 0;

        foreach (Account::query()->lazyById() as $account) {
            if ($this->gate->pausedForMs($account->id) > 0) {
                continue;
            }

            $pending = Profile::where('account_id', $account->id)->whereNotNull('refresh_token')
                ->where('refresh_queued_at', '>=', now()->subMinutes(config('refresh.claim_ttl_minutes')))->count();
            $room = config('refresh.account.max_pending') - $pending;

            if ($room <= 0) {
                continue;
            }

            Profile::where('account_id', $account->id)
                ->where(fn ($q) => $q->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('refresh_token')
                    ->orWhere('refresh_queued_at', '<', now()->subMinutes(config('refresh.claim_ttl_minutes'))))
                ->orderBy('next_refresh_at')
                ->limit($room)
                ->get(['id', 'account_id'])
                ->each(function (Profile $profile) use (&$queued) {
                    $queued += (int) $this->request($profile);
                });
        }

        return $queued;
    }
}
