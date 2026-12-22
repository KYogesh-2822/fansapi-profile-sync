<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    protected $fillable = [
        'name',
        'external_key',
        'rate_limited_until',
        'consecutive_429s',
    ];

    protected function casts(): array
    {
        return [
            'rate_limited_until' => 'datetime',
        ];
    }

    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class);
    }

    public function isRateLimited(): bool
    {
        return $this->rate_limited_until !== null && $this->rate_limited_until->isFuture();
    }
}