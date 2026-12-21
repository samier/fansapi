<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Refresh\ProfileStore;
use App\Upstream\ProfileSnapshot;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

/** Real processes against a real database file, because a race cannot be shown inside one process. */
#[RequiresPhpExtension('pcntl')]
class ConcurrentWritesTest extends TestCase
{
    public function test_eight_processes_create_one_profile_one_claim_and_keep_the_newest_revision(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'race');
        config(['database.connections.sqlite.database' => $file]);
        DB::purge();
        Artisan::call('migrate', ['--force' => true]);
        DB::disconnect();

        $startAt = microtime(true) + 0.3;
        $children = [];
        foreach ([14, 18, 11, 16, 13, 17, 12, 15] as $revision) {
            if (($pid = pcntl_fork()) === 0) {
                usleep(max(0, (int) (($startAt - microtime(true)) * 1e6)));
                $store = app(ProfileStore::class);
                $profile = $store->register('acme', 'creator');
                file_put_contents("{$file}.claims", $store->claim($profile->id) ? "1\n" : '', FILE_APPEND | LOCK_EX);
                $store->accept($profile->id, 'no-claim', new ProfileSnapshot($revision * 1000, $revision));
                file_put_contents("{$file}.done", "1\n", FILE_APPEND | LOCK_EX);
                posix_kill(getmypid(), SIGKILL); // leave without running PHPUnit's shutdown code
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $this->assertCount(8, file("{$file}.done"), 'a process failed');
        $this->assertCount(1, file("{$file}.claims"));
        $this->assertSame([18, 18000], [Profile::sole()->revision, Profile::sole()->likes]);

        array_map('unlink', glob("{$file}*"));
    }
}
