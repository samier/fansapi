<?php

namespace App\Providers;

use App\Refresh\ProfileRefreshed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Incident drill: kill the worker once, after the database commit and before the acknowledgement.
        if ($this->app->environment('workload') && ($username = config('refresh.crash_after_write'))) {
            Event::listen(function (ProfileRefreshed $event) use ($username) {
                if ($event->username === $username && Cache::add("crashed:{$username}", true, 600)) {
                    posix_kill(getmypid(), SIGKILL);
                }
            });
        }
    }
}
