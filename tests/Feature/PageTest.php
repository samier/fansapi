<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PageTest extends TestCase
{
    use RefreshDatabase;

    public function test_profiles_can_be_listed_searched_and_queued(): void
    {
        Queue::fake();
        $this->profile(['username' => 'alice', 'name' => '<script>x</script>']);
        $this->profile(['username' => 'bob', 'name' => 'Bob']);

        $this->get('/')->assertOk()->assertSee('@alice')->assertSee('@bob')->assertDontSee('<script>x', false);
        $this->get('/?q=bob')->assertOk()->assertSee('@bob')->assertDontSee('@alice');

        $this->post('/refresh', ['profile' => 'https://onlyfans.com/alice'])->assertRedirect('/')->assertSessionHas('status');
        $this->post('/refresh', ['profile' => 'http://evil.test/../x'])->assertSessionHasErrors('profile');
        Queue::assertPushed(RefreshProfile::class, 1);
    }
}
