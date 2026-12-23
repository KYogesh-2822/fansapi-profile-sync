# AI Usage Notes

## Tools Used
- Used an AI assistant to help design the Laravel 13 service/job architecture, draft migrations/tests/documentation, and troubleshoot Redis queue prefixing in GitHub Codespaces.

## What Was Verified Locally
- Ran automated PHPUnit feature tests (`php artisan test --filter=ProfileRefreshTest`): 7 passed (27 assertions) against SQLite.
- Started local Redis (`redis-server`), confirmed connectivity (`redis-cli ping` -> `PONG`), and dispatched a 10-job burst across 2 accounts (`ext_burst_1` rate-limited with 429, `ext_good_1` healthy).
- Verified `ShouldBeUnique` deduplication (`laravel-database-queues:default` held only 2 jobs, 1 per profile) and ran `php artisan queue:work redis --queue=default --timeout=60 --tries=4 --once -vvv` to confirm `ext_burst_1` returned `RELEASED` (`rate_limited`, likes preserved at `50000`) and `ext_good_1` returned `DONE` (`success`, likes updated to `150000`).

## Mistakes Caught & Fixed
- Earlier queue inspection checked `queues:default` instead of Laravel's prefixed key `laravel-database-queues:default`, which made it look like the queue was empty before checking `redis-cli KEYS "*"`.
- Accidental terminal paste artifact files (`-`, `,`, `acct_`, `429,`, `200`, `404`, `id,`, `initial_user,`) were removed before packaging.

## What Remains Unverified
- Multi-process `php artisan horizon` supervision could not be run directly inside the GitHub Codespaces PHP 8.4 container because `ext-pcntl` is not installed. Horizon is installed and configured in `config/horizon.php`, and the underlying Redis queue was verified directly with `php artisan queue:work redis`.
- Hard OS `SIGKILL` mid-request and Redis failover were not simulated locally.
