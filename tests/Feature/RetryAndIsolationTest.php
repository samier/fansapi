<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Refresh\AccountGate;
use App\Refresh\AttemptResult;
use App\Refresh\ProfileStore;
use App\Refresh\Refresher;
use App\Upstream\FailureKind;
use App\Upstream\ProfileSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RetryAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function claim(Profile $profile): string
    {
        return app(ProfileStore::class)->claim($profile->id);
    }

    private function attempt(Profile $profile, string $token): AttemptResult
    {
        return app(Refresher::class)->attempt($profile->id, $token);
    }

    public function test_a_rate_limited_account_waits_while_another_account_continues_and_then_recovers(): void
    {
        $limited = true;
        Http::fake(function ($request) use (&$limited) {
            return str_contains($request->url(), 'busy') && $limited
                ? Http::response('', 429)
                : Http::response(['profile' => ['likes' => 121000], 'revision' => 11]);
        });

        $busy = [$this->profile(['account' => 'busy', 'username' => 'busy1']), $this->profile(['account' => 'busy', 'username' => 'busy2'])];
        $quiet = $this->profile(['account' => 'quiet', 'username' => 'quiet1']);
        $tokens = array_map($this->claim(...), $busy);

        $this->assertSame('retry', $this->attempt($busy[0], $tokens[0])->outcome);
        $this->assertSame('parked', $this->attempt($busy[1], $tokens[1])->outcome);
        Http::assertSentCount(1); // the second job learned about the limit without another request

        $this->assertSame('refreshed', $this->attempt($quiet, $this->claim($quiet))->outcome);

        $limited = false;
        $this->travel(config('refresh.account.pause_max_seconds'))->seconds();

        foreach ($busy as $i => $profile) {
            $this->assertSame('refreshed', $this->attempt($profile, $tokens[$i])->outcome);
            $this->assertSame(121000, $profile->fresh()->likes);
        }
    }

    public function test_the_pause_is_random_grows_and_is_capped(): void
    {
        $gate = app(AccountGate::class);
        $delays = [];

        for ($account = 1; $account <= 20; $account++) {
            $delays[] = $delay = $gate->rateLimited($account, null);
            $this->assertGreaterThanOrEqual(7_500, $delay);
            $this->assertLessThanOrEqual(15_000, $delay);
        }
        $this->assertGreaterThan(10, count(array_unique($delays)));

        for ($strike = 0; $strike < 12; $strike++) {
            $delay = $gate->rateLimited(99, null);
            $this->travel($delay + 1)->milliseconds();
        }
        $this->assertGreaterThanOrEqual(300_000, $delay);
        $this->assertLessThanOrEqual(600_000, $delay);
    }

    public function test_retry_after_is_respected_when_upstream_sends_it(): void
    {
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => '120'])]);
        $profile = $this->profile();

        $result = $this->attempt($profile, $this->claim($profile));

        $this->assertGreaterThanOrEqual(120, $result->retryInSeconds);
        $this->assertGreaterThan(119_000, app(AccountGate::class)->pausedForMs($profile->account_id));
    }

    public function test_an_account_cannot_hold_every_worker_and_probes_alone_after_a_limit(): void
    {
        $gate = app(AccountGate::class);
        $third = $other = null;

        $gate->withSlot(1, function () use ($gate, &$third, &$other) {
            $gate->withSlot(1, function () use ($gate, &$third, &$other) {
                $third = $gate->withSlot(1, fn () => null);
                $other = $gate->withSlot(2, fn () => null);
            });
        });
        $this->assertFalse($third);
        $this->assertTrue($other);

        $this->travel($gate->rateLimited(1, null) + 1)->milliseconds();
        $second = null;
        $gate->withSlot(1, function () use ($gate, &$second) {
            $second = $gate->withSlot(1, fn () => null);
        });
        $this->assertFalse($second, 'only one probe may run until a call succeeds');
    }

    public function test_server_errors_are_retried_up_to_the_budget_then_fail_without_touching_data(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        $profile = $this->profile();
        $token = $this->claim($profile);

        for ($call = 1; $call < config('refresh.max_calls'); $call++) {
            $this->assertSame('retry', $this->attempt($profile, $token)->outcome);
            $this->assertSame(0, app(AccountGate::class)->pausedForMs($profile->account_id), 'a 500 is not an account problem');
        }

        $this->assertSame(FailureKind::ServerError, $this->attempt($profile, $token)->failure->kind);
        Http::assertSentCount(config('refresh.max_calls'));

        $after = $profile->fresh();
        $this->assertSame([120000, 'failed', null], [$after->likes, $after->last_attempt_outcome, $after->refresh_token]);
        $this->assertTrue($after->next_refresh_at->isFuture(), 'cools down instead of being rescheduled at once');
    }

    public function test_permanent_and_invalid_responses_are_not_retried(): void
    {
        Http::fake(['*/gone' => Http::response('', 404), '*/changed' => Http::response(['data' => ['new' => 'shape']])]);

        foreach (['gone' => FailureKind::Permanent, 'changed' => FailureKind::InvalidResponse] as $username => $kind) {
            $profile = $this->profile(['username' => $username]);
            $result = $this->attempt($profile, $this->claim($profile));
            $this->assertNull($result->retryInSeconds);
            $this->assertSame($kind, $result->failure->kind);
        }
    }

    public function test_replay_after_the_database_write_makes_no_call_and_changes_nothing(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);
        $profile = $this->profile();
        $token = $this->claim($profile);

        $this->assertSame('refreshed', $this->attempt($profile, $token)->outcome);
        $stored = $profile->fresh()->getAttributes();

        // The worker died before acknowledging, so Redis delivers the same payload again.
        $this->travel(90)->seconds();
        $this->assertSame('superseded', $this->attempt($profile, $token)->outcome);

        Http::assertSentCount(1);
        $this->assertSame($stored, $profile->fresh()->getAttributes());
        $this->assertSame(1, Profile::count());
    }

    public function test_a_row_damaged_by_the_broken_handler_is_repaired_by_the_same_revision(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);
        $profile = $this->profile(['likes' => 0, 'revision' => 11]);

        $this->assertSame('unchanged', $this->attempt($profile, $this->claim($profile))->outcome);
        $this->assertSame([121000, 11], [$profile->fresh()->likes, $profile->fresh()->revision]);
    }

    public function test_a_second_worker_does_not_run_the_same_cycle_but_takes_over_after_a_crash(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);
        $profile = $this->profile();
        $token = $this->claim($profile);

        // First worker holds the cycle lock and is then killed without releasing it.
        Cache::lock("refresh:{$token}", config('refresh.job_timeout') + 5)->get();
        $this->assertSame('already_running', $this->attempt($profile, $token)->outcome);
        Http::assertNothingSent();

        $this->travel(config('queue.connections.redis.retry_after'))->seconds();
        $this->assertSame('refreshed', $this->attempt($profile, $token)->outcome);
    }

    public function test_a_response_overtaken_while_in_flight_is_ignored(): void
    {
        $profile = $this->profile();
        $store = app(ProfileStore::class);
        Http::fake(function () use ($store, $profile) {
            // Another worker commits revision 12 while this request is still waiting for revision 11.
            $store->accept($profile->id, 'other-token', new ProfileSnapshot(122000, 12));

            return Http::response($this->fixture('nested-rev11'));
        });

        $this->assertSame('stale', $this->attempt($profile, $this->claim($profile))->outcome);
        $this->assertSame([122000, 12], [$profile->fresh()->likes, $profile->fresh()->revision]);
    }

    public function test_logs_identify_the_attempt_and_contain_no_secret(): void
    {
        $file = storage_path('logs/testing.log');
        @unlink($file);
        Http::fake(['*' => Http::sequence()->push('', 500)->push('{"error":"bad key test-key-must-not-be-logged"}', 401)]);
        $profile = $this->profile();
        $token = $this->claim($profile);
        $this->attempt($profile, $token);
        $this->attempt($profile, $token);

        $log = file_get_contents($file);
        $lines = array_map(fn ($line) => json_decode($line, true), explode("\n", trim($log)));

        $this->assertSame(['refresh.retry', 'refresh.failed'], array_column($lines, 'message'));
        foreach ($lines as $i => $line) {
            $this->assertSame(['acme', $profile->id, $token, $i + 1], [
                $line['context']['account'], $line['context']['profile_id'], $line['context']['cycle'], $line['context']['upstream_call'],
            ]);
        }
        $this->assertStringNotContainsString('test-key-must-not-be-logged', $log);
    }

    public function test_timeouts_are_nested_so_redis_never_redelivers_a_live_job(): void
    {
        $supervisorTimeout = config('horizon.defaults.supervisor-refresh.timeout');

        $this->assertLessThan(config('refresh.job_timeout'), config('refresh.http_timeout'));
        $this->assertLessThan($supervisorTimeout, config('refresh.job_timeout'));
        $this->assertLessThan(config('queue.connections.redis.retry_after'), $supervisorTimeout);
        $this->assertLessThan(config('queue.connections.redis.retry_after'), config('refresh.job_timeout') + 5, 'crash locks expire before redelivery');
        $this->assertLessThan(config('refresh.claim_ttl_minutes'), config('refresh.deadline_minutes'));
        $this->assertLessThan(config('horizon.environments.production.supervisor-refresh.maxProcesses'), config('refresh.account.concurrency'));
    }
}
