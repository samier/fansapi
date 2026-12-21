<?php

namespace App\Upstream;

/** A response that has passed validation. Nothing else may be written to a profile. */
final readonly class ProfileSnapshot
{
    /** @param array<string, mixed> $fields optional profile columns that were present in the response */
    public function __construct(
        public int $likes,
        public int $revision,
        public array $fields = [],
    ) {}
}
