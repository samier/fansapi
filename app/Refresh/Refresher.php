<?php

namespace App\Refresh;

use App\Models\Profile;
use App\Upstream\FailureKind;
use App\Upstream\ProfileClient;
use App\Upstream\UpstreamFailure;
use Illuminate\Support\Facades\Cache;

/** One attempt at one refresh cycle. Used by the queue job and by the synchronous profile:fetch command. */
class Refresher
{
    public function __construct(
        private readonly ProfileClient $client,
        private readonly ProfileStore $store,
        private readonly AccountGate $gate,
    ) {}

    /** @param array<string, mixed> $log ids that identify the job in the logs */
    public function attempt(int $profileId, string $token, array $log = []): AttemptResult
    {
        $profile = Profile::with('account')->find($profileId);
        $log += ['cycle' => $token, 'profile_id' => $profileId];

        if ($profile === null || $profile->refresh_token !== $token) {
            // Redelivered after its work was committed, or replaced by a newer cycle. Nothing to do.
            RefreshLog::write('refresh.superseded', $log);

            return AttemptResult::done('superseded');
        }

        $accountId = $profile->account_id;
        $log += ['account' => $profile->account->name, 'username' => $profile->username];

        if ($paused = $this->gate->pausedForMs($accountId)) {
            // Spread the wake-ups over a window as long as the wait itself.
            $delay = $this->seconds($paused + random_int(0, max(1000, $paused)));

            if ($this->wakesAfterDeadline($profile, $delay)) {
                return $this->postpone($profile, $token, $delay, $log);
            }

            RefreshLog::write('refresh.parked', $log + ['retry_in_s' => $delay]);

            return AttemptResult::retry('parked', $delay);
        }

        // At most one worker per cycle, even if Redis hands the same job out twice.
        $lock = Cache::lock("refresh:{$token}", config('refresh.job_timeout') + 5);
        if (! $lock->get()) {
            RefreshLog::write('refresh.already_running', $log);

            return AttemptResult::retry('already_running', config('refresh.job_timeout'));
        }

        try {
            $result = null;
            $gotSlot = $this->gate->withSlot($accountId, function () use (&$result, $profile, $token, $log) {
                $result = $this->call($profile, $token, $log);
            });
        } finally {
            $lock->release();
        }

        if (! $gotSlot) {
            // Short on purpose. A longer wait was measured: it did not lower the number of requeues and left slots
            // idle. What keeps this traffic down is the scheduler's admission limit (refresh.account.max_pending).
            $delay = random_int(1, 3);
            RefreshLog::write('refresh.account_busy', $log + ['retry_in_s' => $delay], 'debug');

            return AttemptResult::retry('account_busy', $delay);
        }

        return $result;
    }

    private function call(Profile $profile, string $token, array $log): AttemptResult
    {
        if (! $this->store->spendCall($profile->id, $token)) {
            return $this->giveUp($profile->id, $token, new UpstreamFailure(
                FailureKind::Exhausted, 'retry budget used up'), $log);
        }

        $log['upstream_call'] = $profile->refresh_calls + 1;
        $startedAt = hrtime(true);

        try {
            $snapshot = $this->client->fetch($profile->username);
        } catch (UpstreamFailure $failure) {
            return $this->handleFailure($profile, $token, $failure, $log + ['duration_ms' => $this->since($startedAt)]);
        }

        $this->gate->succeeded($profile->account_id);
        $outcome = $this->store->accept($profile->id, $token, $snapshot);

        RefreshLog::write("refresh.{$outcome}", $log + [
            'duration_ms' => $this->since($startedAt),
            'likes_before' => $profile->likes,
            'likes_received' => $snapshot->likes,
            'revision_before' => $profile->revision,
            'revision_received' => $snapshot->revision,
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ], $outcome === 'stale' ? 'warning' : 'info');

        if ($outcome === 'refreshed') {
            event(new ProfileRefreshed($profile->id, $profile->username));
            $profile->refresh()->searchable(); // query-builder writes do not trigger Scout's model observer
        }

        return AttemptResult::done($outcome);
    }

    private function handleFailure(Profile $profile, string $token, UpstreamFailure $failure, array $log): AttemptResult
    {
        $call = $log['upstream_call'];

        $delayMs = match ($failure->kind) {
            FailureKind::RateLimited => $this->gate->rateLimited($profile->account_id, $failure->retryAfter),
            FailureKind::AccountBlocked => $this->gate->blocked($profile->account_id),
            default => $this->backoffMs($call),
        };

        if (! $failure->kind->isTransient() || $call >= config('refresh.max_calls')) {
            return $this->giveUp($profile->id, $token, $failure, $log);
        }

        $delay = $this->seconds($failure->kind === FailureKind::RateLimited
            ? $delayMs + random_int(0, max(1000, $delayMs))
            : $delayMs);

        $this->store->recordFailure($profile->id, $token, $failure, final: false);

        if ($failure->kind === FailureKind::RateLimited && $this->wakesAfterDeadline($profile, $delay)) {
            return $this->postpone($profile, $token, $delay, $log + ['http_status' => $failure->status]);
        }

        RefreshLog::write('refresh.retry', $log + [
            'kind' => $failure->kind->value, 'http_status' => $failure->status, 'retry_in_s' => $delay,
        ], 'warning');

        return AttemptResult::retry('retry', $delay, $failure);
    }

    public function giveUp(int $profileId, string $token, UpstreamFailure $failure, array $log): AttemptResult
    {
        $this->store->recordFailure($profileId, $token, $failure, final: true);
        RefreshLog::write('refresh.failed', $log + [
            'kind' => $failure->kind->value, 'http_status' => $failure->status, 'reason' => $failure->getMessage(),
        ], 'error');

        return AttemptResult::failed($failure);
    }

    /**
     * The account is paused for longer than this cycle may live. Waiting in the queue would end with the queue
     * failing the job at its deadline, so the cycle ends here and the profile becomes due when the pause is over.
     */
    private function postpone(Profile $profile, string $token, int $delay, array $log): AttemptResult
    {
        $this->store->postpone($profile->id, $token, $delay);
        RefreshLog::write('refresh.postponed', $log + ['retry_in_s' => $delay], 'warning');

        return AttemptResult::done('postponed');
    }

    private function wakesAfterDeadline(Profile $profile, int $delaySeconds): bool
    {
        // refresh_queued_at is set just before the job is pushed, so this deadline is never later than the queue's.
        $deadline = $profile->refresh_queued_at?->copy()->addMinutes(config('refresh.deadline_minutes'));
        $wakesAt = now()->addSeconds($delaySeconds + config('refresh.job_timeout'));

        return $deadline !== null && $wakesAt->greaterThanOrEqualTo($deadline);
    }

    /** Exponential backoff with full jitter. */
    private function backoffMs(int $call): int
    {
        $ceiling = min(config('refresh.retry_max_seconds'), config('refresh.retry_base_seconds') * 2 ** ($call - 1));

        return random_int(1000, max(1000, $ceiling * 1000));
    }

    private function seconds(int $ms): int
    {
        return (int) ceil($ms / 1000);
    }

    private function since(int $hrtime): int
    {
        return intdiv(hrtime(true) - $hrtime, 1_000_000);
    }
}
