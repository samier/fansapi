<?php

namespace App\Upstream;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/** Response sink that aborts the transfer at a byte limit, so one bad response cannot exhaust a worker's RAM. */
class CappedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    public bool $overflowed = false;

    private StreamInterface $stream;

    private int $written = 0;

    public function __construct(private readonly int $limit)
    {
        $this->stream = Utils::streamFor(fopen('php://temp', 'w+b'));
    }

    public function write($string): int
    {
        $this->written += strlen($string);

        if ($this->written > $this->limit) {
            $this->overflowed = true;

            return 0; // curl treats a short write as an error and drops the connection
        }

        return $this->stream->write($string);
    }
}
