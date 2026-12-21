<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Refresh\AccountGate;
use App\Refresh\AttemptResult;
use App\Refresh\ProfileStore;
use App\Refresh\RefreshDispatcher;
use App\Refresh\Refresher;
use App\Upstream\FailureKind;
use App\Upstream\UpstreamFailure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class FailureHandlingTest extends TestCase
{
    use RefreshDatabase;

    private function attempt(Profile $profile, array $log = []): AttemptResult
    {
        return app(Refresher::class)->attempt($profile->id, app(ProfileStore::class)->claim($profile->id), $log);
    }

    /** Minutes from now until the profile may be queued again. */
    private function waitMinutes(Profile $profile): float
    {
        return now()->diffInSeconds($profile->fresh()->next_refresh_at) / 60;
    }

    public function test_a_profile_that_keeps_failing_permanently_is_tried_less_and_less_often(): void
    {
        $this->freezeSecond();
        Http::fake(['*' => Http::response('', 404)]);
        $profile = $this->profile();

        foreach ([[60, 90], [120, 180], [240, 360]] as $cycle => [$from, $to]) {
            $this->attempt($profile);

            $this->assertSame($cycle + 1, $profile->fresh()->failed_cycles);
            $this->assertGreaterThanOrEqual($from, $this->waitMinutes($profile));
            $this->assertLessThanOrEqual($to, $this->waitMinutes($profile));
        }

        // However long it has been failing, a deleted profile is still looked at about once a week.
        $profile->update(['failed_cycles' => 40]);
        $this->attempt($profile);
        $this->assertGreaterThanOrEqual(168 * 60, $this->waitMinutes($profile));
        $this->assertLessThanOrEqual(252 * 60, $this->waitMinutes($profile));
    }

    #[TestWith([120_000, 24])]
    #[TestWith([50, 72])]
    public function test_other_failures_never_wait_longer_than_the_normal_refresh_interval(int $likes, int $hours): void
    {
        $this->freezeSecond();
        config(['refresh.max_calls' => 1]);
        Http::fake(['*' => Http::response('', 500)]);
        $profile = $this->profile(['likes' => $likes, 'failed_cycles' => 40]);

        $this->assertSame(FailureKind::ServerError, $this->attempt($profile)->failure->kind);

        $this->assertGreaterThanOrEqual($hours * 60, $this->waitMinutes($profile));
        $this->assertLessThanOrEqual($hours * 90, $this->waitMinutes($profile));
    }

    public function test_a_success_ends_the_run_of_failed_cycles(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);
        $profile = $this->profile(['failed_cycles' => 5, 'consecutive_failures' => 9]);

        $this->assertSame('refreshed', $this->attempt($profile)->outcome);
        $this->assertSame([0, 0], [$profile->fresh()->failed_cycles, $profile->fresh()->consecutive_failures]);
    }

    public function test_the_delay_between_retries_of_one_job_is_random_and_bounded(): void
    {
        config(['refresh.retry_base_seconds' => 60]);
        Http::fake(['*' => Http::response('', 500)]);
        $delays = [];

        foreach (range(1, 20) as $i) {
            $delays[] = $this->attempt($this->profile(['username' => "p{$i}"]))->retryInSeconds;
        }

        $this->assertGreaterThanOrEqual(1, min($delays));
        $this->assertLessThanOrEqual(60, max($delays));
        $this->assertGreaterThan(5, count(array_unique($delays)), 'retries of different jobs must not line up');
    }

    public function test_the_call_budget_is_enforced_by_the_database_even_if_no_failure_was_recorded(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);
        $profile = $this->profile();
        $token = app(ProfileStore::class)->claim($profile->id);

        // Six workers died during their call: the calls were spent, but nothing else was written.
        $profile->update(['refresh_calls' => config('refresh.max_calls')]);
        $result = app(Refresher::class)->attempt($profile->id, $token);

        $this->assertSame(FailureKind::Exhausted, $result->failure->kind);
        Http::assertNothingSent();
        $this->assertSame([120000, null], [$profile->fresh()->likes, $profile->fresh()->refresh_token]);
    }

    public function test_a_failure_reported_late_does_not_touch_a_newer_cycle(): void
    {
        $profile = $this->profile();
        $store = app(ProfileStore::class);
        $old = $store->claim($profile->id);
        $profile->update(['refresh_token' => 'newer-cycle']);

        $store->recordFailure($profile->id, $old, new UpstreamFailure(FailureKind::ServerError, 'late'), final: true);

        $after = $profile->fresh();
        $this->assertSame(['newer-cycle', null, 0], [$after->refresh_token, $after->last_failure_kind, $after->failed_cycles]);
    }

    public function test_a_profile_is_not_left_pending_when_the_job_cannot_be_pushed(): void
    {
        $profile = $this->profile();
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('redis is down'));

        try {
            app(RefreshDispatcher::class)->request($profile);
            $this->fail('the error was hidden');
        } catch (RuntimeException $e) {
            $this->assertSame('redis is down', $e->getMessage());
        }

        $this->assertNull($profile->fresh()->refresh_token);
    }

    public function test_an_account_gets_all_its_slots_back_after_its_first_success(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);
        $profile = $this->profile();
        $gate = app(AccountGate::class);
        $second = fn () => $gate->withSlot($profile->account_id, fn () => null);

        $this->travel($gate->rateLimited($profile->account_id, null) + 1)->milliseconds();
        $gate->withSlot($profile->account_id, function () use ($second) {
            $this->assertFalse($second(), 'one probe at a time after a limit');
        });

        $this->assertSame('refreshed', $this->attempt($profile)->outcome);

        $gate->withSlot($profile->account_id, function () use ($second) {
            $this->assertTrue($second(), 'back to two slots');
        });
    }

    public function test_a_job_that_finds_every_slot_taken_goes_back_briefly_without_calling_upstream(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);
        $profile = $this->profile();
        $token = app(ProfileStore::class)->claim($profile->id);
        $gate = app(AccountGate::class);
        $results = [];

        // Both of the account's slots are taken by other workers.
        $whileBusy = function () use ($profile, $token, &$results) {
            foreach (range(1, 20) as $i) {
                $results[] = app(Refresher::class)->attempt($profile->id, $token);
            }
        };
        $gate->withSlot($profile->account_id, function () use ($gate, $profile, $whileBusy) {
            $gate->withSlot($profile->account_id, $whileBusy);
        });

        Http::assertNothingSent();
        $this->assertSame(['account_busy'], array_values(array_unique(array_column($results, 'outcome'))));
        $this->assertGreaterThanOrEqual(1, min(array_column($results, 'retryInSeconds')));
        $this->assertLessThanOrEqual(3, max(array_column($results, 'retryInSeconds')));
        $this->assertSame(0, $profile->fresh()->refresh_calls, 'waiting for a slot does not use up the call budget');
    }
}
