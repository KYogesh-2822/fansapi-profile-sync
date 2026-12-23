<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Profile extends Model
{
    protected $fillable = [
        'account_id',
        'external_id',
        'username',
        'likes_count',
        'last_revision',
        'last_attempted_at',
        'last_refreshed_at',
        'last_failed_at',
        'last_failure_code',
        'last_failure_reason',
        'source_updated_at',
        'next_refresh_at',
        'refresh_pending_at',
    ];

    protected function casts(): array
    {
        return [
            'likes_count' => 'integer',
            'last_revision' => 'integer',
            'last_attempted_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'source_updated_at' => 'datetime',
            'next_refresh_at' => 'datetime',
            'refresh_pending_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }

    public static function refreshIntervalHoursForLikes(int $likesCount): int
    {
        return $likesCount > 100_000 ? 24 : 72;
    }
}
