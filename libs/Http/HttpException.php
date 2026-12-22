<?php

declare(strict_types=1);

namespace JuControl\Http;

use RuntimeException;
use Throwable;

final class HttpException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $curlErrno = 0,
        public readonly float $durationMs = 0.0,
        public readonly string $sanitizedUrl = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $curlErrno, $previous);
    }
}
