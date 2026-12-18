<?php

declare(strict_types=1);

namespace JuControl\Client\Cloud;

use InvalidArgumentException;
use JsonException;
use JuControl\Codec\BinaryHelper;
use JuControl\Codec\ISoftSafeCodec;
use JuControl\Domain\CommandResult;
use JuControl\Domain\WaterScene;
use JuControl\Http\HttpClientInterface;
use JuControl\Http\HttpRequest;
use JuControl\Http\SecretSanitizer;

final class MyJudoEuClient
{
    public const DEFAULT_BASE_URL = 'https://www.myjudo.eu:443/interface/';
    private const MAX_CHART_RETRIES = 4;
    private const CHART_RETRY_DELAY_MS = 2000;

    /** @var (callable(string, string): void)|null */
    private $logger;

    private float $lastLatencyMs = 0.0;

    /**
     * @param (callable(string, string): void)|null $logger
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly TokenStore $tokenStore,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly string $baseUrl = self::DEFAULT_BASE_URL,
        ?callable $logger = null,
    ) {
        $this->logger = $logger;
    }

    public function getLastLatencyMs(): float
    {
        return $this->lastLatencyMs;
    }

    public function login(string $username, string $password, string $language = 'de'): string
    {
        $response = $this->request([
            'group' => 'register',
            'command' => 'login',
            'name' => 'login',
            'user' => $username,
            'password' => md5($password),
            'nohash' => $password,
            'role' => 'customer',
            'application' => 'JC',
            'language' => $language,
        ], includeToken: false);

        $token = is_string($response['token'] ?? null) ? trim($response['token']) : '';
        if ($token === '') {
            throw new AuthExpiredException('myjudo.eu login did not return a valid token.');
        }

        $this->tokenStore->setTokenKnm($token);

        return $token;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getDeviceData(): array
    {
        $response = $this->request([
            'group' => 'register',
            'command' => 'get device data',
        ]);

        $data = $response['data'] ?? null;
        if (!is_array($data)) {
            return [];
        }

        return array_values(array_filter($data, static fn (mixed $item): bool => is_array($item)));
    }

    /**
     * Synchronizes OptiSoft devices discovered via my-judo.com `show` into myjudo.eu.
     *
     * @param list<array<string, mixed>> $devices
     * @return array<string, mixed>
     */
    public function syncJudoDevice(array $devices = []): array
    {
        $params = [
            'group' => 'register',
            'command' => 'sync_judo_device',
        ];
        if ($devices !== []) {
            $params['data'] = $devices;
        }

        return $this->request($params);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptiSoftWaterScene(string $serialNumber): array
    {
        return $this->request([
            'group' => 'register',
            'command' => 'get_optisoft_waterscene',
            'serialnumber' => $serialNumber,
        ]);
    }

    /**
     * F3: Fetches consumption chart data (day/week/month/year) with up to 4 retries (2 s each)
     * when the server responds with status "requested".
     */
    public function getChartData(string $serialNumber, string $period, string $date): CommandResult
    {
        $allowedPeriods = ['day', 'week', 'month', 'year'];
        if (!in_array($period, $allowedPeriods, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported chart period: %s', $period));
        }

        for ($attempt = 0; $attempt <= self::MAX_CHART_RETRIES; $attempt++) {
            $response = $this->request([
                'group' => 'register',
                'command' => 'get_chart_data',
                'serialnumber' => $serialNumber,
                'parameter' => $period,
                'date' => $date,
                'init' => '0',
            ], allowRequestedStatus: true);

            $status = strtolower((string) ($response['status'] ?? ''));
            if ($status === 'requested') {
                if ($attempt < self::MAX_CHART_RETRIES) {
                    $this->clock->sleepMs(self::CHART_RETRY_DELAY_MS);
                    continue;
                }

                return CommandResult::failure('data_pending', 'Chart data still pending after maximum retries.');
            }

            $hex = is_string($response['data'] ?? null) ? $response['data'] : '';
            $values = BinaryHelper::decodeChartData($hex, $period === 'day');

            return CommandResult::success([
                'period' => $period,
                'date' => $date,
                'values' => $values,
                'total' => array_sum($values),
                'wd' => $response['wd'] ?? null,
            ]);
        }

        return CommandResult::failure('data_pending', 'Chart data still pending after maximum retries.');
    }

    /**
     * F2: Fetches event/error message history.
     *
     * @return list<array<string, mixed>>
     */
    public function getErrorMessages(): array
    {
        $response = $this->request([
            'group' => 'register',
            'command' => 'get error messages',
        ]);

        $data = $response['data'] ?? null;
        if (!is_array($data)) {
            return [];
        }

        return array_values(array_filter($data, static fn (mixed $item): bool => is_array($item)));
    }

    /**
     * F2: Fetches unconfirmed error messages.
     *
     * @return list<array<string, mixed>>
     */
    public function getUnconfirmedErrorMessages(): array
    {
        $response = $this->request([
            'group' => 'register',
            'command' => 'get unconfirmed error messages',
        ]);

        $data = $response['data'] ?? null;
        if (!is_array($data)) {
            return [];
        }

        return array_values(array_filter($data, static fn (mixed $item): bool => is_array($item)));
    }

    /**
     * F2: Confirms (acknowledges) an error message by ID.
     */
    public function confirmErrorMessage(string $errorMessageId): bool
    {
        $this->request([
            'group' => 'register',
            'command' => 'confirm_error_message',
            'error_message_id' => $errorMessageId,
        ]);

        return true;
    }

    /**
     * F11: Read-only firmware update check. Never triggers firmware installation.
     *
     * @return array{available: bool, version: ?string}
     */
    public function checkUpdate(string $serialNumber, string $deviceType, string $language = 'de'): array
    {
        $response = $this->request([
            'group' => 'register',
            'command' => 'check-update',
            'serial_number' => $serialNumber,
            'parameter' => $deviceType,
            'l' => $language,
        ]);

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $available = (bool) ($data['available'] ?? false);
        $version = is_string($data['device']['version'] ?? null) ? $data['device']['version'] : null;

        return [
            'available' => $available,
            'version' => $version,
        ];
    }

    /**
     * Executes a `write data` register command on myjudo.eu.
     * Note (K11): Index 73 opens the leakage protection valve AND ends holiday and sleep mode.
     * Index 1000 (firmware update) is intentionally blocked.
     *
     * @param array<string, string|int> $extraParams
     * @return array<string, mixed>
     */
    public function writeData(
        string $serialNumber,
        string $deviceType,
        string $deviceAddress,
        int $index,
        string $data = '',
        array $extraParams = [],
    ): array {
        if ($index === 1000) {
            throw new InvalidArgumentException('Firmware update command (index 1000) is not permitted.');
        }

        $params = array_merge([
            'group' => 'register',
            'command' => 'write data',
            'serial_number' => $serialNumber,
            'dt' => $deviceType,
            'da' => $deviceAddress,
            'index' => (string) $index,
            'data' => $data,
            'role' => 'customer',
        ], $extraParams);

        return $this->request($params);
    }

    /**
     * F4: Writes salt stock in grams (Index 94, uint16 LE hex).
     *
     * @return array<string, mixed>
     */
    public function writeSaltStock(string $serialNumber, string $deviceType, string $deviceAddress, int $grams): array
    {
        return $this->writeData(
            serialNumber: $serialNumber,
            deviceType: $deviceType,
            deviceAddress: $deviceAddress,
            index: 94,
            data: ISoftSafeCodec::encodeSaltGramsLe($grams),
        );
    }

    /**
     * F6: Starts UPS battery test (Index 93, data="1").
     *
     * @return array<string, mixed>
     */
    public function startBatteryTest(string $serialNumber, string $deviceType, string $deviceAddress): array
    {
        return $this->writeData(
            serialNumber: $serialNumber,
            deviceType: $deviceType,
            deviceAddress: $deviceAddress,
            index: 93,
            data: '1',
        );
    }

    /**
     * F7: Starts micro-leakage test (Index 115, empty data).
     *
     * @return array<string, mixed>
     */
    public function startMicroLeakTest(string $serialNumber, string $deviceType, string $deviceAddress): array
    {
        return $this->writeData(
            serialNumber: $serialNumber,
            deviceType: $deviceType,
            deviceAddress: $deviceAddress,
            index: 115,
            data: '',
        );
    }

    /**
     * F7: Updates micro-leakage auto & action bits via Read-Modify-Write on 792/18 (Index 77).
     *
     * @return array<string, mixed>
     */
    public function writeMicroLeakConfig(
        string $serialNumber,
        string $deviceType,
        string $deviceAddress,
        int $currentByte18,
        bool $auto,
        bool $closeOnLeak,
    ): array {
        return $this->writeData(
            serialNumber: $serialNumber,
            deviceType: $deviceType,
            deviceAddress: $deviceAddress,
            index: 77,
            data: ISoftSafeCodec::encodeMicroLeakConfigRmw($currentByte18, $auto, $closeOnLeak),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function setWaterSceneHardness(string $serialNumber, WaterScene $scene, int $hardnessDh): array
    {
        return $this->request([
            'group' => 'register',
            'command' => 'set waterscene ' . $scene->apiSlug(),
            'serialnumber' => $serialNumber,
            'parameter' => (string) $hardnessDh,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setWaterSceneTime(string $serialNumber, WaterScene $scene, int $hours): array
    {
        $command = match ($scene) {
            WaterScene::Shower => 'set_waterscene_time',
            WaterScene::Watering => 'set_waterscene_time_garden',
            WaterScene::Heater => 'set_waterscene_time_heater',
            WaterScene::Washing => 'set_waterscene_time_washing',
            WaterScene::Normal => throw new InvalidArgumentException('Normal scene has no duration.'),
        };

        return $this->request([
            'group' => 'register',
            'command' => $command,
            'serialnumber' => $serialNumber,
            'parameter' => (string) $hours,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setOptiSoftWaterScene(string $serialNumber, WaterScene $scene): array
    {
        return $this->request([
            'group' => 'register',
            'command' => 'set_optisoft_waterscene',
            'serialnumber' => $serialNumber,
            'parameter' => $scene->apiSlug(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setOptiSoftWaterHardness(string $serialNumber, int $hardnessDh): array
    {
        return $this->request([
            'group' => 'register',
            'command' => 'set_optisoft_waterhardness',
            'serialnumber' => $serialNumber,
            'parameter' => (string) $hardnessDh,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function setOptiSoftWaterSceneTime(string $serialNumber, WaterScene $scene, int $hours): array
    {
        $command = match ($scene) {
            WaterScene::Shower => 'set_optisoft_waterscene_time',
            WaterScene::Watering => 'set_optisoft_waterscene_time_garden',
            WaterScene::Heater => 'set_optisoft_waterscene_time_heater',
            WaterScene::Washing => 'set_optisoft_waterscene_time_washing',
            WaterScene::Normal => throw new InvalidArgumentException('Normal scene has no duration.'),
        };

        return $this->request([
            'group' => 'register',
            'command' => $command,
            'serialnumber' => $serialNumber,
            'parameter' => (string) $hours,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function request(array $params, bool $includeToken = true, bool $allowRequestedStatus = false): array
    {
        if ($includeToken) {
            $token = $this->tokenStore->getTokenKnm();
            if ($token === null) {
                throw new AuthExpiredException('No active myjudo.eu token available.');
            }
            $params = array_merge(['token' => $token], $params);
        }

        $url = $this->baseUrl . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $this->log('MyJudoEuClient.Request', SecretSanitizer::sanitizeUrl($url));

        $response = $this->httpClient->send(HttpRequest::get($url));
        $this->lastLatencyMs = $response->durationMs;

        if ($response->isAuthError()) {
            throw new AuthExpiredException(sprintf('myjudo.eu returned HTTP %d.', $response->statusCode));
        }

        if (!$response->isSuccess()) {
            throw new CloudApiException(sprintf('myjudo.eu returned HTTP %d.', $response->statusCode));
        }

        try {
            $decoded = $response->decodeJson();
        } catch (JsonException $e) {
            throw new CloudApiException('Invalid JSON response from myjudo.eu: ' . $e->getMessage(), 0, $e);
        }

        // Token rotation: every response carrying a new token updates the TokenStore
        if (is_string($decoded['token'] ?? null) && trim($decoded['token']) !== '') {
            $this->tokenStore->setTokenKnm($decoded['token']);
        }

        $status = strtolower((string) ($decoded['status'] ?? ''));
        $dataString = is_string($decoded['data'] ?? null) ? strtolower(trim($decoded['data'])) : '';

        if ($dataString === 'login failed' || $dataString === 'not logged in' || str_contains($dataString, 'invalid token')) {
            throw new AuthExpiredException('myjudo.eu session expired or login failed.');
        }

        if ($status === 'ok') {
            return $decoded;
        }

        if ($allowRequestedStatus && $status === 'requested') {
            return $decoded;
        }

        if ($status === 'error' && ($dataString === '' || str_contains($dataString, 'token') || str_contains($dataString, 'login'))) {
            throw new AuthExpiredException('myjudo.eu returned authentication error.');
        }

        throw new CloudApiException(sprintf(
            'myjudo.eu error response (status=%s): %s',
            $status !== '' ? $status : 'unknown',
            SecretSanitizer::sanitizeString($dataString !== '' ? $dataString : 'unknown error'),
        ));
    }

    private function log(string $topic, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($topic, SecretSanitizer::sanitizeString($message));
        }
    }
}
