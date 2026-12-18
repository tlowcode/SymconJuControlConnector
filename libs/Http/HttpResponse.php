<?php

declare(strict_types=1);

namespace JuControl\Http;

use JsonException;

final readonly class HttpResponse
{
    /** @var array<string, string> */
    public array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $statusCode,
        array $headers,
        public string $body,
        public float $durationMs = 0.0,
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower(trim($name))] = trim($value);
        }
        $this->headers = $normalized;
    }

    public function getHeader(string $name): ?string
    {
        $key = strtolower(trim($name));

        return $this->headers[$key] ?? null;
    }

    public function isSuccess(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    public function isAuthError(): bool
    {
        return $this->statusCode === 401 || $this->statusCode === 403;
    }

    public function isRateLimited(): bool
    {
        return $this->statusCode === 429;
    }

    public function getRetryAfterSeconds(?int $now = null): ?int
    {
        $retryAfter = $this->getHeader('retry-after');
        if ($retryAfter === null || $retryAfter === '') {
            return null;
        }

        if (ctype_digit($retryAfter)) {
            return (int) $retryAfter;
        }

        $timestamp = strtotime($retryAfter);
        if ($timestamp === false) {
            return null;
        }

        $current = $now ?? time();

        return max(0, $timestamp - $current);
    }

    /**
     * @return array<mixed>
     * @throws JsonException
     */
    public function decodeJson(): array
    {
        $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new JsonException('Expected JSON object or array.');
        }

        return $decoded;
    }
}
