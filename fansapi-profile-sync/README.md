# FansAPI Profile Sync — Technical Assessment

A small Laravel 13 profile-refresh service built to reproduce, fix, and verify an upstream profile-sync incident using Redis queues, Laravel Horizon, strict payload validation, and per-account rate-limit isolation.

## Stack & Requirements
- **Framework:** Laravel 13 (PHP 8.4)
- **Queue & Monitoring:** Redis (`predis/predis`), Laravel Horizon (`laravel/horizon` v5.52.0)
- **Database:** SQLite (local/tests)
- **Tests:** PHPUnit (`tests/Feature/ProfileRefreshTest.php`)

---

## 1. The Incident & What We Fixed

### Original Failure Symptoms
- Waiting jobs grew older while workers reported completed jobs.
- Some profiles showed stale or zeroed-out likes data.
- One bursty rate-limited account delayed healthy accounts.

### Protections Implemented
- **Dual-format parsing & validation (`ProfileRefreshService`):** Accepts both the legacy top-level `{ "likes": 120000, "revision": 10 }` format and the nested `{ "profile": { "likes": 121000 }, "revision": 11 }` format. Explicit numeric `0` is valid; missing, negative, or non-numeric `likes` are rejected without overwriting the last valid profile.
- **Out-of-order / stale guard:** Strictly increasing `revision` versioning (and `source_updated_at` check) inside `DB::transaction()` with `lockForUpdate()` prevents older or replayed responses from overwriting newer accepted data.
- **Disjoint lifecycle timestamps (`profiles` table):** Separates `last_attempted_at`, `last_refreshed_at`, `last_failed_at`, `source_updated_at`, and `last_revision` so failed attempts never look like successful refreshes.
- **Refresh cadence:** Profiles with `> 100,000` likes refresh every **24 hours**; profiles with `<= 100,000` likes (including exact `100,000`) refresh every **72 hours**.
- **Audit trail (`refresh_attempts` table):** Logs every execution (`success`, `stale_ignored`, `rate_limited`, `timeout`, `temporary_error`, `permanent_error`) with `account_id`, `profile_id`, `job_id`, and `attempt_number` without leaking secrets.

---

## 2. Queue Behavior, Timeouts & Isolation

- **Deduplication:** `RefreshProfileJob` implements `ShouldBeUnique` (`profile-refresh:{profileId}`) so repeated bursts for the same profile do not flood Redis.
- **Timeout alignment:** `job timeout (30s) < worker timeout (60s) < Redis retry_after (90s)`. Keeping `retry_after` strictly higher prevents Redis from re-queueing a still-running job to a second worker.
- **Error differentiation:**
  - **HTTP 429 (Rate limit):** Sets `rate_limited_until` on *only that account* and releases the job back to Redis (using `Retry-After` if provided, or randomized jitter fallback when omitted). Healthy accounts keep running unaffected.
  - **HTTP 408 / 5xx (Temporary):** Bounded retries (`$tries = 4`) with exponential backoff (`2s`, `5s`, `10s`).
  - **HTTP 4xx / malformed JSON (Permanent):** Fails immediately without wasting retries.

---

## 3. Local Setup & Verification

```bash
# Install dependencies
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate

# Ensure Redis is running
redis-server --daemonize yes
redis-cli ping  # -> PONG

# Run automated regression tests
php artisan test --filter=ProfileRefreshTest

# Run a live Redis queue worker
php artisan queue:work redis --queue=default --timeout=60 --tries=4