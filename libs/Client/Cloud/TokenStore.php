<?php

declare(strict_types=1);

namespace JuControl\Client\Cloud;

final class TokenStore
{
    /** @var (callable(self): void)|null */
    private $onChange;

    /**
     * @param (callable(self): void)|null $onChange
     */
    public function __construct(
        private ?string $tokenKnm = null,
        private ?string $tokenJudo = null,
        ?callable $onChange = null,
    ) {
        $this->onChange = $onChange;
    }

    public function getTokenKnm(): ?string
    {
        return $this->tokenKnm;
    }

    public function setTokenKnm(?string $token): void
    {
        $normalized = $token !== null && trim($token) !== '' ? trim($token) : null;
        if ($normalized === $this->tokenKnm) {
            return;
        }
        $this->tokenKnm = $normalized;
        $this->notify();
    }

    public function getTokenJudo(): ?string
    {
        return $this->tokenJudo;
    }

    public function setTokenJudo(?string $token): void
    {
        $normalized = $token !== null && trim($token) !== '' ? trim($token) : null;
        if ($normalized === $this->tokenJudo) {
            return;
        }
        $this->tokenJudo = $normalized;
        $this->notify();
    }

    private function notify(): void
    {
        if ($this->onChange !== null) {
            ($this->onChange)($this);
        }
    }
}
