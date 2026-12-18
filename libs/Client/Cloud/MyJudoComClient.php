<?php

declare(strict_types=1);

namespace JuControl\Client\Cloud;

use InvalidArgumentException;
use JsonException;
use JuControl\Domain\HolidayMode;
use JuControl\Http\HttpClientInterface;
use JuControl\Http\HttpRequest;
use JuControl\Http\SecretSanitizer;

final class MyJudoComClient
{
    public const DEFAULT_BASE_URL = 'https://www.my-judo.com:8124/';

    /** @var (callable(string, string): void)|null */
    private $logger;

    private float $lastLatencyMs = 0.0;

    /**
     * @param (callable(string, string): void)|null $logger
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly TokenStore $tokenStore,
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
        ?callable $logger = null,
    ) {
        $this->logger = $logger;
    }

    public function getLastLatencyMs(): float
    {
        return $this->lastLatencyMs;
    }

    public function login(string $username, string $password): string
    {
        $response = $this->request([
            'group' => 'register',
            'command' => 'login',
            'name' => 'login',
            'user' => $username,
            'password' => md5($password),
            'nohash' => $password,
            'role' => 'customer',
        ], includeToken: false);

        $token = is_string($response['token'] ?? null) ? trim($response['token']) : '';
        if ($token === '') {
            throw new AuthExpiredException('my-judo.com login did not return a valid token.');
        }

        $this->tokenStore->setTokenJudo($token);

        return $token;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function show(): array
    {
        $response = $this->request([
            'group' => 'register',
            'command' => 'show',
            'application' => 'JC',
        ]);

        $data = $response['data'] ?? null;
        if (!is_array($data)) {
            return [];
        }

        return array_values(array_filter($data, static fn (mixed $item): bool => is_array($item)));
    }

    /**
     * @return array<string, mixed>
     */
    public function disconnect(): array
    {
        return $this->request([
            'group' => 'register',
            'command' => 'disconnect',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function connect(string $serialNumber, string $wtuType = 'i-soft plus'): array
    {
        return $this->request([
            'group' => 'register',
            'command' => 'connect',
            'parameter' => $wtuType,
            'serial number' => $serialNumber,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getCombinedData(): array
    {
        return $this->request([
            'group' => 'device',
            'command' => 'combined data',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getServiceDate(): array
    {
        return $this->request([
            'group' => 'contract',
            'command' => 'service date',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setWaterStopValve(bool $close): array
    {
        return $this->request([
            'group' => 'waterstop',
            'command' => 'valve',
            'parameter' => $close ? 'close' : 'open',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setResidualHardness(int $hardnessDh): array
    {
        return $this->request([
            'group' => 'settings',
            'command' => 'residual hardness',
            'parameter' => (string) $hardnessDh,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setAbstractionTime(int $minutes): array
    {
        return $this->request([
            'group' => 'waterstop',
            'command' => 'abstraction time',
            'parameter' => (string) $minutes,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setQuantity(int $liters): array
    {
        return $this->request([
            'group' => 'waterstop',
            'command' => 'quantity',
            'parameter' => (string) $liters,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setFlowRate(int $litersPerHour): array
    {
        return $this->request([
            'group' => 'waterstop',
            'command' => 'flow rate',
            'parameter' => (string) $litersPerHour,
        ]);
    }

    /**
     * F15: Sets vacation mode (0..3) on i-soft plus.
     *
     * @return array<string, mixed>
     */
    public function setVacation(HolidayMode $mode): array
    {
        return $this->request([
            'group' => 'waterstop',
            'command' => 'vacation',
            'parameter' => (string) $mode->value,
        ]);
    }

    /**
     * F15: Starts or stops standby (sleep) mode on i-soft plus.
     *
     * @return array<string, mixed>
     */
    public function setStandby(bool $active): array
    {
        return $this->request([
            'group' => 'waterstop',
            'command' => 'standby',
            'parameter' => $active ? 'start' : 'stop',
        ]);
    }

    /**
     * F15: Sets standby (sleep) duration in hours on i-soft plus.
     *
     * @return array<string, mixed>
     */
    public function setStandbyTime(int $hours): array
    {
        return $this->request([
            'group' => 'waterstop',
            'command' => 'standby time',
            'parameter' => (string) $hours,
        ]);
    }

    /**
     * F15: Reads waterstop state on i-soft plus.
     *
     * @return array<string, mixed>
     */
    public function getWaterstopState(): array
    {
        return $this->request([
            'group' => 'state',
            'command' => 'waterstop state',
        ]);
    }

    /**
     * F15: Reads event list entries on i-soft plus.
     *
     * @return array<string, mixed>
     */
    public function getEventList(int $line = 0, int $offset = 0): array
    {
        return $this->request([
            'group' => 'state',
            'command' => 'event list',
            'line' => (string) $line,
            'offset' => (string) $offset,
        ]);
    }

    /**
     * F15: Reads water consumption (`daily`, `weekly`, `monthly`, `yearly`) on i-soft plus.
     *
     * @return array<string, mixed>
     */
    public function getWaterConsumption(string $period): array
    {
        $allowed = ['daily', 'weekly', 'monthly', 'yearly'];
        if (!in_array($period, $allowed, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported consumption period: %s', $period));
        }

        return $this->request([
            'group' => 'consumption',
            'command' => 'water ' . $period,
        ]);
    }

    /**
     * F4 / F15: Writes salt stock quantity (in grams) on i-soft plus.
     *
     * @return array<string, mixed>
     */
    public function setSaltQuantity(int $grams): array
    {
        return $this->request([
            'group' => 'consumption',
            'command' => 'salt quantity',
            'parameter' => (string) $grams,
        ]);
    }

    /**
     * @param array<string, string|int> $params
     * @return array<string, mixed>
     */
    private function request(array $params, bool $includeToken = true): array
    {
        if ($includeToken) {
            $token = $this->tokenStore->getTokenJudo();
            if ($token === null) {
                throw new AuthExpiredException('No active my-judo.com token available.');
            }
            $params = array_merge(['token' => $token], $params);
        }

        $url = $this->baseUrl . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $this->log('MyJudoComClient.Request', SecretSanitizer::sanitizeUrl($url));

        $response = $this->httpClient->send(HttpRequest::get($url));
        $this->lastLatencyMs = $response->durationMs;

        if ($response->isAuthError()) {
            throw new AuthExpiredException(sprintf('my-judo.com returned HTTP %d.', $response->statusCode));
        }

        if (!$response->isSuccess()) {
            throw new CloudApiException(sprintf('my-judo.com returned HTTP %d.', $response->statusCode));
        }

        try {
            $decoded = $response->decodeJson();
        } catch (JsonException $e) {
            throw new CloudApiException('Invalid JSON response from my-judo.com: ' . $e->getMessage(), 0, $e);
        }

        $dataString = is_string($decoded['data'] ?? null) ? strtolower(trim($decoded['data'])) : '';
        if ($dataString === 'not logged in' || $dataString === 'login failed') {
            throw new AuthExpiredException('my-judo.com session expired or not logged in.');
        }

        $status = strtolower((string) ($decoded['status'] ?? ''));
        if ($status !== 'ok') {
            throw new CloudApiException(sprintf(
                'my-judo.com error response (status=%s): %s',
                $status !== '' ? $status : 'unknown',
                SecretSanitizer::sanitizeString($dataString !== '' ? $dataString : 'unknown error'),
            ));
        }

        return $decoded;
    }

    private function log(string $topic, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($topic, SecretSanitizer::sanitizeString($message));
        }
    }
}
