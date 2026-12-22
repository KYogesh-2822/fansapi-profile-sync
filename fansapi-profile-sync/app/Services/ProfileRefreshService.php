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

        // 1. Strict response-format validation
        $data = $payload["data"] ?? null;
        if (
            !is_array($data) ||
            !isset($data["likes_count"], $data["source_updated_at"]) ||
            !is_int($data["likes_count"]) ||
            $data["likes_count"] < 0
        ) {
            $this->recordFailure(
                $profile,
                $jobId,
                $attemptNumber,
                "permanent_error",
                422,
                "INVALID_RESPONSE_FORMAT",
                "Response payload missing required data.likes_count (int) or data.source_updated_at.",
                $startedAt
            );

            throw new RuntimeException("INVALID_RESPONSE_FORMAT: Malformed profile payload.");
        }

        $incomingSourceAt = CarbonImmutable::parse($data["source_updated_at"]);
        $intervalHours = Profile::refreshIntervalHoursForLikes($data["likes_count"]);
        $nextRefreshAt = $now->addHours($intervalHours);

        $outcome = DB::transaction(function () use (
            $profile,
            $data,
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

            // 2. Out-of-order / stale response guard
            if ($locked->source_updated_at !== null && $incomingSourceAt->lte($locked->source_updated_at)) {
                $locked->refresh_pending_at = null;
                $locked->save();

                RefreshAttempt::create([
                    "account_id" => $locked->account_id,
                    "profile_id" => $locked->id,
                    "job_id" => $jobId,
                    "attempt_number" => $attemptNumber,
                    "status" => "stale_ignored",
                    "http_status" => 200,
                    "error_code" => "STALE_RESPONSE",
                    "error_message" => "Incoming source_updated_at is older than or equal to stored state.",
                    "started_at" => $startedAt,
                    "finished_at" => $now,
                ]);

                return "stale_ignored";
            }

            // 3. Apply valid newer data
            $locked->username = $data["username"] ?? $locked->username;
            $locked->likes_count = $data["likes_count"];
            $locked->source_updated_at = $incomingSourceAt;
            $locked->last_refreshed_at = $now;
            $locked->next_refresh_at = $nextRefreshAt;
            $locked->refresh_pending_at = null;
            $locked->save();

            RefreshAttempt::create([
                "account_id" => $locked->account_id,
                "profile_id" => $locked->id,
                "job_id" => $jobId,
                "attempt_number" => $attemptNumber,
                "status" => "success",
                "http_status" => 200,
                "started_at" => $startedAt,
                "finished_at" => $now,
            ]);

            return "success";
        });

        Log::info("profile.refresh.processed", [
            "account_id" => $profile->account_id,
            "profile_id" => $profile->id,
            "job_id" => $jobId,
            "attempt" => $attemptNumber,
            "outcome" => $outcome,
            "likes_count" => $data["likes_count"],
            "next_refresh_hours" => $intervalHours,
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
                "account_id" => $locked->account_id,
                "profile_id" => $locked->id,
                "job_id" => $jobId,
                "attempt_number" => $attemptNumber,
                "status" => $status,
                "http_status" => $httpStatus,
                "error_code" => $errorCode,
                "error_message" => $errorMessage,
                "started_at" => $startedAt,
                "finished_at" => $now,
            ]);
        });

        Log::warning("profile.refresh.failed", [
            "account_id" => $profile->account_id,
            "profile_id" => $profile->id,
            "job_id" => $jobId,
            "attempt" => $attemptNumber,
            "status" => $status,
            "http_status" => $httpStatus,
            "error_code" => $errorCode,
        ]);
    }
}
