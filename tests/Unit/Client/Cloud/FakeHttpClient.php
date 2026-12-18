<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Client\Cloud;

use JuControl\Http\HttpClientInterface;
use JuControl\Http\HttpException;
use JuControl\Http\HttpRequest;
use JuControl\Http\HttpResponse;
use RuntimeException;

final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse|HttpException|callable(HttpRequest): (HttpResponse|HttpException)> */
    private array $queue = [];

    /**
     * @param HttpResponse|HttpException|callable(HttpRequest): (HttpResponse|HttpException) $item
     */
    public function enqueue(HttpResponse|HttpException|callable $item): void
    {
        $this->queue[] = $item;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueueJson(array $payload, int $statusCode = 200, float $durationMs = 5.0): void
    {
        $this->enqueue(new HttpResponse(
            statusCode: $statusCode,
            headers: ['Content-Type' => 'application/json'],
            body: json_encode($payload, JSON_THROW_ON_ERROR),
            durationMs: $durationMs,
        ));
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;

        if ($this->queue === []) {
            throw new RuntimeException('FakeHttpClient queue is empty for URL: ' . $request->url);
        }

        $next = array_shift($this->queue);
        if (is_callable($next)) {
            $next = $next($request);
        }

        if ($next instanceof HttpException) {
            throw $next;
        }

        return $next;
    }
}
