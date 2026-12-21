<?php

namespace App\Console\Commands;

use App\Refresh\ProfileStore;
use App\Refresh\RefreshDispatcher;
use App\Refresh\Refresher;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

class ProfileFetch extends Command
{
    protected $signature = 'profile:fetch {profile : Username or onlyfans.com URL} {--account=default} {--queue : Send it to Horizon}';

    protected $description = 'Fetch one profile now (or through the queue) and show what was stored';

    public function handle(ProfileStore $store, RefreshDispatcher $dispatcher, Refresher $refresher): int
    {
        try {
            $profile = $store->register($this->option('account'), $this->argument('profile'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($profile->account->name !== $this->option('account')) {
            $this->warn("{$profile->username} already belongs to account \"{$profile->account->name}\"; --account was ignored.");
        }

        if ($this->option('queue')) {
            $this->info($dispatcher->request($profile) ? 'Queued.' : 'A refresh is already pending.');

            return self::SUCCESS;
        }

        if (($token = $store->claim($profile->id)) === null) {
            $this->warn('A refresh of this profile is already pending in the queue.');

            return self::FAILURE;
        }

        while (true) {
            try {
                $result = $refresher->attempt($profile->id, $token);
            } catch (Throwable $e) {
                $store->releaseClaim($profile->id, $token); // e.g. Redis is down: do not block the next try
                throw $e;
            }
            if ($result->retryInSeconds === null) {
                break;
            }
            $this->warn("{$result->outcome}: {$result->failure?->getMessage()} - trying again in {$result->retryInSeconds}s");
            sleep($result->retryInSeconds);
        }

        $this->line('Peak memory: '.round(memory_get_peak_usage(true) / 1048576, 1).' MB');

        if (! $result->isFresh()) {
            $this->error("Not refreshed ({$result->outcome}): ".($result->failure?->getMessage() ?? match ($result->outcome) {
                'postponed' => 'the account is rate limited for longer than a refresh may wait; it is due again after the pause',
                'stale' => 'a newer revision is already stored',
                default => 'nothing was written',
            }));
            $this->line('Stored data was left as it was.');

            return self::FAILURE;
        }

        $this->info("Result: {$result->outcome}");
        $shown = collect($profile->fresh()->toArray())->except(['refresh_token', 'refresh_queued_at', 'refresh_calls']);
        $this->line($shown->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
