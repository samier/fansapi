<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Upstream\FailureKind;
use App\Upstream\ProfileClient;
use App\Upstream\UpstreamFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** OnlyFansAPI adapter, checked against its documented response shape. Not a test of the real service. */
class LiveProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['refresh.driver' => 'onlyfansapi']);
    }

    public function test_the_command_fetches_and_stores_the_full_profile(): void
    {
        $this->freezeTime();
        Http::fake(['*' => Http::response($this->fixture('onlyfansapi-profile'))]);

        $this->artisan('profile:fetch', ['profile' => 'onlyfans.com/madison420ivy'])->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->url() === 'http://upstream.test/profiles/madison420ivy?fresh=true'
            && $r->hasHeader('Authorization', 'Bearer test-key-must-not-be-logged'));

        $profile = Profile::sole();
        $this->assertSame([123456, 123456, now()->getTimestampMs()], [$profile->likes, $profile->upstream_id, $profile->revision]);
        $this->assertSame([321, 300, 21, null], [$profile->posts_count, $profile->photos_count, $profile->videos_count, $profile->subscribers_count]);
        $this->assertSame('2020-01-02', $profile->joined_at->toDateString());
        $this->assertEquals(9.99, $profile->subscribe_price);
        $this->assertTrue($profile->is_verified);
        $this->assertSame(7, $profile->details['favoritesCount']);
        $this->assertArrayNotHasKey('ofapi_gender', $profile->details);
        $this->assertArrayNotHasKey('canLookStory', $profile->details);
    }

    public function test_missing_likes_or_username_is_rejected(): void
    {
        foreach (['favoritedCount', 'username'] as $field) {
            $json = json_decode($this->fixture('onlyfansapi-profile'), true);
            unset($json['data'][$field]);
            Http::fake(["*/{$field}*" => Http::response($json)]);

            try {
                app(ProfileClient::class)->fetch($field);
                $this->fail("accepted a response without {$field}");
            } catch (UpstreamFailure $e) {
                $this->assertSame(FailureKind::InvalidResponse, $e->kind);
            }
        }
    }

    public function test_absent_optional_fields_keep_their_stored_values(): void
    {
        Http::fake(['*' => Http::response(['data' => ['username' => 'creator', 'favoritedCount' => 5, 'about' => null, 'name' => 42]])]);
        $this->profile(['about' => 'old', 'location' => 'Paris']);

        $this->artisan('profile:fetch', ['profile' => 'creator'])->assertSuccessful();

        $after = Profile::sole();
        $this->assertSame([5, 'Last valid name', 'Paris', null], [$after->likes, $after->name, $after->location, $after->about]);
    }

    public function test_an_unexpected_error_does_not_leave_the_profile_marked_as_pending(): void
    {
        Http::fake(fn () => throw new \RuntimeException('boom'));

        try {
            $this->artisan('profile:fetch', ['profile' => 'creator'])->run();
            $this->fail('the error was hidden');
        } catch (\RuntimeException) {
            $this->assertNull(Profile::sole()->refresh_token);
        }
    }

    public function test_a_missing_key_fails_before_any_request(): void
    {
        config(['refresh.key' => null]);
        $this->artisan('profile:fetch', ['profile' => 'creator'])->expectsOutputToContain('UPSTREAM_API_KEY')->assertFailed();
        Http::assertNothingSent();

        // Adding the key must work at once, so this may not pause the account the way a 401 does.
        config(['refresh.key' => 'k']);
        Http::fake(['*' => Http::response(['data' => ['username' => 'creator', 'favoritedCount' => 5]])]);
        $this->artisan('profile:fetch', ['profile' => 'creator'])->assertSuccessful();
    }
}
