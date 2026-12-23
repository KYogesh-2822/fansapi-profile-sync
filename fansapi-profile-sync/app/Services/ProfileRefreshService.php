<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\RefreshAttempt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ProfileRefreshService
{
    public function applyPayload(
        Profile $profile,
        array $payload,
        ?string $jobId,
        int $attemptNumber,
        CarbonImmutable $startedAt
    ): string {
        $now = CarbonImmutable::now();

        // 1. Dual-format extraction:
        //    - Legacy/current test format: { "data": { "likes_count": 120000, "source_updated_at": "..." } }
        //    - Flat format:                { "likes": 120000, "revision": 10 }
        //    - Nested format:              { "profile": { "likes": 121000 }, "revision": 11 }
        $data = $payload['data'] ?? null;
        $rawLikes = null;
        $username = null;
        $incomingSourceAt = null;
        $incomingRevision = null;

        if (is_array($data) && array_key_exists('likes_count', $data)) {
            $rawLikes = $data['likes_count'];
            $username = $data['username'] ?? null;
            if (isset($data['source_updated_at'])) {
                $incomingSourceAt = CarbonImmutable::parse($data['source_updated_at']);
            }
            if (array_key_exists('revision', $data)) {
                $incomingRevision = $data['revision'];
            }
        } elseif (array_key_exists('likes', $payload)) {
            $rawLikes = $payload['likes'];
            $username = $payload['username'] ?? null;
            if (isset($payload['source_updated_at'])) {
                $incomingSourceAt = CarbonImmutable::parse($payload['source_updated_at']);
            }
            if (array_key_exists('revision', $payload)) {
                $incomingRevision = $payload['revision'];
            }
        } elseif (isset($payload['profile']) && is_array($payload['profile']) && array_key_exists('likes', $payload['profile'])) {
            $rawLikes = $payload['profile']['likes'];
            $username = $payload['profile']['username'] ?? null;
            if (isset($payload['source_updated_at'])) {
                $incomingSourceAt = CarbonImmutable::parse($payload['source_updated_at']);
            }
            if (array_key_exists('revision', $payload)) {
                $incomingRevision = $payload['revision'];
            }
        }

        // Strict validation: explicit integer 0 is valid; null/bool/negative/non-integer rejected
        $likesValid = is_int($rawLikes) && $rawLikes >= 0;
        $revisionValid = $incomingRevision === null || (is_int($incomingRevision) && $incomingRevision >= 0);

        if (! $likesValid || ! $revisionValid || ($incomingSourceAt === null && $incomingRevision === null)) {
            $this->recordFailure(
                $profile,
                $jobId,
                $attemptNumber,
                'permanent_error',
                422,
                'INVALID_RESPONSE_FORMAT',
                'Response payload missing valid non-negative integer likes or version (revision / source_updated_at).',
                $startedAt
            );

            throw new RuntimeException('INVALID_RESPONSE_FORMAT: Malformed profile payload.');
        }

        $likesCount = $rawLikes;
        $intervalHours = Profile::refreshIntervalHoursForLikes($likesCount);
        $nextRefreshAt = $now->addHours($intervalHours);

        $outcome = DB::transaction(function () use (
            $profile,
            $likesCount,
            $username,
            $incomingRevision,
            $incomingSourceAt,
            $nextRefreshAt,
            $jobId,
            $attemptNumber,
            $startedAt,
            $now
        ): string {
            /** @var Profile $locked */
            $locked = Profile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();

            // Always record that an attempt happened
            $locked->last_attempted_at = $now;

            // 2. Out-of-order / stale response guard (revision first, then source_updated_at)
            $isStaleRevision = $incomingRevision !== null && $incomingRevision <= ($locked->last_revision ?? 0);
            $isStaleTimestamp = $incomingSourceAt !== null
                && $locked->source_updated_at !== null
                && $incomingSourceAt->lte($locked->source_updated_at);

            if ($isStaleRevision || $isStaleTimestamp) {
                $locked->refresh_pending_at = null;
                $locked->save();

                RefreshAttempt::create([
                    'account_id' => $locked->account_id,
                    'profile_id' => $locked->id,
                    'job_id' => $jobId,
                    'attempt_number' => $attemptNumber,
                    'status' => 'stale_ignored',
                    'http_status' => 200,
                    'error_code' => 'STALE_RESPONSE',
                    'error_message' => 'Incoming revision or source_updated_at is older than or equal to stored state.',
                    'started_at' => $startedAt,
                    'finished_at' => $now,
                ]);

                return 'stale_ignored';
            }

            // 3. Apply valid newer data
            $locked->username = $username ?? $locked->username;
            $locked->likes_count = $likesCount;
            if ($incomingRevision !== null) {
                $locked->last_revision = $incomingRevision;
            }
            if ($incomingSourceAt !== null) {
                $locked->source_updated_at = $incomingSourceAt;
            }
            $locked->last_refreshed_at = $now;
            $locked->next_refresh_at = $nextRefreshAt;
            $locked->refresh_pending_at = null;
            $locked->save();

            RefreshAttempt::create([
                'account_id' => $locked->account_id,
                'profile_id' => $locked->id,
                'job_id' => $jobId,
                'attempt_number' => $attemptNumber,
                'status' => 'success',
                'http_status' => 200,
                'started_at' => $startedAt,
                'finished_at' => $now,
            ]);

            return 'success';
        });

        Log::info('profile.refresh.processed', [
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'job_id' => $jobId,
            'attempt' => $attemptNumber,
            'outcome' => $outcome,
            'likes_count' => $likesCount,
            'revision' => $incomingRevision,
            'next_refresh_hours' => $intervalHours,
        ]);

        return $outcome;
    }

    public function recordFailure(
        Profile $profile,
        ?string $jobId,
        int $attemptNumber,
        string $status,
        ?int $httpStatus,
        string $errorCode,
        string $errorMessage,
        CarbonImmutable $startedAt,
        bool $clearPending = true
    ): void {
        $now = CarbonImmutable::now();

        DB::transaction(function () use (
            $profile,
            $jobId,
            $attemptNumber,
            $status,
            $httpStatus,
            $errorCode,
            $errorMessage,
            $startedAt,
            $now,
            $clearPending
        ): void {
            /** @var Profile $locked */
            $locked = Profile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();

            // Preserve last_refreshed_at untouched on failure
            $locked->last_attempted_at = $now;
            $locked->last_failed_at = $now;
            $locked->last_failure_code = $errorCode;
            $locked->last_failure_reason = $errorMessage;
            if ($clearPending) {
                $locked->refresh_pending_at = null;
            }
            $locked->save();

            RefreshAttempt::create([
                'account_id' => $locked->account_id,
                'profile_id' => $locked->id,
                'job_id' => $jobId,
                'attempt_number' => $attemptNumber,
                'status' => $status,
                'http_status' => $httpStatus,
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'started_at' => $startedAt,
                'finished_at' => $now,
            ]);
        });

        Log::warning('profile.refresh.failed', [
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'job_id' => $jobId,
            'attempt' => $attemptNumber,
            'status' => $status,
            'http_status' => $httpStatus,
            'error_code' => $errorCode,
        ]);
    }
}
