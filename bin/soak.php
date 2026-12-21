<?php

/*
 * Driver for bin/soak.sh. Queues many refreshes over several accounts and samples the memory of every Horizon worker
 * until all profiles are refreshed. Every 5 seconds it also asks for a profile whose answer is 50 MB; that request is
 * skipped while the previous one is still waiting in the queue.
 * Samples go to storage/app/soak-samples.csv; the summary is printed.
 */

use App\Refresh\ProfileStore;
use App\Refresh\RefreshDispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('workload')) {
    exit("Run this through bin/soak.sh.\n");
}

$total = (int) ($argv[1] ?? 5000);
$accounts = max(1, (int) ($argv[2] ?? 10));
$store = app(ProfileStore::class);
$dispatcher = app(RefreshDispatcher::class);
$csv = fopen(storage_path('app/soak-samples.csv'), 'w');
fputcsv($csv, ['seconds', 'in_queue', 'refreshed', 'oversized_sent', 'redis_mb', 'horizon_mb', 'workers_pid:mb']);

Http::get(config('refresh.url').'/_reset')->throw();

$startedAt = microtime(true);
$lastSample = $lastOversized = 0.0;
$oversized = $refreshed = 0;
$peak = $first = [];

/**
 * Memory in MB of every process of this run whose command line contains the given words. $field is VmRSS (resident
 * memory now) or VmHWM (the highest resident memory the process ever had, kept by the kernel, so no spike is missed).
 */
$memory = function (string $words, string $field = 'VmRSS'): array {
    $found = [];
    foreach (glob('/proc/[0-9]*/cmdline') as $file) {
        $dir = dirname($file);
        $command = str_replace("\0", ' ', (string) @file_get_contents($file));
        $ours = $words === 'redis-server'
            ? str_contains($command, ':'.config('database.redis.default.port'))
            : str_contains((string) @file_get_contents("{$dir}/environ"), 'APP_ENV=workload'); // not another Horizon on this machine
        if (! $ours || ! str_contains($command, $words)) {
            continue;
        }
        if (preg_match("/{$field}:\s+(\d+) kB/", (string) @file_get_contents("{$dir}/status"), $match)) {
            $found[(int) basename($dir)] = round($match[1] / 1024, 1);
        }
    }
    ksort($found);

    return $found;
};

$tick = function () use (&$lastSample, &$lastOversized, &$oversized, &$refreshed, &$peak, &$first, $memory, $store, $dispatcher, $csv, $startedAt, $total) {
    $now = microtime(true);

    if ($refreshed < $total && $now - $lastOversized >= 5) { // the 50 MB response, again and again, on whichever worker picks it up
        $lastOversized = $now;
        $oversized += (int) $dispatcher->request($store->register('acct01', 'huge'));
    }

    if ($now - $lastSample < 2) {
        return;
    }
    $lastSample = $now;

    $workers = $memory('horizon:work redis');
    foreach ($workers as $pid => $mb) {
        $first[$pid] ??= $mb;
    }
    $peak = $memory('horizon:work redis', 'VmHWM') + $peak; // a recycled worker keeps its last value
    $horizon = array_sum($memory('artisan horizon')) - array_sum($workers); // master and supervisor
    $refreshed = DB::table('profiles')->where('revision', 11)->count();

    fputcsv($csv, [
        round($now - $startedAt, 1), Queue::size(config('refresh.queue')), $refreshed, $oversized,
        array_sum($memory('redis-server')), round($horizon, 1),
        implode(' ', array_map(fn ($pid, $mb) => "{$pid}:{$mb}", array_keys($workers), $workers)),
    ]);
};

for ($i = 1; $i <= $total; $i++) {
    $account = $i % $accounts + 1;
    $profile = $store->register(sprintf('acct%02d', $account), sprintf('s%02dn%05d', $account, $i));
    $profile->update(['likes' => 120000, 'revision' => 10, 'last_success_at' => now()->subDays(4)]);
    $dispatcher->request($profile);

    if ($i % 25 === 0) {
        $tick();
    }
}
$queuedAfter = round(microtime(true) - $startedAt, 1);

while (($refreshed < $total || Queue::size(config('refresh.queue')) > 0) && microtime(true) - $startedAt < 900) {
    usleep(500_000);
    $tick();
}
sleep(2);
$lastSample = 0.0;
$tick();
fclose($csv);

$duration = round(microtime(true) - $startedAt, 1);
$events = $jobPeak = [];
foreach (file(storage_path('logs/workload.log')) as $line) {
    $event = json_decode($line, true);
    $name = $event['message'].(isset($event['context']['kind']) ? " ({$event['context']['kind']})" : '');
    $events[$name] = ($events[$name] ?? 0) + 1;
    $jobPeak[] = $event['context']['peak_memory_mb'] ?? 0;
}
ksort($events);
ksort($peak);
$statuses = [];
foreach (explode("\n", trim(Http::get(config('refresh.url').'/_requests')->body())) as $line) {
    $status = json_decode($line, true)['status'] ?? '?';
    $statuses[$status] = ($statuses[$status] ?? 0) + 1;
}

echo "jobs: {$total} over {$accounts} accounts, 3 Horizon workers\n";
echo "queued after {$queuedAfter}s, finished after {$duration}s (".round($total / $duration, 1)." refreshes a second)\n";
echo "refreshed: {$refreshed} of {$total}; left in queue: ".Queue::size(config('refresh.queue'))."\n";
echo "oversized (50 MB) responses sent during the run: {$oversized}\n";
echo 'upstream calls by status (the oversized ones are not counted by the stub): '.json_encode($statuses)."\n";
echo 'log events: '.json_encode($events)."\n";
echo 'highest PHP peak memory reported by a job: '.max($jobPeak)." MB\n";
echo 'worker processes seen: '.count($peak).' (a worker is replaced after '.config('horizon.defaults.supervisor-refresh.maxJobs')." jobs)\n";
foreach ($peak as $pid => $mb) {
    echo "  worker {$pid}: first sample {$first[$pid]} MB, highest ever (VmHWM) {$mb} MB\n";
}
echo 'highest worker memory in the whole run: '.max($peak).' MB (a worker above '.config('horizon.defaults.supervisor-refresh.memory')." MB is replaced)\n";
