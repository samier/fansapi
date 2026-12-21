<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use App\Refresh\ProfileStore;
use App\Upstream\FailureKind;
use App\Upstream\UpstreamFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** What the job tells the queue to do. The other tests call the Refresher directly and never see this part. */
class QueueJobTest extends TestCase
{
    use RefreshDatabase;

    private function job(Profile $profile): RefreshProfile
    {
        $token = app(ProfileStore::class)->claim($profile->id);

        return (new RefreshProfile($profile->account_id, $profile->id, $token))->withFakeQueueInteractions();
    }

    private function handle(RefreshProfile $job): RefreshProfile
    {
        app()->call([$job, 'handle']);

        return $job;
    }

    public function test_a_server_error_puts_the_job_back_with_a_delay_and_does_not_fail_it(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $job = $this->handle($this->job($this->profile()));

        $job->assertReleased();
        $job->assertNotFailed();
        $this->assertGreaterThanOrEqual(1, $job->job->releaseDelay);
        $this->assertLessThanOrEqual(config('refresh.retry_base_seconds'), $job->job->releaseDelay);
    }

    public function test_a_permanent_error_fails_the_job_and_does_not_put_it_back(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $job = $this->handle($this->job($this->profile()));

        $job->assertFailed();
        $job->assertNotReleased();
    }

    public function test_a_refresh_that_worked_neither_fails_nor_goes_back(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);

        $job = $this->handle($this->job($this->profile()));

        $job->assertNotFailed();
        $job->assertNotReleased();
    }

    public function test_the_job_has_a_deadline_a_timeout_and_tags(): void
    {
        $this->freezeSecond();
        $profile = $this->profile();
        $job = $this->job($profile);

        $this->assertEquals(now()->addMinutes(config('refresh.deadline_minutes')), $job->retryUntil());
        $this->assertSame(config('refresh.job_timeout'), $job->timeout);
        $this->assertSame(["account:{$profile->account_id}", "profile:{$profile->id}"], $job->tags());
    }

    public function test_a_job_ended_by_the_queue_is_recorded_as_a_failure_and_keeps_the_data(): void
    {
        $profile = $this->profile();
        $job = $this->job($profile);

        // What the framework calls when the deadline has passed or the job threw too often.
        $job->failed(new MaxAttemptsExceededException('too many attempts'));

        $after = $profile->fresh();
        $this->assertSame(['failed', 'exhausted', null], [$after->last_attempt_outcome, $after->last_failure_kind, $after->refresh_token]);
        $this->assertSame([120000, 10], [$after->likes, $after->revision]);
        $this->assertTrue($after->next_refresh_at->isFuture());
    }

    public function test_the_failed_hook_does_not_count_an_upstream_failure_twice_or_touch_a_success(): void
    {
        Http::fake(['*/gone' => Http::response('', 404), '*' => Http::response($this->fixture('nested-rev11'))]);

        $gone = $this->profile(['username' => 'gone']);
        $job = $this->handle($this->job($gone));
        $job->failed(new UpstreamFailure(FailureKind::Permanent, 'upstream returned HTTP 404', 404));
        $this->assertSame([1, 1], [$gone->fresh()->consecutive_failures, $gone->fresh()->failed_cycles]);

        $fine = $this->profile(['username' => 'fine']);
        $job = $this->handle($this->job($fine));
        $stored = $fine->fresh()->getAttributes();
        $job->failed(new RuntimeException('a late failure for a cycle that already finished'));
        $this->assertSame($stored, $fine->fresh()->getAttributes());
    }

    public function test_a_rate_limit_longer_than_the_deadline_postpones_the_work_instead_of_failing_it(): void
    {
        $this->freezeSecond();
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => '3600'])]);
        $first = $this->profile(['username' => 'first']);
        $second = $this->profile(['username' => 'second']);

        // The job that meets the limit, then one that finds the account already paused.
        foreach ([$first, $second] as $profile) {
            $job = $this->handle($this->job($profile));
            $job->assertNotFailed();
            $job->assertNotReleased();

            $after = $profile->fresh();
            $this->assertSame(['postponed', null, 0], [$after->last_attempt_outcome, $after->refresh_token, $after->failed_cycles]);
            $this->assertSame([120000, 10], [$after->likes, $after->revision]);
            $this->assertTrue($after->next_refresh_at->between(now()->addSeconds(3600), now()->addSeconds(7300)), 'due when the pause ends');
        }

        Http::assertSentCount(1);
        $this->assertSame('rate_limited', $first->fresh()->last_failure_kind);
        $this->assertSame([null, 0], [$second->fresh()->last_failure_kind, $second->fresh()->refresh_calls], 'it never called upstream, so it has no failure');
    }

    public function test_a_short_pause_still_waits_in_the_queue(): void
    {
        Http::fake(['*' => Http::response('', 429)]);
        $first = $this->profile(['username' => 'first']);
        $second = $this->profile(['username' => 'second']);

        foreach ([$first, $second] as $profile) {
            $job = $this->handle($this->job($profile));
            $job->assertReleased();
            $job->assertNotFailed();
            $this->assertGreaterThanOrEqual(7, $job->job->releaseDelay, 'not before the pause ends');
            $this->assertNotNull($profile->fresh()->refresh_token, 'still pending');
        }

        Http::assertSentCount(1);
    }
}
