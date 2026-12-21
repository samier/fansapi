<?php

namespace App\Refresh;

use App\Models\Account;
use App\Models\Profile;
use App\Upstream\FailureKind;
use App\Upstream\ProfileSnapshot;
use App\Upstream\UpstreamFailure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Every write to a profile. Each rule is a condition inside the UPDATE itself, so it holds when two workers race;
 * nothing here reads a value in PHP and then trusts it for a write.
 */
class ProfileStore
{
    public function register(string $account, string $usernameOrUrl): Profile
    {
        $username = self::normalise($usernameOrUrl);
        $now = now();

        // A username has one owner. Asking for it under another account returns the existing profile and must not
        // leave an empty account behind.
        if ($existing = Profile::where('username', $username)->first()) {
            return $existing;
        }

        Account::query()->insertOrIgnore(['name' => $account, 'created_at' => $now, 'updated_at' => $now]);
        Profile::query()->insertOrIgnore([
            'account_id' => Account::where('name', $account)->value('id'),
            'username' => $username,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Profile::where('username', $username)->firstOrFail();
    }

    public static function normalise(string $value): string
    {
        $value = preg_replace('#^(https?://)?(www\.)?onlyfans\.com/#i', '', trim($value));
        $value = strtolower(ltrim(rtrim($value, '/'), '@'));

        if (! preg_match('/^[a-z0-9][a-z0-9._-]{0,49}$/', $value)) {
            throw new InvalidArgumentException('That is not a valid profile name.');
        }

        return $value;
    }

    /** Mark a refresh as pending. Returns null if one already is, which is how duplicate scheduling is avoided. */
    public function claim(int $profileId): ?string
    {
        $token = (string) Str::uuid();

        $claimed = $this->profile($profileId)
            ->where(fn (Builder $q) => $q->whereNull('refresh_token')
                ->orWhere('refresh_queued_at', '<', now()->subMinutes(config('refresh.claim_ttl_minutes'))))
            ->update(['refresh_token' => $token, 'refresh_queued_at' => now(), 'refresh_calls' => 0]);

        return $claimed ? $token : null;
    }

    public function releaseClaim(int $profileId, string $token): void
    {
        $this->profile($profileId)->where('refresh_token', $token)
            ->update(['refresh_token' => null, 'refresh_queued_at' => null]);
    }

    /**
     * Spend one upstream call from the cycle's budget. It is spent before the call, so a worker that dies during
     * the call has still used it and a job that always kills its worker cannot loop forever.
     */
    public function spendCall(int $profileId, string $token): bool
    {
        return $this->profile($profileId)->where('refresh_token', $token)
            ->where('refresh_calls', '<', config('refresh.max_calls'))
            ->update(['refresh_calls' => DB::raw('refresh_calls + 1'), 'last_attempt_at' => now()]) === 1;
    }

    /** @return string refreshed | unchanged | stale */
    public function accept(int $profileId, string $token, ProfileSnapshot $snapshot): string
    {
        // The data and the end of the cycle commit together. A redelivered job then finds its token gone.
        return DB::transaction(function () use ($profileId, $token, $snapshot) {
            $now = now();
            $success = [
                'last_success_at' => $now,
                'next_refresh_at' => $now->copy()->addHours(self::refreshEveryHours($snapshot->likes)),
                'consecutive_failures' => 0,
                'failed_cycles' => 0,
                'updated_at' => $now,
            ];

            $data = $snapshot->fields + $success + ['likes' => $snapshot->likes, 'revision' => $snapshot->revision];

            $outcome = 'refreshed';
            $written = $this->profile($profileId)
                ->where(fn (Builder $q) => $q->whereNull('revision')->orWhere('revision', '<', $snapshot->revision))
                ->update($data + ['last_attempt_outcome' => $outcome]);

            if (! $written) {
                // Same revision means same content, so writing it again is harmless. It also repairs rows that the
                // broken handler left with the right revision and the wrong likes.
                $outcome = 'unchanged';
                $written = $this->profile($profileId)->where('revision', $snapshot->revision)
                    ->update($data + ['last_attempt_outcome' => $outcome]);
            }

            if (! $written) {
                $outcome = 'stale';
                $this->profile($profileId)->where('refresh_token', $token)->update([
                    'last_attempt_outcome' => $outcome,
                    'next_refresh_at' => now()->addMinutes(config('refresh.failed_cooldown_minutes')),
                ]);
            }

            $this->releaseClaim($profileId, $token);

            return $outcome;
        });
    }

    /** Record a failed attempt. Profile data, last_success_at and revision are never part of this update. */
    public function recordFailure(int $profileId, string $token, UpstreamFailure $failure, bool $final): void
    {
        // Read only to choose how long to wait. No rule about the data depends on this value.
        $row = $final ? $this->profile($profileId)->first(['failed_cycles', 'likes']) : null;

        // The token condition stops a late failure from hiding a newer cycle's success.
        $this->profile($profileId)->where('refresh_token', $token)->update([
            'last_attempt_outcome' => $final ? 'failed' : 'retrying',
            'last_failure_at' => now(),
            'last_failure_kind' => $failure->kind->value,
            'last_failure_message' => $failure->getMessage(),
            'consecutive_failures' => DB::raw('consecutive_failures + 1'),
        ] + ($final ? [
            'refresh_token' => null,
            'refresh_queued_at' => null,
            'failed_cycles' => DB::raw('failed_cycles + 1'),
            'next_refresh_at' => now()->addSeconds(
                self::cooldownSeconds($failure->kind, (int) ($row->failed_cycles ?? 0), $row->likes ?? null)),
        ] : []));
    }

    /**
     * End the cycle without counting a failure. Used when the account is paused for longer than this cycle may
     * live: the queue would fail a job that wakes after its deadline, although nothing is wrong with the profile.
     */
    public function postpone(int $profileId, string $token, int $seconds): void
    {
        $this->profile($profileId)->where('refresh_token', $token)->update([
            'refresh_token' => null,
            'refresh_queued_at' => null,
            'last_attempt_outcome' => 'postponed',
            'next_refresh_at' => now()->addSeconds($seconds),
        ]);
    }

    /**
     * How long a failed cycle waits before the scheduler may queue the profile again. The wait doubles with each
     * failed cycle in a row, so a profile that keeps failing does not cost a call every hour for ever.
     *
     *  - 404 and other permanent answers: up to failed_cooldown_max_hours (a deleted profile is checked weekly)
     *  - everything else: never longer than the profile's normal 24 or 72 hours, so recovery is not delayed
     *
     * The result is random between the wait and one and a half times the wait.
     */
    public static function cooldownSeconds(FailureKind $kind, int $failedCycles, ?int $likes): int
    {
        $base = config('refresh.failed_cooldown_minutes') * 60;
        $longest = $kind === FailureKind::Permanent
            ? config('refresh.failed_cooldown_max_hours') * 3600
            : self::refreshEveryHours($likes ?? 0) * 3600;

        $wait = (int) min($longest, $base * 2 ** min($failedCycles, 12));

        return random_int($wait, intdiv($wait * 3, 2));
    }

    public static function refreshEveryHours(int $likes): int
    {
        return $likes > config('refresh.popular_above_likes')
            ? config('refresh.popular_every_hours')
            : config('refresh.default_every_hours');
    }

    private function profile(int $id): Builder
    {
        return DB::table('profiles')->where('id', $id);
    }
}
