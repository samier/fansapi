<?php

namespace App\Incident;

use App\Refresh\RefreshLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * THE BUG, kept on purpose so the incident can be replayed. Never dispatched outside tests and workload:run.
 *
 * It reads likes from the top level, turns a missing value into 0 and calls every response a success.
 */
class BrokenRefreshProfile implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $accountId, public readonly int $profileId)
    {
        $this->onQueue(config('refresh.queue'));
    }

    public function handle(): void
    {
        $profile = DB::table('profiles')->find($this->profileId);
        $json = Http::timeout(config('refresh.http_timeout'))
            ->get(config('refresh.url').'/profiles/'.$profile->username)
            ->json();

        $likes = $json['likes'] ?? 0;

        DB::table('profiles')->where('id', $this->profileId)->update([
            'likes' => $likes,
            'revision' => $json['revision'] ?? $profile->revision,
            'last_attempt_at' => now(),
            'last_success_at' => now(),
            'last_attempt_outcome' => 'refreshed',
        ]);

        RefreshLog::write('broken.refreshed', [
            'job_id' => $this->job?->uuid(), 'profile_id' => $this->profileId, 'username' => $profile->username,
            'likes_before' => $profile->likes, 'likes_received' => $likes,
        ]);
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ["account:{$this->accountId}", "profile:{$this->profileId}"];
    }
}
