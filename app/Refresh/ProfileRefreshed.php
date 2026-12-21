<?php

namespace App\Refresh;

/** Fired after the new data has been committed and before the job is acknowledged. */
final readonly class ProfileRefreshed
{
    public function __construct(public int $profileId, public string $username) {}
}
