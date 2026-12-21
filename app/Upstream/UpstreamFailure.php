<?php

namespace App\Upstream;

use RuntimeException;

/**
 * Messages are written by us and never contain headers, bodies or URLs, so they are safe to store and log.
 */
class UpstreamFailure extends RuntimeException
{
    public function __construct(
        public readonly FailureKind $kind,
        string $message,
        public readonly ?int $status = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self(FailureKind::InvalidResponse, $message, 200);
    }
}
