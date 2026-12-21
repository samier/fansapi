# AI use

This submission was written with Claude Code (Claude Opus 5.5, and Claude Fable 5.2 for the live check and the last edits), working from the exercise text. The AI wrote the code, the tests, the drills and the first draft of these documents, and ran everything listed under "Checked".

## Tools

- Claude Code for code, tests and documentation.
- Web search and the OnlyFansAPI documentation for the provider's response shape.
- The Laravel source in `vendor/`, read directly for queue and limiter behaviour.
- PHPUnit, Horizon 5.52 and Redis 8.8 on Alpine Linux (WSL2). The tests ran on PHP 8.3 and 8.4, the drills on 8.4.

## Checked

- The contract tests fail on the broken handler and pass on the fixed one (`evidence/01`, `evidence/02`).
- The incident was replayed on real Redis and Horizon, before and after the fix (`evidence/03`, `evidence/06`).
- A Horizon worker was killed with SIGKILL between the database commit and the acknowledgement (`evidence/04`).
- The response size limit, the timeout and the provider adapter were run over a real local socket (`evidence/05`).
- Eight separate processes raced on one profile (`ConcurrentWritesTest`).
- The finished code was reviewed twice: once by the AI that wrote it, with everything it could run, and once by a second AI agent that only read the code and had not seen the first review. Each finding below was reproduced before it was fixed and run again afterwards.
- The tests were tested. In a throwaway copy, 37 pieces of logic were broken one at a time (revision check removed, retry limit removed, size limit removed, and so on). The first run of this check, on 31 of them, found that 13 went unnoticed by the 50 tests of that time. After 25 more tests, all 37 are caught.
- The real `madison420ivy` profile was fetched three times through OnlyFansAPI at `https://api.fansapi.com/api`: once directly and twice through Redis and a Horizon worker, the last time after the review fixes. Each stored the data with a higher revision and a slightly higher like count, and the key did not appear in the logs (`evidence/07`).
- By hand in a browser, not by the AI (its environment blocks onlyfans.com): on 2026-12-21 the profile page on onlyfans.com showed 617.5K likes, 723 photos and 209 videos. The stored values were 617,446, 723 and 209, so `favoritedCount` is the number the site shows as likes.
- A soak test of 5,000 refreshes through Redis and 3 Horizon workers against the local stub: all 5,000 were refreshed in 130 seconds, the workers were replaced once after 1,000 jobs each, and the highest memory any worker ever had was 60.5 MB, with five 50 MB responses in the run (`evidence/10-soak.txt`).
- Four failure cases were sent to the live provider and through this project's HTTP client: a profile that does not exist, a wrong key, a timeout, and the rate limit (75 free cached calls in 5 seconds on the 60-a-minute plan). They came back as 404, 401, no answer and 429, and were classified as permanent, account blocked, timeout and rate limited. The 429 carried `Retry-After`, which the provider's documentation does not mention, and the client used it (`evidence/09`).

## Incorrect suggestions that were caught

1. **"Official Horizon does not support Laravel 13; use a community fork."** This came from a web search summary. Packagist lists `^13.0` for `laravel/horizon` 5.52, so the official package is used.
2. **Limiting retries with `$tries`.** `Worker::markJobAsFailedIfAlreadyExceedsMaxAttempts` ignores `$tries` whenever `retryUntil` is set, so a job that kills its worker would have looped until the deadline. The limit is now a counter in the database, spent before each call.
3. **A test that could not prove what it claimed.** The worker-slot test wrote to `&$third` inside an arrow function. Arrow functions capture by value, so the variable never changed. The test failed, the limiter source showed the code was right, and the test was rewritten.
4. **`migrate:fresh` between workload runs.** It failed with "database is locked", because live workers had the SQLite file open. The runner now deletes rows instead.
5. **Passing tests on the broken handler.** The broken handler passes "explicit zero is valid", but only because its default is also zero. That pass is not evidence that it handles zero.

6. **Treating "same revision" as nothing to write.** The broken handler can store revision 11 with 0 likes. The first version of the fix would then have seen revision 11 again, called it unchanged and kept the 0. Writing the same revision again is harmless, so it now does, and a test covers the repair.
7. **A drill that hung at the end.** The script stopped Redis and Horizon together, and Horizon cannot shut down without Redis. It now stops Horizon first.

Found by the review of the AI's own finished work:

8. **An error response with a cut-off body escaped the classification.** A 500 whose body stopped early came out as a raw framework exception. Its message quotes the body, so upstream text was written to `laravel.log`, nothing reached the refresh log, and the profile row showed no failure. It is now classified by its status (`evidence/05`).
9. **A long rate limit failed jobs that had done nothing.** A job's deadline is fixed when it is queued. With an account paused for an hour, every waiting job woke after its deadline and the queue failed it. In the reproduction, upstream received one request and two jobs were recorded as failed. Such work is now postponed without a failure.
10. **A profile that fails permanently was retried every 60 to 90 minutes for ever.** `consecutive_failures` was written and never read. The wait now doubles per failed refresh.
11. **No test covered what the job tells the queue.** Removing `release()`, `fail()`, the deadline or the `failed()` hook left all 50 tests green.
12. **A fix that made things worse, caught by measuring it.** To cut requeue traffic the AI made the requeue delay grow with the number of bounces. Measured on 300 waiting jobs it gave 601 requeues where the old delay gave 602, and took 30.8 seconds where the old delay took 19.0. It was removed, and the admission limit was lowered instead (`evidence/08`).
13. **A README claim that was too wide.** "Bodies are never logged" was true for the refresh log only. Finding 8 broke it for `laravel.log`. The claim is now limited to what the tests check.

## Not verified

- **Live failures beyond the four above.** The provider's real 5xx, cut-off or oversized responses and its 402 (no credits) have not been seen; those paths ran against local responses only. The four live cases went through the HTTP client, not through a queue job, so the pause and retry that follow them were not watched on the live provider.
- The provider's other hosts. Its documentation names more than one; only `api.fansapi.com` was used.
- The review findings listed as not fixed in the README. They were found by reading the code and were not reproduced. Two others were reproduced and then fixed, each with a test that fails on the old code: a malformed `Retry-After` such as `-5`, and `profile:fetch --account` creating an empty account for a username that already existed.
- That the lower admission limit is enough in production. The requeue measurements used a local stub and at most 240 jobs.
- Memory over hours, or with more than 3 workers. The soak test ran for 130 seconds.
- MySQL or PostgreSQL, Redis Cluster or failover, several servers, a power loss, and any load near 50 million jobs a day.
