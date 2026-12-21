<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    protected $guarded = [];

    protected $casts = [
        'likes' => 'integer',
        'revision' => 'integer',
        'is_verified' => 'boolean',
        'details' => 'array',
        'joined_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'last_attempt_at' => 'datetime',
        'last_success_at' => 'datetime',
        'last_failure_at' => 'datetime',
        'next_refresh_at' => 'datetime',
        'refresh_queued_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'name' => $this->name,
            'about' => $this->about,
        ];
    }
}
