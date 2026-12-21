# Profile refresh service

A small Laravel 13 service that fetches OnlyFans profiles through Horizon workers. It includes a replay of an upstream incident, the fix, and the evidence for both.

**Status of the main goal:** the real `madison420ivy` profile was fetched, validated and stored on 2026-12-21, once directly and twice through a Horizon worker: 617,446 likes at the last run, 184 posts, 723 photos, 209 videos, peak memory 38.5 MB (`evidence/07-live-fetch.txt`). The profile page on onlyfans.com showed 617.5K likes, 723 photos and 209 videos the same day. You need your own API key to repeat it; see [Fetch the real profile](#fetch-the-real-profile).

## Setup

You need Linux, macOS or WSL (Horizon needs `pcntl`, which Windows does not have), PHP 8.3 or later with `pcntl`, `posix`, `pdo_sqlite`, `mbstring`, `curl` and `dom`, Composer, and Redis 6.2 or later. The drills also use `redis-cli`, `curl` and `pgrep`.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan test                 # needs neither Redis nor network
```

To run the service, start each of these in its own terminal, Redis first. Every command below this point needs Redis, except the drills, which start their own.

```bash
redis-server
php artisan horizon
php artisan schedule:work        # queues due profiles every minute
php artisan serve                # http://localhost:8000 and /horizon
```

### Fetch the real profile

This is a test task for FansAPI, so the service fetches profiles through FansAPI's documented profile endpoint ([OnlyFansAPI docs](https://docs.onlyfansapi.com/api-reference/public-profiles/get-profile-details)). OnlyFans itself has no public API, and its web API expects signed requests that are meant to keep bots out. I did not try to get around that.

1. Put your key in `.env` as `UPSTREAM_API_KEY`.
2. Run `php artisan profile:fetch onlyfans.com/madison420ivy`.

The command prints the stored profile, or the reason it failed. A rejected key pauses the account for 15 minutes, so after correcting a wrong key run `php artisan cache:clear` first. Add `--queue` to send it through Horizon.

To see the same path without a key, run `bash bin/http-checks.sh`. It uses a local server and clearly marked made-up data.

### Replay the incident

```bash
bash bin/workload.sh        # broken handler, then fixed handler; about a minute
bash bin/crash-drill.sh     # kills a real worker; about 25 seconds
bash bin/http-checks.sh     # size limit, timeout, provider adapter
bash bin/soak.sh            # 5,000 refreshes, worker memory sampled every 2 seconds; about 3 minutes
REFRESH_HANDLER=broken php artisan test --filter=IncidentContractTest   # 23 of 25 fail, as intended
```

The scripts start their own Redis (port 6390), stub upstream (port 8099) and Horizon, and use their own database.

## The failure

Upstream moved `likes` from the top level into a `profile` object. The old handler ([BrokenRefreshProfile.php](app/Incident/BrokenRefreshProfile.php), kept for the replay) did three things wrong:

- It turned a missing `likes` into 0.
- It never looked at the HTTP status, so a 429 or an empty 500 also became 0.
- It recorded every response as a successful refresh.

So Horizon showed completed jobs while the data was being erased, with no deployment on our side. For a profile holding 120,000 likes at revision 10:

| Response | Broken handler stores | Fixed handler stores |
|---|---|---|
| `likes: 120000`, revision 10 | 120,000, success | 120,000, success |
| `profile: {likes: 121000}`, revision 11 | **0, "success"** | 121,000, success |
| 429 without `Retry-After` | **0, "success"** | 120,000 kept, `rate_limited`, retried after a random delay |
| 500 with an empty body | **0, "success"** | 120,000 kept, `server_error`, retried |
| 200 without `likes` | **0, "success"** | 120,000 kept, `invalid_response`, not retried |
| Revision 10 arriving after 11 | **older data wins** | revision 11 kept, logged as `stale` |

The queue delay has a second cause. All accounts share one queue, and a rate-limited call still holds a worker while it waits for its answer (half a second in the replay). A burst from one account therefore made everyone behind it wait.

## The fix

**Data** ([SnapshotParser.php](app/Upstream/SnapshotParser.php), [ProfileStore.php](app/Refresh/ProfileStore.php))

- Both formats are accepted. `likes` must be a JSON integer of zero or more. A numeric string such as `"121000"` is rejected, because an unannounced type change deserves a look.
- A missing optional field keeps its stored value. An explicit null clears it.
- Of the 35 fields in the provider's profile response used by the tests ([onlyfansapi-profile.json](tests/Fixtures/onlyfansapi-profile.json)), 30 are stored: the main ones in their own columns and the other public ones as JSON in `details`. Five are left out on purpose: three that depend on who is asking (`canLookStory`, `subscribedBy`, `view`) and the provider's two guesses (`ofapi_gender`, `ofapi_gender_confidence`).
- The revision check is part of the `UPDATE` statement, so two racing workers cannot both pass it. A unique index on `username` prevents duplicate profiles.
- `last_attempt_at`, `last_success_at` and `last_failure_*` are separate columns. Only a valid response at the current or a newer revision moves `last_success_at`.
- OnlyFansAPI sends no revision, so the adapter uses the time the request started, in milliseconds. That orders our own requests correctly as long as the workers' clocks agree. It cannot detect the provider serving old data, so the adapter also asks for `fresh=true`.

**Schedule** ([RefreshDispatcher.php](app/Refresh/RefreshDispatcher.php))

- Above 100,000 likes a profile is due every 24 hours; at 100,000 or below, every 72.
- Queuing a profile first sets a token on its row, and a profile with a token is not queued again. If the job is lost, the token expires after two hours.

**Failures** ([Refresher.php](app/Refresh/Refresher.php))

| Failure | Response |
|---|---|
| 429 | Pause the whole account. Use `Retry-After` if sent (the live provider sends it), otherwise a random delay that doubles up to 10 minutes |
| Timeout, 5xx | Retry this job only, with random exponential backoff |
| 401, 402, 403 | Fail now and pause the account for 15 minutes (bad key or no credits) |
| 404, other 4xx, invalid 200 | Fail now, no retry |
| Error status with a cut-off or oversized body | Treated as that status. The body is not kept or logged |

A refresh gets at most 6 upstream calls and one hour in the queue. After that it fails and keeps its data.

- **A profile that keeps failing is tried less often.** The wait before it can be queued again starts at 60 to 90 minutes and doubles with each failed refresh in a row. A 404 stops doubling at about a week, so a deleted profile costs one call a week and not one an hour. The live provider charges a credit for each 404 (`evidence/09`). Every other failure stops at the profile's normal 24 or 72 hours, so recovery after an upstream incident is not delayed. A success resets it.
- **Only a real `Retry-After` is believed.** The header must be whole seconds or an HTTP date. Anything else, such as `-5` or `tomorrow`, is treated as absent, so the account gets the normal short random pause. Before this, `-5` was read as a time and paused the account for up to an hour.
- **A long rate limit is not a failure.** If an account is paused for longer than a job may wait, the job ends, the profile becomes due when the pause is over, and nothing is counted against it. Before this, a limit of an hour failed every waiting job of that account without a single upstream call.

**Isolation** ([AccountGate.php](app/Refresh/AccountGate.php))

- While an account is paused, its jobs go back to Redis without calling upstream.
- An account can use at most 2 workers at once, so one account's slow responses cannot take every worker.
- The scheduler keeps at most 100 jobs per account in the queue. The rest of the backlog waits in the database.
- After a pause, one call at a time is allowed until one succeeds.

**Memory.** Response bodies are cut off at 512 KB while they download, only named fields are kept, jobs carry ids only, and workers restart after 1,000 jobs, an hour, or 128 MB. In a run of 5,000 refreshes on 3 workers, no worker went above 60.5 MB from its first job to its 1,000th, including five 50 MB responses (`evidence/10-soak.txt`).

### Timeouts, and one worker per attempt

```
HTTP timeout 20s  <  job timeout 30s  <  Horizon worker timeout 60s  <  Redis retry_after 90s
```

- The HTTP timeout ends a slow call normally, so the failure is recorded.
- The job timeout kills a stuck job. It overrides the worker timeout, which covers any other job.
- `retry_after` is when Redis hands an unacknowledged job to another worker. If it were shorter than the job timeout, a second worker would start while the first was still running.

A test fails if this order is broken. As a second guard, each refresh takes a lock that expires after 35 seconds: longer than a job can live, and shorter than `retry_after`, so a crashed worker never blocks its replacement.

## Results

Same workload for both: 3 Horizon workers; 40 jobs for `busy`, then 6 for `quiet`, then 6 more for `quiet` 4 seconds later. `busy` gets 429s (0.5 s each, no `Retry-After`) for the first 10 seconds. One `quiet` profile gets a single empty 500, and one never has `likes`. Pause and retry delays are shortened for the run (see [.env.workload](.env.workload)).

| | Before | After | After, repeat run |
|---|---|---|---|
| **Jobs reported as successful** | 52 of 52 | 51 of 52 | 51 of 52 |
| **Valid refreshes** (stored data equals upstream) | 5 | 51 | 51 |
| **Rows corrupted** | 47 | 0 | 0 |
| **Upstream calls per valid refresh** | 10.4 | 1.14 | 1.12 |
| `quiet`: valid refreshes | 5 of 12 | 11 of 12 | 11 of 12 |
| `quiet`: median time to valid data | 4.5 s | 1.2 s | 1.3 s |
| `quiet`: longest time to valid data | 8.3 s | 4.9 s | 2.5 s |
| `quiet`: age of its oldest waiting job | 8.2 s | 4.8 s | 3.8 s |
| `busy`: valid refreshes | 0 of 40 | 40 of 40 | 40 of 40 |
| `busy`: 429 responses | 40 | 5 | 4 |
| `busy`: age of its oldest waiting job | 7.7 s | 21.1 s | 18.1 s |

Upstream calls are counted by the stub server, not by the code under test. Timings vary between runs, because delays are random: across five runs of the fixed handler on this machine, the longest `quiet` time was between 2.5 and 6.0 seconds. Workers used about 60 MB each.

- **The one unrefreshed row is correct.** `quiet06` never receives valid likes, so it kept 120,000 and is marked as failed.
- **The age of the oldest `busy` job went up, on purpose.** The broken run emptied the queue quickly by destroying data. The fixed run keeps those jobs until the limit clears.
- **Oldest-job age has to be read per account.** The overall figure looks worse after the fix, although `quiet` waits far less.
- **Waiting costs queue traffic.** In the first fixed run, 58 upstream calls came with 241 requeues: 127 because the account was paused and 114 because its worker slots were full. This is the next scaling limit.

Evidence is in [evidence/](evidence): test output before and after (01, 02), both workload runs (03, with samples every 0.2 seconds in `workload-*.json` and the full log of the fixed run in `workload-fixed-log.jsonl`), the crash drill (04), the HTTP checks (05), a repeat of the fixed run (06), the live fetch (07), the requeue measurements (08), the live provider's failure responses (09) and the soak test (10).

### Replay after a worker crash

A unit test runs the same job again after its write. The drill goes further: it kills a real Horizon worker with SIGKILL after the database commit and before the acknowledgement. Redis redelivered the job after `retry_after`; the new worker saw that the token was gone, made no upstream call and changed nothing. Upstream saw one request.

- **It shows** that a killed worker process at that exact point neither loses nor repeats the write, and that Horizon and Redis recover without help.
- **It does not show** what happens if the server loses power, if Redis loses its data or fails over, or if the kill lands at any other moment. A crash during the HTTP call is only simulated in a test. It would cost one repeated call.

### Following a refresh in the logs

`storage/logs/refresh.log` has one JSON object per line with account, profile, `cycle` (one refresh from start to finish), `job_id`, `queue_attempt`, `upstream_call`, outcome, delay and duration. To follow one refresh, run `grep <cycle> storage/logs/refresh.log`. The refresh log never contains headers, bodies, URLs or keys, and failure messages are written by this code and not copied from exceptions. Tests check that the key and an upstream body do not reach the log or the stored failure message. An unexpected exception that is not an upstream failure still goes to `laravel.log` with its own message.

## The next scaling limit

50 million jobs a day is 579 a second on average. That is a planning number; this local run says nothing about reaching it.

| Measure | Why |
|---|---|
| Peak arrivals per second, per account | Capacity follows the peak, not the average |
| Job duration (p50, p95, p99) | Workers needed ≈ arrivals per second × duration. At 579/s and 0.5 s that is about 290 busy workers before any headroom |
| Upstream calls and queue attempts per valid refresh | Shows how much work retries and parking add |
| Database write latency, lock waits, connections | Each refresh makes at least four small writes |
| Redis operations per second, memory, delayed-set size | Every parked job is written back each time it wakes |
| 429 rate and remaining quota per account | May be the hard ceiling: 579/s is about 35,000 a minute. I have not confirmed what the provider's plans allow per minute; that number is needed before any other sizing |
| Share of jobs from the largest accounts | Shows whether two slots per account is enough for them |

**Likely first bottleneck:** upstream quota, which code cannot fix. It has to be bought, or refreshes made less frequent. Inside this service, SQLite comes first (one writer at a time), then the Redis traffic from parked jobs.

**First change:** move to PostgreSQL or MySQL, and stop parking jobs in Redis. When an account is paused, drop its token and let the scheduler queue the profile again after the pause. The backlog then waits in an indexed table and Redis holds only work that can run. I would confirm the need by comparing queue attempts with upstream calls during a real rate limit.

**What was measured so far** (`evidence/08-requeues-vs-pending.txt`): with one account's jobs waiting for its 2 slots, each upstream call cost 4.3 requeues at 40 waiting jobs, 9.0 at 120 and 13.7 at 240, where the other account also began to wait. That is why the admission limit is now 100 per account and not 500. A longer requeue delay was also tried and removed: it gave the same number of requeues and a 60% slower drain. The limit lowers this traffic; only the change above removes it. Pauses longer than a job's deadline already work that way.

## Production plan

**First 15 minutes**

1. Compare `last_success_at` with the data: how many profiles dropped to 0 likes since the incident began? Do not trust the completed-job count.
2. Save a few raw upstream responses and compare their shape with the parser.
3. Pause the refresh workers (`php artisan horizon:pause`). Stale data is better than erased data.
4. Look at queue age and 429s per account to find the busy one.
5. Take a database snapshot before repairing anything.

**Roll out**

1. Deploy, run `php artisan migrate` (the migrations only add tables and one column with a default, so the old code is not affected), clear any queued jobs of the old class, and run `php artisan horizon:terminate` so that new workers load the new code.
2. Start Horizon with one worker and queue a few profiles from one small account. Check the stored values against upstream by hand.
3. Mark the damaged rows as due (`next_refresh_at = null`). A valid response repairs them even if the broken handler already stored the current revision, and a test covers that case.
4. Raise the worker count in steps to 10%, 50% and 100%, and watch each step for at least one full pause and retry.

**Roll back** (pause the workers; do not return to the old handler, which destroys data) if any of these happen:

- A profile drops to 0 likes without an explicit 0 from upstream.
- `invalid_response` exceeds 1% of calls.
- The oldest runnable job of a healthy account keeps getting older for 10 minutes.

**Recovery is verified when** no row still has a wrong 0, every due profile has a `last_success_at` inside its 24 or 72 hours, calls per valid refresh are back near 1, and a hand-checked sample matches upstream.

## Limits and unfinished work

- **The live check was small.** Three successful calls for one profile, and four failure cases against the live provider: a profile that does not exist (404), a wrong key (401), a timeout, and its rate limit (429, which came with `Retry-After`). Each was classified as intended (`evidence/09`). Those cases went through the HTTP client only, not through a queue job. The provider's real 5xx, cut-off or oversized responses and its 402 have not been seen; those paths were tested against local responses only. See [AI.md](AI.md).
- **The soak test was short.** 5,000 jobs in 130 seconds on 3 workers against the local stub. It covers a worker's full 1,000 jobs, not hours of running or a larger worker count.
- **The overview page has no login.** It is for local use only.
- **SQLite** keeps setup short but is not a production choice here. The conditional updates are standard SQL, but only SQLite was tested.
- **A 403 pauses the whole account.** If the provider also uses 403 for single private profiles, that is too broad.
- **No alerts are wired up.** The logs and Horizon hold the data, but nothing pages anyone yet. The age of the oldest waiting job is measured only by the workload drill.
- **Found in review and not fixed:**
  - The provider marks cached answers in `_meta`; the adapter asks for fresh data but does not check that mark.
  - With the live provider the revision is this server's clock, so a clock that jumps back makes fresh answers look stale until it catches up.
  - A profile belongs to the first account that registered it. `profile:fetch --account` for a username that already exists prints a warning and uses the existing owner; moving a profile to another account is not supported.
  - Profiles added together stay due together, because `next_refresh_at` has no random spread.
  - If a job is delivered twice and the copies overlap by milliseconds, the late copy can log a false "retry budget used up". The data is not affected.
- **Priorities.** Data safety and queue recovery came first. The page is minimal, and login, alerting and a second database were left out.

**Time spent:** about 7 hours and 20 minutes in total.

- **My own time, about 4 hours:** reading the task, setting up WSL and the API key, testing the page and the commands by hand, reading the code and these documents, and preparing the demo.
- **AI working time, about 3 hours and 20 minutes:** about 50 minutes from the first command to the first packaged zip, about 10 minutes for the live check once a key was available, about an hour and a half for a code review and the fixes that came out of it, about 15 minutes for the live failure checks, about 20 minutes for the soak test, and about 15 minutes for two more review fixes.
