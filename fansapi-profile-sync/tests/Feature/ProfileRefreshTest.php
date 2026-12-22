<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\ProfileRefreshService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileRefreshTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name): array
    {
        $path = storage_path("app/fixtures/{$name}");
        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function makeAccountAndProfile(int $likes = 50000, string $extId = 'ext_1'): array
    {
        $account = Account::create([
            'name' => 'Test Account ' . $extId,
            'external_key' => 'acct_' . $extId,
        ]);

        $profile = Profile::create([
            'account_id' => $account->id,
            'external_id' => $extId,
            'username' => 'initial_user',
            'likes_count' => $likes,
        ]);

        return [$account, $profile];
    }

    public function test_high_likes_above_100k_schedules_24_hour_refresh(): void
    {
        [$account, $profile] = $this->makeAccountAndProfile(50000, 'ext_101');
        $service = app(ProfileRefreshService::class);
        $payload = $this->fixture('profile_valid_high_likes.json');

        $outcome = $service->applyPayload($profile, $payload, 'job_1', 1, CarbonImmutable::now());

        $this->assertSame('success', $outcome);
        $profile->refresh();
        $this->assertSame(150000, $profile->likes_count);
        $this->assertNotNull($profile->last_attempted_at);
        $this->assertNotNull($profile->last_refreshed_at);
        $this->assertNull($profile->last_failed_at);
        $this->assertSame(24, (int) round($profile->last_refreshed_at->diffInHours($profile->next_refresh_at)));
    }

    public function test_exact_100k_likes_belongs_to_72_hour_group(): void
    {
        [$account, $profile] = $this->makeAccountAndProfile(99999, 'ext_102');
        $service = app(ProfileRefreshService::class);
        $payload = $this->fixture('profile_valid_boundary.json');

        $service->applyPayload($profile, $payload, 'job_2', 1, CarbonImmutable::now());

        $profile->refresh();
        $this->assertSame(100000, $profile->likes_count);
        $this->assertSame(72, (int) round($profile->last_refreshed_at->diffInHours($profile->next_refresh_at)));
    }

    public function test_response_format_bug_fails_without_corrupting_existing_data(): void
    {
        [$account, $profile] = $this->makeAccountAndProfile(120000, 'ext_103');
        $initialRefreshedAt = now()->subHour();
        $profile->update(['last_refreshed_at' => $initialRefreshedAt]);

        $job = new RefreshProfileJob($profile->id, [
            'status' => 200,
            'body' => $this->fixture('profile_malformed.json'),
        ]);
        $job->handle(app(ProfileRefreshService::class));

        $profile->refresh();
        $this->assertSame(120000, $profile->likes_count);
        $this->assertSame($initialRefreshedAt->toDateTimeString(), $profile->last_refreshed_at->toDateTimeString());
        $this->assertNotNull($profile->last_attempted_at);
        $this->assertNotNull($profile->last_failed_at);
        $this->assertSame('INVALID_RESPONSE_FORMAT', $profile->last_failure_code);
    }

    public function test_failed_request_preserves_last_refreshed_at_and_records_failure(): void
    {
        [$account, $profile] = $this->makeAccountAndProfile(80000, 'ext_104');
        $initialRefreshedAt = now()->subHours(2);
        $profile->update(['last_refreshed_at' => $initialRefreshedAt]);

        $job = new RefreshProfileJob($profile->id, [
            'status' => 404,
            'body' => $this->fixture('error_404.json'),
        ]);
        $job->handle(app(ProfileRefreshService::class));

        $profile->refresh();
        $this->assertSame($initialRefreshedAt->toDateTimeString(), $profile->last_refreshed_at->toDateTimeString());
        $this->assertNotNull($profile->last_attempted_at);
        $this->assertNotNull($profile->last_failed_at);
        $this->assertSame('HTTP_404', $profile->last_failure_code);
    }

    public function test_older_response_arriving_last_is_ignored(): void
    {
        [$account, $profile] = $this->makeAccountAndProfile(50000, 'ext_105');
        $service = app(ProfileRefreshService::class);

        $service->applyPayload($profile, $this->fixture('profile_valid_high_likes.json'), 'job_new', 1, CarbonImmutable::now());
        $outcome = $service->applyPayload($profile, $this->fixture('profile_stale.json'), 'job_old', 1, CarbonImmutable::now());

        $this->assertSame('stale_ignored', $outcome);
        $profile->refresh();
        $this->assertSame(150000, $profile->likes_count);
        $this->assertSame('creator_vip', $profile->username);
    }

    public function test_duplicate_execution_and_replay_after_db_write_is_idempotent(): void
    {
        [$account, $profile] = $this->makeAccountAndProfile(50000, 'ext_106');
        $service = app(ProfileRefreshService::class);
        $payload = $this->fixture('profile_valid_high_likes.json');

        $first = $service->applyPayload($profile, $payload, 'job_dup', 1, CarbonImmutable::now());
        $second = $service->applyPayload($profile, $payload, 'job_dup', 1, CarbonImmutable::now());

        $this->assertSame('success', $first);
        $this->assertSame('stale_ignored', $second);

        $profile->refresh();
        $this->assertSame(150000, $profile->likes_count);
        $this->assertSame(2, RefreshAttempt::where('profile_id', $profile->id)->count());
    }

    public function test_rate_limit_isolates_failing_account_without_blocking_healthy_account(): void
    {
        [$badAccount, $badProfile] = $this->makeAccountAndProfile(50000, 'ext_bad');
        [$goodAccount, $goodProfile] = $this->makeAccountAndProfile(50000, 'ext_good');

        $service = app(ProfileRefreshService::class);

        $badJob = new RefreshProfileJob($badProfile->id, [
            'status' => 429,
            'body' => $this->fixture('error_429.json'),
        ]);
        $badJob->handle($service);

        $goodJob = new RefreshProfileJob($goodProfile->id, [
            'status' => 200,
            'body' => $this->fixture('profile_valid_high_likes.json'),
        ]);
        $goodJob->handle($service);

        $badAccount->refresh();
        $goodAccount->refresh();
        $goodProfile->refresh();

        $this->assertTrue($badAccount->isRateLimited());
        $this->assertFalse($goodAccount->isRateLimited());
        $this->assertSame(150000, $goodProfile->likes_count);
    }
}