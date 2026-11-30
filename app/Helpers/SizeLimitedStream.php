<?php

namespace App\Helpers;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * In-memory stream that refuses any write past $maxBytes. Used as a Guzzle sink, the failed write
 * makes cURL stop the transfer, so no more than $maxBytes of a response body is ever kept.
 */
final class SizeLimitedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private bool $exceeded = false;

    public function __construct(private int $maxBytes)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
    }

    public function write(string $string): int
    {
        if ($this->stream->getSize() + strlen($string) > $this->maxBytes) {
            $this->exceeded = true;

            throw new \RuntimeException('The response body is larger than the allowed size.');
        }

        return $this->stream->write($string);
    }

    /** True once a write was refused because it would pass the limit. */
    public function exceeded(): bool
    {
        return $this->exceeded;
    }
}
