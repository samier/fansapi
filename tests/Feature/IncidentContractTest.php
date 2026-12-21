<?php

namespace Tests\Feature;

use App\Incident\BrokenRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Profile;
use App\Refresh\ProfileStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What any handler must do with the incident's responses. To see the original failure run the same tests with:
 * REFRESH_HANDLER=broken php artisan test --filter=IncidentContractTest
 */
class IncidentContractTest extends TestCase
{
    use RefreshDatabase;

    private function runHandlerOnce(Profile $profile): Profile
    {
        $job = getenv('REFRESH_HANDLER') === 'broken'
            ? new BrokenRefreshProfile($profile->account_id, $profile->id)
            : new RefreshProfile($profile->account_id, $profile->id, app(ProfileStore::class)->claim($profile->id));

        app()->call([$job->withFakeQueueInteractions(), 'handle']);

        return $profile->fresh();
    }

    public function test_old_format_is_accepted(): void
    {
        Http::fake(['*' => Http::response($this->fixture('flat-rev10'))]);

        $after = $this->runHandlerOnce($this->profile(['likes' => 119000, 'revision' => 9]));

        $this->assertSame([120000, 10], [$after->likes, $after->revision]);
        $this->assertTrue($after->last_success_at->isToday());
    }

    public function test_new_nested_format_is_accepted(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-rev11'))]);

        $after = $this->runHandlerOnce($this->profile());

        $this->assertSame([121000, 11], [$after->likes, $after->revision]);
        $this->assertTrue($after->last_success_at->isToday());
    }

    public function test_explicit_zero_is_valid(): void
    {
        Http::fake(['*' => Http::response($this->fixture('nested-zero-rev12'))]);

        $after = $this->runHandlerOnce($this->profile());

        $this->assertSame([0, 12], [$after->likes, $after->revision]);
        $this->assertTrue($after->last_success_at->isToday());
    }

    public static function untrustworthyResponses(): array
    {
        return [
            '429 without Retry-After' => ['', 429, 'rate_limited'],
            '500 with empty body' => ['', 500, 'server_error'],
            'HTTP 404' => ['{"error":"Not Found"}', 404, 'permanent'],
            'HTTP 401' => ['{"error":"Unauthenticated"}', 401, 'account_blocked'],
            '200 with empty body' => ['', 200, 'invalid_response'],
            '200 with HTML' => ['<html>challenge</html>', 200, 'invalid_response'],
            'JSON null' => ['null', 200, 'invalid_response'],
            'JSON list' => ['[1]', 200, 'invalid_response'],
            'missing likes' => ['{"profile":{"name":"x"},"revision":12}', 200, 'invalid_response'],
            'null likes' => ['{"likes":null,"revision":12}', 200, 'invalid_response'],
            'negative likes' => ['{"likes":-1,"revision":12}', 200, 'invalid_response'],
            'text likes' => ['{"likes":"many","revision":12}', 200, 'invalid_response'],
            'numeric string likes' => ['{"likes":"121000","revision":12}', 200, 'invalid_response'],
            'fractional likes' => ['{"likes":1.5,"revision":12}', 200, 'invalid_response'],
            'boolean likes' => ['{"likes":true,"revision":12}', 200, 'invalid_response'],
            'likes too big for an integer' => ['{"likes":99999999999999999999,"revision":12}', 200, 'invalid_response'],
            'conflicting likes' => ['{"likes":5,"profile":{"likes":121000},"revision":12}', 200, 'invalid_response'],
            'profile is not an object' => ['{"profile":"x","likes":5,"revision":12}', 200, 'invalid_response'],
            'missing revision' => ['{"likes":121000}', 200, 'invalid_response'],
            'another profile' => ['{"profile":{"username":"someone","likes":5},"revision":12}', 200, 'invalid_response'],
        ];
    }

    #[DataProvider('untrustworthyResponses')]
    public function test_a_bad_response_keeps_the_last_valid_data(string $body, int $status, string $kind): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        $before = $this->profile();

        $after = $this->runHandlerOnce($before);

        $this->assertSame([120000, 10, 'Last valid name'], [$after->likes, $after->revision, $after->name]);
        $this->assertEquals($before->last_success_at, $after->last_success_at, 'counted as a successful refresh');
        $this->assertNotNull($after->last_attempt_at);
        $this->assertNotNull($after->last_failure_at);
        $this->assertSame($kind, $after->last_failure_kind);
    }

    public function test_a_timeout_keeps_the_last_valid_data(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for http://secret.test/?key=abc'));
        $before = $this->profile();

        $after = $this->runHandlerOnce($before);

        $this->assertSame([120000, 10], [$after->likes, $after->revision]);
        $this->assertEquals($before->last_success_at, $after->last_success_at);
        $this->assertSame('timeout', $after->last_failure_kind);
        $this->assertStringNotContainsString('secret', $after->last_failure_message);
    }

    public function test_an_older_response_arriving_last_does_not_overwrite_newer_data(): void
    {
        Http::fake(['*' => Http::response($this->fixture('flat-rev10'))]);
        $before = $this->profile(['likes' => 121000, 'revision' => 11]);

        $after = $this->runHandlerOnce($before);

        $this->assertSame([121000, 11], [$after->likes, $after->revision]);
        $this->assertEquals($before->last_success_at, $after->last_success_at, 'a stale answer is not a refresh');
    }
}
