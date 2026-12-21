<?php

namespace App\Refresh;

use App\Upstream\UpstreamFailure;

/** What one attempt did, and what the queue should do next. */
final readonly class AttemptResult
{
    private function __construct(
        public string $outcome,
        public ?int $retryInSeconds = null,
        public ?UpstreamFailure $failure = null,
    ) {}

    /** The job is finished. Only "refreshed" and "unchanged" mean the profile is fresh. */
    public static function done(string $outcome): self
    {
        return new self($outcome);
    }

    public static function retry(string $outcome, int $seconds, ?UpstreamFailure $failure = null): self
    {
        return new self($outcome, max(1, $seconds), $failure);
    }

    public static function failed(UpstreamFailure $failure): self
    {
        return new self('failed', null, $failure);
    }

    public function isFresh(): bool
    {
        return in_array($this->outcome, ['refreshed', 'unchanged'], true);
    }
}
