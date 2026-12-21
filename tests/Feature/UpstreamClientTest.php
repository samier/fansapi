<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Refresh\AccountGate;
use App\Refresh\AttemptResult;
use App\Refresh\ProfileStore;
use App\Refresh\Refresher;
use App\Upstream\CappedStream;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** How transport-level trouble is classified. bin/http-checks.sh repeats the important cases over a real socket. */
class UpstreamClientTest extends TestCase
{
    use RefreshDatabase;

    private function attempt(Profile $profile): AttemptResult
    {
        return app(Refresher::class)->attempt($profile->id, app(ProfileStore::class)->claim($profile->id));
    }

    /**
     * When an error response is cut off mid-body, Laravel throws its RequestException, whose message quotes the body.
     */
    #[TestWith([500, 'server_error', 'retry'])]
    #[TestWith([429, 'rate_limited', 'retry'])]
    #[TestWith([404, 'permanent', 'failed'])]
    public function test_an_error_response_with_a_cut_off_body_is_classified_by_its_status(int $status, string $kind, string $outcome): void
    {
        Http::fake(fn () => throw new RequestException(new Response(new Psr7Response($status, [], 'secret-body-fragment'))));
        $profile = $this->profile();

        $result = $this->attempt($profile);

        $after = $profile->fresh();
        $this->assertSame([$outcome, $kind], [$result->outcome, $after->last_failure_kind]);
        $this->assertSame("upstream returned HTTP {$status}", $after->last_failure_message);
        $this->assertStringNotContainsString('secret-body-fragment', $result->failure->getMessage());
        $this->assertSame([120000, 10], [$after->likes, $after->revision]);
    }

    public function test_the_response_sink_stops_at_its_limit(): void
    {
        $sink = new CappedStream(10);

        $this->assertSame(6, $sink->write('123456'));
        $this->assertFalse($sink->overflowed);
        $this->assertSame(0, $sink->write('78901'), 'a short write makes curl drop the connection');
        $this->assertTrue($sink->overflowed);
        $this->assertSame('123456', (string) $sink);
    }

    public function test_retry_after_given_as_a_date_is_respected(): void
    {
        $this->freezeSecond();
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => now()->addSeconds(120)->toRfc7231String()])]);
        $profile = $this->profile();

        $result = $this->attempt($profile);

        $this->assertGreaterThanOrEqual(120, $result->retryInSeconds);
        $this->assertGreaterThanOrEqual(120_000, app(AccountGate::class)->pausedForMs($profile->account_id));
    }

    /** strtotime() would read each of these as a time; "-5" used to pause the account for an hour. */
    #[TestWith(['-5'])]
    #[TestWith(['+1 week'])]
    #[TestWith(['tomorrow'])]
    #[TestWith(['1.5'])]
    #[TestWith(['Mon, 30 Feb 2026 10:00:00 GMT'])]
    public function test_a_malformed_retry_after_is_treated_as_absent(string $header): void
    {
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => $header])]);
        $profile = $this->profile();

        $this->attempt($profile);

        $base = (int) (config('refresh.account.pause_base_seconds') * 1000);
        $paused = app(AccountGate::class)->pausedForMs($profile->account_id);
        $this->assertGreaterThan(0, $paused, 'a 429 still pauses the account');
        $this->assertLessThanOrEqual($base, $paused, 'with the first random pause, not a time read from the header');
        $this->assertSame('rate_limited', $profile->fresh()->last_failure_kind);
    }

    public function test_a_408_is_retried_like_a_server_error(): void
    {
        Http::fake(['*' => Http::response('', 408)]);
        $profile = $this->profile();

        $this->assertSame('retry', $this->attempt($profile)->outcome);
        $this->assertSame('server_error', $profile->fresh()->last_failure_kind);
    }

    public function test_a_rejected_key_fails_the_profile_and_pauses_the_whole_account(): void
    {
        Http::fake(['*' => Http::response('', 401)]);
        $first = $this->profile(['username' => 'first']);
        $second = $this->profile(['username' => 'second']);

        $this->assertSame('failed', $this->attempt($first)->outcome);
        $this->assertGreaterThan(890_000, app(AccountGate::class)->pausedForMs($first->account_id));

        $this->assertSame('parked', $this->attempt($second)->outcome);
        Http::assertSentCount(1);
    }
}
