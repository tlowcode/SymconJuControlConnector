<?php

declare(strict_types=1);

namespace JuControl\Tests\Stubs;

/**
 * Ersetzt das JuControlCloudGateway-Modul in Device-Tests. Es nimmt ForwardData entgegen,
 * protokolliert die Anfrage und liefert vorbereitete Antworten. Keine HTTP-Aufrufe.
 */
final class FakeCloudGateway
{
    /** @var list<array<string, mixed>> */
    public array $requests = [];

    /** @var array<string, array<string, mixed>> */
    public array $responses = [];

    public function ForwardData(string $JSONString): string
    {
        $payload = json_decode($JSONString, true, 512, JSON_THROW_ON_ERROR);
        $this->requests[] = $payload;

        $action = (string) ($payload['Action'] ?? '');

        return json_encode($this->responses[$action] ?? ['ok' => true], JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function requestsFor(string $action): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn (array $request): bool => ($request['Action'] ?? '') === $action,
        ));
    }
}
