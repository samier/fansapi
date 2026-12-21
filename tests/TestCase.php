<?php

namespace Tests;

use App\Models\Profile;
use App\Refresh\ProfileStore;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function fixture(string $name): string
    {
        return file_get_contents(__DIR__."/Fixtures/{$name}.json");
    }

    /** A profile whose last valid data is likes 120,000 at revision 10, last refreshed three days ago. */
    protected function profile(array $attributes = []): Profile
    {
        $profile = app(ProfileStore::class)->register($attributes['account'] ?? 'acme', $attributes['username'] ?? 'creator');
        unset($attributes['account'], $attributes['username']);

        $profile->update($attributes + [
            'likes' => 120000,
            'revision' => 10,
            'name' => 'Last valid name',
            'last_success_at' => now()->subDays(3)->startOfSecond(),
            'next_refresh_at' => now()->subHour(),
        ]);

        return $profile->fresh();
    }
}
