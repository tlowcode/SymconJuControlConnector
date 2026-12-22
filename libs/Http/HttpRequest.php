<?php

declare(strict_types=1);

namespace JuControl\Http;

final readonly class HttpRequest
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers = [],
        public ?string $body = null,
        public ?int $timeout = null,
        public ?int $connectTimeout = null,
        public ?bool $verifySsl = null,
        public ?string $basicAuthUser = null,
        public ?string $basicAuthPassword = null,
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public static function get(
        string $url,
        array $headers = [],
        ?int $timeout = null,
        ?int $connectTimeout = null,
        ?bool $verifySsl = null,
        ?string $basicAuthUser = null,
        ?string $basicAuthPassword = null,
    ): self {
        return new self(
            method: 'GET',
            url: $url,
            headers: $headers,
            body: null,
            timeout: $timeout,
            connectTimeout: $connectTimeout,
            verifySsl: $verifySsl,
            basicAuthUser: $basicAuthUser,
            basicAuthPassword: $basicAuthPassword,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public static function post(
        string $url,
        ?string $body = null,
        array $headers = [],
        ?int $timeout = null,
        ?int $connectTimeout = null,
        ?bool $verifySsl = null,
        ?string $basicAuthUser = null,
        ?string $basicAuthPassword = null,
    ): self {
        return new self(
            method: 'POST',
            url: $url,
            headers: $headers,
            body: $body,
            timeout: $timeout,
            connectTimeout: $connectTimeout,
            verifySsl: $verifySsl,
            basicAuthUser: $basicAuthUser,
            basicAuthPassword: $basicAuthPassword,
        );
    }
}
