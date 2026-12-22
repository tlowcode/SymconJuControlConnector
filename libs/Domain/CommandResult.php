<?php

declare(strict_types=1);

namespace JuControl\Domain;

final readonly class CommandResult
{
    /**
     * @param array<string, mixed> $updatedState
     */
    public function __construct(
        public bool $ok,
        public ?string $errorCode = null,
        public ?string $error = null,
        public array $updatedState = [],
    ) {
    }

    /**
     * @param array<string, mixed> $updatedState
     */
    public static function success(array $updatedState = []): self
    {
        return new self(
            ok: true,
            errorCode: null,
            error: null,
            updatedState: $updatedState,
        );
    }

    public static function failure(string $errorCode, string $error): self
    {
        return new self(
            ok: false,
            errorCode: $errorCode,
            error: $error,
            updatedState: [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'errorCode' => $this->errorCode,
            'error' => $this->error,
            'updatedState' => $this->updatedState,
        ];
    }
}
