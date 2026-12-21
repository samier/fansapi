<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Refresh\AccountGate;
use App\Refresh\ProfileStore;
use App\Refresh\RefreshDispatcher;
use App\Upstream\ProfileSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    #[TestWith([99_999, 72])]
    #[TestWith([100_000, 72])]
    #[TestWith([100_001, 24])]
    public function test_refresh_interval_depends_on_likes(int $likes, int $hours): void
    {
        $this->freezeSecond();
        $profile = $this->profile();
        app(ProfileStore::class)->accept($profile->id, 'token', new ProfileSnapshot($likes, 11));

        $this->assertEquals(now()->addHours($hours), $profile->fresh()->next_refresh_at);

        $this->travel($hours * 3600 - 1)->seconds();
        $this->assertSame(0, app(RefreshDispatcher::class)->scheduleDue());
        $this->travel(1)->seconds();
        $this->assertSame(1, app(RefreshDispatcher::class)->scheduleDue());
    }

    public function test_pending_work_is_not_scheduled_twice(): void
    {
        $profile = $this->profile();
        $dispatcher = app(RefreshDispatcher::class);

        $this->assertSame(1, $dispatcher->scheduleDue());
        $this->assertSame(0, $dispatcher->scheduleDue());
        $this->assertFalse($dispatcher->request($profile));
        Queue::assertPushed(RefreshProfile::class, 1);

        // If the job was lost with Redis, the claim expires and the profile is picked up again.
        $this->travel(config('refresh.claim_ttl_minutes') + 1)->minutes();
        $this->assertSame(1, $dispatcher->scheduleDue());
    }

    public function test_a_huge_or_paused_account_gets_bounded_room_in_the_queue(): void
    {
        config(['refresh.account.max_pending' => 2]);
        foreach (range(1, 5) as $i) {
            $this->profile(['account' => 'busy', 'username' => "busy{$i}"]);
        }
        $quiet = $this->profile(['account' => 'quiet', 'username' => 'quiet1']);

        $this->assertSame(3, app(RefreshDispatcher::class)->scheduleDue());

        app(AccountGate::class)->rateLimited($quiet->account_id, null);
        Profile::query()->update(['refresh_token' => null]);
        $this->assertSame(2, app(RefreshDispatcher::class)->scheduleDue(), 'the paused account is skipped');
    }

    public function test_registering_the_same_profile_twice_creates_one_row(): void
    {
        $store = app(ProfileStore::class);
        $a = $store->register('acme', 'https://onlyfans.com/Madison420Ivy');
        $b = $store->register('acme', '@madison420ivy');

        $this->assertSame($a->id, $b->id);
        $this->assertNull($a->likes, 'never fetched is not the same as zero likes');
    }

    public function test_a_profile_keeps_its_first_account_and_no_empty_account_is_created(): void
    {
        $first = app(ProfileStore::class)->register('acme', 'creator');

        $this->artisan('profile:fetch', ['profile' => 'creator', '--account' => 'other', '--queue' => true])
            ->expectsOutputToContain('already belongs to account "acme"')
            ->assertSuccessful();

        $this->assertSame($first->account_id, Profile::where('username', 'creator')->sole()->account_id);
        $this->assertSame(['acme'], Account::pluck('name')->all());
    }
}
