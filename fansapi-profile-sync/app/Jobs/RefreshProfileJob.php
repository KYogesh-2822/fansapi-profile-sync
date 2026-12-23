<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Profile;
use App\Services\ProfileRefreshService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RefreshProfileJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;
    public int $timeout = 30;
    public array $backoff = [2, 5, 10];
    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $profileId,
        public readonly array $simulatedResponse = []
    ) {}

    public function uniqueId(): string
    {
        return "profile-refresh:{$this->profileId}";
    }

    public function handle(ProfileRefreshService $service): void
    {
        $startedAt = CarbonImmutable::now();
        $jobId = $this->job?->getJobId() ?? uniqid('job_', true);
        $attemptNumber = $this->attempts();

        $profile = Profile::query()->with('account')->find($this->profileId);
        if (! $profile || ! $profile->account) {
            return;
        }

        /** @var Account $account */
        $account = $profile->account;

        // Per-account isolation: defer immediately if account is in 429 cooldown
        if ($account->isRateLimited()) {
            $delay = max(1, (int) now()->diffInSeconds($account->rate_limited_until, false));
            Log::info('profile.refresh.deferred_account_cooldown', [
                'account_id' => $account->id,
                'profile_id' => $profile->id,
                'job_id' => $jobId,
                'attempt' => $attemptNumber,
                'delay_seconds' => $delay,
            ]);
            $this->release($delay);
            return;
        }

        $status = (int) ($this->simulatedResponse['status'] ?? 200);
        $body = $this->simulatedResponse['body'] ?? [];

        // 1. 429 Rate Limit -> cool down ONLY this account & retry later (with jitter if Retry-After is missing)
        if ($status === 429) {
            $rawRetryAfter = $body['retry_after'] ?? null;
            $retryAfter = is_numeric($rawRetryAfter) && (int) $rawRetryAfter > 0
                ? (int) $rawRetryAfter
                : random_int(15, 45);

            $account->consecutive_429s += 1;
            $account->rate_limited_until = now()->addSeconds($retryAfter);
            $account->save();

            $service->recordFailure(
                $profile,
                $jobId,
                $attemptNumber,
                'rate_limited',
                429,
                'RATE_LIMITED',
                $body['message'] ?? 'Upstream 429 Too Many Requests',
                $startedAt,
                clearPending: false
            );

            $this->release($retryAfter);
            return;
        }

        // 2. Timeout / 5xx Temporary Server Error -> bounded exponential backoff
        if ($status === 408 || $status >= 500) {
            $errorCode = $status === 408 ? 'TIMEOUT' : "HTTP_{$status}";
            $service->recordFailure(
                $profile,
                $jobId,
                $attemptNumber,
                $status === 408 ? 'timeout' : 'temporary_error',
                $status,
                $errorCode,
                $body['message'] ?? 'Temporary upstream error',
                $startedAt,
                clearPending: $attemptNumber >= $this->tries
            );

            $delay = $this->backoff[min($attemptNumber - 1, count($this->backoff) - 1)];
            $this->release($delay);
            return;
        }

        // 3. Permanent 4xx Failure (400/401/403/404) -> fail immediately, no retry
        if ($status >= 400 && $status < 500) {
            $service->recordFailure(
                $profile,
                $jobId,
                $attemptNumber,
                'permanent_error',
                $status,
                "HTTP_{$status}",
                $body['message'] ?? 'Permanent upstream client error',
                $startedAt,
                clearPending: true
            );

            $this->fail(new RuntimeException("Permanent HTTP {$status} error for profile {$profile->id}"));
            return;
        }

        // 4. Valid 200 response -> clear account cooldown & apply payload
        if ($account->consecutive_429s > 0 || $account->rate_limited_until !== null) {
            $account->consecutive_429s = 0;
            $account->rate_limited_until = null;
            $account->save();
        }

        try {
            $service->applyPayload($profile, $body, $jobId, $attemptNumber, $startedAt);
        } catch (RuntimeException $e) {
            // Malformed payload is a permanent contract error -> do not retry
            $this->fail($e);
        }
    }
}
