<?php

namespace App\Jobs;

use App\Refresh\Refresher;
use App\Upstream\FailureKind;
use App\Upstream\UpstreamFailure;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Carries ids only. A completed job is not proof of a refresh; last_success_at and the logged outcome are. */
class RefreshProfile implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public int $maxExceptions = 3; // our own bugs and database errors; upstream failures do not throw

    /** @var list<int> */
    public array $backoff = [5, 30];

    public int $queuedAtMs;

    public function __construct(
        public readonly int $accountId,
        public readonly int $profileId,
        public readonly string $token,
    ) {
        $this->timeout = config('refresh.job_timeout');
        $this->queuedAtMs = now()->getTimestampMs();
        $this->onQueue(config('refresh.queue'));
    }

    public function handle(Refresher $refresher): void
    {
        $result = $refresher->attempt($this->profileId, $this->token, $this->logContext() + [
            'age_ms' => now()->getTimestampMs() - $this->queuedAtMs,
        ]);

        if ($result->retryInSeconds !== null) {
            $this->release($result->retryInSeconds);
        } elseif ($result->failure !== null) {
            $this->fail($result->failure); // visible as failed in Horizon
        }
    }

    /**
     * Parking behind a paused account uses up queue attempts, so attempts cannot be the retry limit. The limits are
     * the per-cycle call budget and this deadline. (Laravel ignores $tries when retryUntil is set.)
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(config('refresh.deadline_minutes'));
    }

    /** Also reached when the framework ends the job: deadline passed, or too many exceptions. */
    public function failed(?Throwable $e): void
    {
        if ($e instanceof UpstreamFailure) {
            return; // already recorded by the attempt itself
        }

        app(Refresher::class)->giveUp($this->profileId, $this->token, new UpstreamFailure(
            FailureKind::Exhausted,
            'job ended by the queue: '.($e ? class_basename($e) : 'unknown reason'),
        ), $this->logContext() + ['profile_id' => $this->profileId, 'cycle' => $this->token]);
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ["account:{$this->accountId}", "profile:{$this->profileId}"];
    }

    private function logContext(): array
    {
        return ['job_id' => $this->job?->uuid(), 'queue_attempt' => $this->job?->attempts()];
    }
}
