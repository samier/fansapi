<?php

namespace App\Upstream;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** One HTTP call in, one validated snapshot or one classified UpstreamFailure out. It never retries. */
class ProfileClient
{
    public function __construct(private readonly SnapshotParser $parser) {}

    public function fetch(string $username): ProfileSnapshot
    {
        $live = config('refresh.driver') === 'onlyfansapi';

        if ($live && blank(config('refresh.key'))) {
            throw new UpstreamFailure(FailureKind::Misconfigured, 'UPSTREAM_API_KEY is not set');
        }

        $startedAt = now()->getTimestampMs();
        $body = $this->get($username, $live && config('refresh.fresh') ? ['fresh' => 'true'] : []);
        $json = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw UpstreamFailure::invalid($body === '' ? 'response body is empty' : 'response is not valid JSON');
        }

        return $live
            ? $this->parser->onlyFansApi($json, $username, $startedAt)
            : $this->parser->generic($json, $username);
    }

    private function get(string $username, array $query): string
    {
        $sink = new CappedStream(config('refresh.max_body_bytes'));

        try {
            $response = Http::acceptJson()
                ->when(config('refresh.key'), fn ($http, $key) => $http->withToken($key))
                ->connectTimeout(config('refresh.connect_timeout'))
                ->timeout(config('refresh.http_timeout'))
                ->withOptions(['sink' => $sink, 'allow_redirects' => false])
                ->get(config('refresh.url').'/profiles/'.rawurlencode($username), $query);
        } catch (Throwable $e) {
            if ($e instanceof RequestException) {
                // An error status whose body was cut off or too large. It is still that error, so it is classified
                // by its status. The exception's own message quotes the body, so it is not reused.
                throw $this->classify($e->response);
            }
            if ($sink->overflowed) {
                throw UpstreamFailure::invalid('response is larger than the allowed size');
            }
            if ($e instanceof ConnectionException) {
                // The original message contains the URL, so it is not reused.
                throw new UpstreamFailure(FailureKind::Timeout, 'upstream did not answer in time');
            }
            throw $e;
        }

        if ($response->status() !== 200) {
            throw $this->classify($response);
        }

        return $response->body();
    }

    private function classify(Response $response): UpstreamFailure
    {
        $status = $response->status();

        $kind = match (true) {
            $status === 429 => FailureKind::RateLimited,
            $status === 408, $status >= 500 => FailureKind::ServerError,
            in_array($status, [401, 402, 403], true) => FailureKind::AccountBlocked,
            $status >= 400 => FailureKind::Permanent,
            default => FailureKind::InvalidResponse, // 204, redirects and other surprises
        };

        return new UpstreamFailure($kind, "upstream returned HTTP {$status}", $status, $this->retryAfter($response));
    }

    /**
     * Retry-After may be whole seconds or an HTTP date. Anything else is treated as absent. The date is parsed
     * against the HTTP formats only: strtotime() reads "-5" or "tomorrow" as a time and would pause the account.
     */
    private function retryAfter(Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        if (ctype_digit($value)) {
            return (int) $value;
        }

        foreach (['D, d M Y H:i:s \\G\\M\\T', 'l, d-M-y H:i:s \\G\\M\\T'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));

            if ($date !== false && DateTimeImmutable::getLastErrors() === false) {
                return max(0, $date->getTimestamp() - now()->getTimestamp());
            }
        }

        return null;
    }
}
