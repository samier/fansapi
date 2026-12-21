<?php

namespace App\Console\Commands;

use App\Incident\BrokenRefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Refresh\ProfileStore;
use App\Refresh\RefreshDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** The repeatable incident. Horizon and stub/upstream.php must be running; bin/workload.sh starts everything. */
class WorkloadRun extends Command
{
    protected $signature = 'workload:run {handler : broken or fixed} {--busy-jobs=40} {--quiet-jobs=6} {--limit-for=10}';

    protected $description = 'Replay the incident with the broken or the fixed handler and measure it';

    /** @var array<int, array{account: string, username: string, at: float}> */
    private array $queued = [];

    private float $startedAt;

    public function handle(RefreshDispatcher $dispatcher): int
    {
        if (! app()->environment('workload')) {
            $this->error('This command wipes its database. Run it through bin/workload.sh.');

            return self::FAILURE;
        }

        $broken = $this->argument('handler') === 'broken';
        $busy = (int) $this->option('busy-jobs');
        $quiet = (int) $this->option('quiet-jobs');
        $limitFor = (float) $this->option('limit-for');

        Profile::query()->delete(); // not migrate:fresh: SQLite cannot drop tables the workers have open
        Account::query()->delete();
        Cache::flush();
        @unlink($log = storage_path('logs/workload.log'));
        Http::get(config('refresh.url').'/_reset', ['limit_for' => $limitFor])->throw();
        $this->startedAt = microtime(true);

        $send = fn (Profile $p) => $broken
            ? dispatch(new BrokenRefreshProfile($p->account_id, $p->id))
            : $dispatcher->request($p);

        // The burst goes in first. The quiet account arrives behind it, then again while the limit is active.
        $this->enqueue('busy', range(1, $busy), $send);
        $this->enqueue('quiet', range(1, $quiet), $send);
        $secondWave = false;
        $samples = [];

        do {
            usleep(200_000);
            $elapsed = microtime(true) - $this->startedAt;
            if (! $secondWave && $elapsed >= 4) {
                $secondWave = true;
                $this->enqueue('quiet', range($quiet + 1, $quiet * 2), $send);
            }
            $samples[] = $this->sample($elapsed);
            $left = Queue::size(config('refresh.queue'));
        } while (($left > 0 || ! $secondWave) && $elapsed < 60);

        usleep(500_000);
        $report = $this->report($samples, $log, $left);
        $this->line(json_encode($report, JSON_PRETTY_PRINT));
        file_put_contents(storage_path("app/workload-{$this->argument('handler')}.json"),
            json_encode($report + ['samples' => $samples], JSON_PRETTY_PRINT));

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param list<int> $numbers */
    private function enqueue(string $account, array $numbers, callable $send): void
    {
        foreach ($numbers as $n) {
            $profile = app(ProfileStore::class)->register($account, sprintf('%s%02d', $account, $n));
            $profile->update(['likes' => 120000, 'revision' => 10, 'last_success_at' => now()->subDays(4)]);
            $this->queued[$profile->id] = ['account' => $account, 'username' => $profile->username, 'at' => microtime(true)];
            $send($profile);
        }
    }

    /** Age of the oldest unfinished job per account, split into runnable jobs and jobs parked for a later time. */
    private function sample(float $elapsed): array
    {
        $redis = Queue::getRedis()->connection(config('queue.connections.redis.connection'));
        $queue = 'queues:'.config('refresh.queue');
        $sample = ['t' => round($elapsed, 1)];

        foreach (['ready' => $redis->lrange($queue, 0, -1), 'parked' => $redis->zrange("{$queue}:delayed", 0, -1)] as $state => $payloads) {
            foreach ($payloads as $payload) {
                $id = (int) str_replace('profile:', '', json_decode($payload, true)['tags'][1]);
                $job = $this->queued[$id];
                $key = "{$job['account']}_{$state}";
                $sample[$key] = max($sample[$key] ?? 0, round(microtime(true) - $job['at'], 1));
            }
        }

        return $sample;
    }

    private function report(array $samples, string $log, int $left): array
    {
        $requests = collect(explode("\n", trim(Http::get(config('refresh.url').'/_requests')->body())))
            ->map(fn ($line) => json_decode($line, true));
        $events = collect(file($log))->map(fn ($line) => json_decode($line, true));
        $report = ['handler' => $this->argument('handler'), 'workers' => 3, 'left_in_queue' => $left,
            'duration_s' => round(microtime(true) - $this->startedAt, 1)];

        foreach (['busy', 'quiet'] as $account) {
            $jobs = collect($this->queued)->where('account', $account);
            $rows = Profile::findMany($jobs->keys())->keyBy('id');
            $truth = $jobs->map(fn ($job) => ($account === 'busy' ? 200000 : 121000) + (int) preg_replace('/\D/', '', $job['username']));

            // Valid means the stored likes and revision equal what upstream would serve now.
            $valid = $rows->filter(fn ($p) => $p->likes === $truth[$p->id] && $p->revision === 11);
            $calls = $requests->filter(fn ($r) => str_starts_with($r['profile'], $account));
            $finished = $this->secondsToValidData($events, $jobs, $valid);

            $report[$account] = [
                'jobs' => $jobs->count(),
                'claimed_successes' => $rows->filter(fn ($p) => $p->last_success_at->gt(now()->subHour()))->count(),
                'valid_refreshes' => $valid->count(),
                'kept_last_valid_data' => $rows->filter(fn ($p) => $p->likes === 120000 && $p->revision === 10)->count(),
                'corrupted' => $rows->filter(fn ($p) => $p->likes !== $truth[$p->id] && $p->likes !== 120000)->count(),
                'upstream_calls' => $calls->count(),
                'http_statuses' => $calls->countBy('status')->all(),
                'calls_per_valid_refresh' => $valid->isEmpty() ? null : round($calls->count() / $valid->count(), 2),
                'median_s_to_valid_data' => $finished->median(),
                'max_s_to_valid_data' => $finished->max(),
                'oldest_ready_job_s' => collect($samples)->max("{$account}_ready") ?? 0,
                'oldest_parked_job_s' => collect($samples)->max("{$account}_parked") ?? 0,
            ];
        }

        return $report;
    }

    private function secondsToValidData(Collection $events, Collection $jobs, Collection $valid): Collection
    {
        return $events->whereIn('message', ['refresh.refreshed', 'broken.refreshed'])
            ->filter(fn ($e) => $valid->has($e['context']['profile_id']) && $jobs->has($e['context']['profile_id']))
            ->map(fn ($e) => round((float) date_create($e['datetime'])->format('U.u') - $jobs[$e['context']['profile_id']]['at'], 2))
            ->values();
    }
}
