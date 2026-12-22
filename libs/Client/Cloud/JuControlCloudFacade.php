<?php

declare(strict_types=1);

namespace JuControl\Client\Cloud;

use InvalidArgumentException;
use JuControl\Codec\BinaryHelper;
use JuControl\Codec\ISoftPlusCodec;
use JuControl\Codec\ISoftSafeCodec;
use JuControl\Domain\CommandResult;
use JuControl\Domain\DeviceInfo;
use JuControl\Domain\DeviceState;
use JuControl\Domain\DeviceTypeRegistry;
use JuControl\Domain\HolidayMode;
use JuControl\Domain\TransportType;
use JuControl\Domain\WaterScene;
use JuControl\Http\HttpException;
use JuControl\Http\SecretSanitizer;

final class JuControlCloudFacade
{
    private const HOLIDAY_START_DELAY_MS = 3500;
    private const WATERSCENE_REPEAT_DELAY_MS = 5000;

    /** @var array<string, array<string, mixed>> */
    private array $registerCache = [];

    /** @var array<string, string> */
    private array $deviceAddressCache = [];

    /** @var (callable(string, string): void)|null */
    private $logger;

    /**
     * @param (callable(string, string): void)|null $logger
     */
    public function __construct(
        private readonly MyJudoEuClient $euClient,
        private readonly MyJudoComClient $comClient,
        private readonly TokenStore $tokenStore,
        private readonly string $username,
        private readonly string $password,
        private readonly bool $enableOptiSoftRelay = true,
        private readonly ISoftSafeCodec $safeCodec = new ISoftSafeCodec(),
        private readonly ISoftPlusCodec $plusCodec = new ISoftPlusCodec(),
        private readonly ClockInterface $clock = new SystemClock(),
        ?callable $logger = null,
    ) {
        $this->logger = $logger;
    }

    /**
     * @param array<string, array<string, mixed>> $cache
     */
    public function seedRegisterCache(array $cache): void
    {
        $this->registerCache = $cache;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getRegisterCache(): array
    {
        return $this->registerCache;
    }

    /**
     * Polls all devices in the account.
     * Lazy-logs into my-judo.com:8124 only if an i-soft plus device is present and relay is enabled.
     * A failure on Port 8124 never prevents i-soft SAFE+ devices from being polled.
     *
     * @return array{devices: list<DeviceState>, optisoftError: ?string}
     */
    public function pollAllDevices(): array
    {
        $rawDevices = $this->withKnmAuth(fn (): array => $this->euClient->getDeviceData());
        $now = $this->clock->now();

        $states = [];
        $optiSoftDevices = [];
        $optiSoftError = null;

        foreach ($rawDevices as $deviceObject) {
            $serialNumber = is_string($deviceObject['serialnumber'] ?? null)
                ? trim($deviceObject['serialnumber'])
                : '';
            $dataContainer = is_array($deviceObject['data'][0] ?? null) ? $deviceObject['data'][0] : [];
            $deviceType = is_string($dataContainer['dt'] ?? null) ? trim($dataContainer['dt']) : '';

            if ($serialNumber !== '' && is_string($dataContainer['da'] ?? null) && $dataContainer['da'] !== '') {
                $this->deviceAddressCache[$serialNumber] = $dataContainer['da'];
            }

            if (DeviceTypeRegistry::isISoftSafeCompatible($deviceType)) {
                $previous = $serialNumber !== '' ? ($this->registerCache[$serialNumber] ?? null) : null;
                $state = $this->safeCodec->decode($deviceObject, $previous, $now);
                if ($serialNumber !== '') {
                    $this->registerCache[$serialNumber] = $state->rawRegisters;
                }
                $states[] = $state;
                continue;
            }

            if (DeviceTypeRegistry::isOptiSoftCompatible($deviceType) || strtolower($deviceType) === 'i-soft plus') {
                $optiSoftDevices[] = [
                    'serialNumber' => $serialNumber,
                    'deviceType' => $deviceType !== '' ? $deviceType : 'i-soft plus',
                    'waterScene' => $deviceObject,
                    'online' => strtolower((string) ($deviceObject['status'] ?? '')) === 'online',
                ];
            }
        }

        if ($optiSoftDevices !== [] && $this->enableOptiSoftRelay) {
            $hasOfflineOptiSoft = false;
            foreach ($optiSoftDevices as $entry) {
                if (!$entry['online']) {
                    $hasOfflineOptiSoft = true;
                    break;
                }
            }

            if ($hasOfflineOptiSoft) {
                $this->syncOptiSoftDevices();
            }

            foreach ($optiSoftDevices as $entry) {
                try {
                    $states[] = $this->pollOptiSoftDevice(
                        $entry['serialNumber'],
                        $entry['deviceType'],
                        $entry['waterScene'],
                        $now,
                    );
                } catch (HttpException|CloudApiException|AuthExpiredException $e) {
                    $optiSoftError = SecretSanitizer::sanitizeString($e->getMessage());
                    $this->log('CloudFacade.OptiSoftError', $optiSoftError);
                }
            }
        }

        return [
            'devices' => $states,
            'optisoftError' => $optiSoftError,
        ];
    }

    /**
     * Polls a single OptiSoft (i-soft plus) device on my-judo.com:8124,
     * applies the contract `service date` fallback when `service date === '0'`,
     * and overlays the active water scene from myjudo.eu `get_optisoft_waterscene`.
     *
     * @param array<string, mixed> $waterSceneFallback
     */
    public function pollOptiSoftDevice(
        string $serialNumber,
        string $deviceType,
        array $waterSceneFallback = [],
        ?int $now = null,
    ): DeviceState {
        $timestamp = $now ?? $this->clock->now();

        $combined = $this->withJudoAuth(function () use ($serialNumber, $deviceType): array {
            $this->comClient->disconnect();
            $this->comClient->connect($serialNumber, $deviceType);
            $data = $this->comClient->getCombinedData();

            $rawServiceDate = is_array($data['data'] ?? null) ? ($data['data']['service date'] ?? null) : null;
            if ($rawServiceDate === '0' || $rawServiceDate === 0) {
                try {
                    $serviceResp = $this->comClient->getServiceDate();
                    if (isset($serviceResp['data']) && is_numeric($serviceResp['data'])) {
                        $lastService = (int) $serviceResp['data'];
                        $initDate = isset($data['data']['init date']) && is_numeric($data['data']['init date'])
                            ? (int) $data['data']['init date']
                            : 0;
                        $baseDate = $lastService > 0 ? $lastService : $initDate;
                        if ($baseDate > 0) {
                            $nextService = strtotime('+1 year', $baseDate);
                            if ($nextService !== false) {
                                $data['data']['service date'] = (string) $nextService;
                            }
                        }
                    }
                } catch (HttpException|CloudApiException $e) {
                    $this->log('CloudFacade.OptiSoftServiceDateError', SecretSanitizer::sanitizeString($e->getMessage()));
                }
            }

            return $data;
        });

        $combined['serial number'] = $combined['serial number'] ?? $serialNumber;
        $combined['wtuType'] = $combined['wtuType'] ?? $deviceType;

        $waterSceneData = $waterSceneFallback;
        if ($serialNumber !== '') {
            try {
                $sceneResp = $this->withKnmAuth(fn (): array => $this->euClient->getOptiSoftWaterScene($serialNumber));
                if (is_array($sceneResp['data'] ?? null)) {
                    $waterSceneData = array_merge($waterSceneData, $sceneResp['data']);
                }
            } catch (HttpException|CloudApiException|AuthExpiredException $e) {
                $this->log('CloudFacade.OptiSoftWaterSceneError', SecretSanitizer::sanitizeString($e->getMessage()));
            }
        }

        return $this->plusCodec->decode($combined, $waterSceneData, $timestamp);
    }

    /**
     * Synchronizes OptiSoft devices from my-judo.com (`show`) to myjudo.eu (`sync_judo_device`).
     * Only executes when `enableOptiSoftRelay` is enabled.
     */
    public function syncOptiSoftDevices(): bool
    {
        if (!$this->enableOptiSoftRelay) {
            return false;
        }

        try {
            $devices = $this->withJudoAuth(fn (): array => $this->comClient->show());
            if ($devices === []) {
                return false;
            }

            $this->withKnmAuth(fn (): array => $this->euClient->syncJudoDevice($devices));

            return true;
        } catch (HttpException|CloudApiException|AuthExpiredException $e) {
            $this->log('CloudFacade.OptiSoftSyncError', SecretSanitizer::sanitizeString($e->getMessage()));

            return false;
        }
    }

    /**
     * Lists all devices in the account as DeviceInfo DTOs (including unsupported families).
     *
     * @return list<DeviceInfo>
     */
    public function listDevices(): array
    {
        $rawDevices = $this->withKnmAuth(fn (): array => $this->euClient->getDeviceData());
        $infos = [];

        foreach ($rawDevices as $deviceObject) {
            $serialNumber = is_string($deviceObject['serialnumber'] ?? null)
                ? trim($deviceObject['serialnumber'])
                : '';
            $dataContainer = is_array($deviceObject['data'][0] ?? null) ? $deviceObject['data'][0] : [];
            $deviceType = is_string($dataContainer['dt'] ?? null) ? trim($dataContainer['dt']) : '';
            $def = DeviceTypeRegistry::resolve($deviceType);

            $online = strtolower((string) ($deviceObject['status'] ?? '')) === 'online';
            $transport = DeviceTypeRegistry::isOptiSoftCompatible($deviceType)
                ? TransportType::CloudOptisoft
                : TransportType::CloudKnm;

            $infos[] = new DeviceInfo(
                serialNumber: $serialNumber,
                deviceType: $deviceType,
                deviceName: $def->name,
                family: $def->family,
                transport: $transport,
                online: $online,
                supported: $def->supported,
                ewuid: is_string($deviceObject['ewuid'] ?? null) ? $deviceObject['ewuid'] : null,
                location: is_string($deviceObject['location'] ?? null) ? $deviceObject['location'] : null,
            );
        }

        return $infos;
    }

    /**
     * Executes a normalized command on the target device.
     *
     * Note (K11): Opening leakage protection / stopping holiday / stopping sleep on SAFE devices
     * uses index 73, which opens the leakage protection valve AND ends holiday and sleep mode.
     *
     * @param array<string, mixed> $context
     */
    public function executeCommand(
        string $serialNumber,
        string $deviceType,
        string $command,
        mixed $value,
        array $context = [],
    ): CommandResult {
        $isOptiSoft = DeviceTypeRegistry::isOptiSoftCompatible($deviceType);

        if ($command === 'start_regeneration' && $value === false) {
            return CommandResult::failure('not_supported', 'Regeneration cannot be stopped once started.');
        }

        if ($command === 'confirm_warning') {
            $id = is_scalar($value) ? (string) $value : '';
            if ($id === '') {
                return CommandResult::failure('invalid_argument', 'Missing warning/error message ID.');
            }
            $this->withKnmAuth(fn (): bool => $this->euClient->confirmErrorMessage($id));

            return CommandResult::success();
        }

        try {
            if ($isOptiSoft) {
                return $this->executeOptiSoftCommand($serialNumber, $deviceType, $command, $value, $context);
            }

            return $this->executeSafeCommand($serialNumber, $deviceType, $command, $value, $context);
        } catch (InvalidArgumentException $e) {
            return CommandResult::failure('invalid_argument', $e->getMessage());
        } catch (HttpException|CloudApiException $e) {
            $msg = SecretSanitizer::sanitizeString($e->getMessage());
            $this->log('CloudFacade.CommandError', $msg);

            return CommandResult::failure('transport_error', $msg);
        }
    }

    /**
     * F3: Fetches consumption chart data with 1x re-auth retry.
     */
    public function getChartData(string $serialNumber, string $period, string $date): CommandResult
    {
        return $this->withKnmAuth(fn (): CommandResult => $this->euClient->getChartData($serialNumber, $period, $date));
    }

    /**
     * F2: Fetches event/error messages with 1x re-auth retry.
     *
     * @return list<array<string, mixed>>
     */
    public function getErrorMessages(): array
    {
        return $this->withKnmAuth(fn (): array => $this->euClient->getErrorMessages());
    }

    /**
     * F11: Read-only firmware update check with 1x re-auth retry.
     *
     * @return array{available: bool, version: ?string}
     */
    public function checkUpdate(string $serialNumber, string $deviceType, string $language = 'de'): array
    {
        return $this->withKnmAuth(fn (): array => $this->euClient->checkUpdate($serialNumber, $deviceType, $language));
    }

    /**
     * Builds an anonymized diagnostic report with redacted credentials, tokens, and hashed serial numbers.
     *
     * @param list<DeviceState> $states
     * @return array<string, mixed>
     */
    public function buildDiagnosticReport(array $states): array
    {
        $devices = [];
        foreach ($states as $state) {
            $rawHex = [];
            foreach ($state->rawRegisters as $regKey => $regVal) {
                if (is_array($regVal) && is_string($regVal['data'] ?? null)) {
                    $rawHex[(string) $regKey] = $regVal['data'];
                }
            }

            $warnings = $state->get('activeWarnings', []);
            $devices[] = [
                'serialHash' => substr(hash('sha256', $state->serialNumber), 0, 8),
                'deviceType' => $state->deviceType,
                'transport' => $state->transport->value,
                'online' => $state->online,
                'swVersion' => $state->get('swVersion'),
                'hwVersion' => $state->get('hwVersion'),
                'warningCount' => is_array($warnings) ? count($warnings) : 0,
                'rawRegisters' => $rawHex,
            ];
        }

        return [
            'generatedAt' => $this->clock->now(),
            'latenciesMs' => [
                'myjudo_eu' => round($this->euClient->getLastLatencyMs(), 2),
                'my_judo_com' => round($this->comClient->getLastLatencyMs(), 2),
            ],
            'deviceCount' => count($devices),
            'devices' => $devices,
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function executeSafeCommand(
        string $serialNumber,
        string $deviceType,
        string $command,
        mixed $value,
        array $context,
    ): CommandResult {
        $da = is_string($context['da'] ?? null) && $context['da'] !== ''
            ? $context['da']
            : ($this->deviceAddressCache[$serialNumber] ?? '0x1');

        switch ($command) {
            case 'set_water_stop':
                $close = (bool) $value;
                $index = $close ? 72 : 73;
                $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, $index));

                return CommandResult::success(['waterStop' => $close]);

            case 'start_regeneration':
                $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, 65));

                return CommandResult::success(['Regeneration' => true]);

            case 'set_hardness_normal':
                // K1: Index 60 requires hex-encoded hardness + action=normal
                $hardness = (int) $value;
                $hex = ISoftSafeCodec::encodeHardnessHex($hardness);
                $this->withKnmAuth(fn (): array => $this->euClient->writeData(
                    $serialNumber,
                    $deviceType,
                    $da,
                    60,
                    $hex,
                    ['action' => 'normal'],
                ));

                return CommandResult::success(['Hardness_Normal' => $hardness, 'targetHardness' => $hardness]);

            case 'set_scene_hardness':
                if (!is_array($value) || !isset($value['scene'], $value['hardness'])) {
                    return CommandResult::failure('invalid_argument', 'Expected scene and hardness.');
                }
                $scene = WaterScene::fromApiSlug((string) $value['scene']);
                $hardness = (int) $value['hardness'];
                $this->withKnmAuth(fn (): array => $this->euClient->setWaterSceneHardness($serialNumber, $scene, $hardness));

                return CommandResult::success();

            case 'set_scene_duration':
                if (!is_array($value) || !isset($value['scene'], $value['hours'])) {
                    return CommandResult::failure('invalid_argument', 'Expected scene and hours.');
                }
                $scene = WaterScene::fromApiSlug((string) $value['scene']);
                $hours = (int) $value['hours'];
                $this->withKnmAuth(fn (): array => $this->euClient->setWaterSceneTime($serialNumber, $scene, $hours));

                return CommandResult::success();

            case 'set_active_scene':
                $scene = WaterScene::from((int) $value);
                $index = $scene->writeIndex();
                $hardness = isset($context['hardness']) && is_numeric($context['hardness'])
                    ? (int) $context['hardness']
                    : 6;
                $durationHours = isset($context['durationHours']) && is_numeric($context['durationHours'])
                    ? (int) $context['durationHours']
                    : 1;

                // K2: Normal (201) expects hex hardness; 202..205 expect decimal hardness + sleeptime + disable_time
                $data = $scene === WaterScene::Normal
                    ? ISoftSafeCodec::encodeHardnessHex($hardness)
                    : (string) $hardness;

                // Ending a scene requires both fields empty, otherwise the cloud keeps reporting it until it expires
                $extra = ['action' => $scene->apiSlug(), 'sleeptime' => '', 'disable_time' => ''];
                if ($scene !== WaterScene::Normal) {
                    $extra['sleeptime'] = (string) $durationHours;
                    $extra['disable_time'] = (string) ($this->clock->now() + ($durationHours * 3600));
                }

                $this->withKnmAuth(fn (): array => $this->euClient->writeData(
                    $serialNumber,
                    $deviceType,
                    $da,
                    $index,
                    $data,
                    $extra,
                ));

                // K8: Webapp repeats water scene write (201..205) once after 5 s
                $this->clock->sleepMs(self::WATERSCENE_REPEAT_DELAY_MS);
                $this->withKnmAuth(fn (): array => $this->euClient->writeData(
                    $serialNumber,
                    $deviceType,
                    $da,
                    $index,
                    $data,
                    $extra,
                ));

                return CommandResult::success(['activeScene' => $scene->value]);

            case 'set_max_period_of_use':
                $minutes = (int) $value;
                $hex = ISoftSafeCodec::encodeUint16Le($minutes);
                $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, 74, $hex));

                return CommandResult::success(['wsMaxPeriodOfUse' => $minutes]);

            case 'set_max_water_flow':
                $flow = (int) $value;
                $hex = ISoftSafeCodec::encodeUint16Le($flow);
                $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, 75, $hex));

                return CommandResult::success(['wsMaxWaterFlow' => $flow]);

            case 'set_max_quantity':
                $quantity = (int) $value;
                $hex = ISoftSafeCodec::encodeUint16Le($quantity);
                $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, 76, $hex));

                return CommandResult::success(['wsMaxQuantity' => $quantity]);

            case 'set_holiday_mode':
                $mode = HolidayMode::from((int) $value);
                $byte18 = $this->resolveCurrentByte18($serialNumber, $context);
                if ($byte18 === null) {
                    return self::leakageRegisterUnknown();
                }
                $hex = ISoftSafeCodec::encodeHolidayModeRmw($byte18, $mode);
                $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, 77, $hex));
                $this->rememberByte18($serialNumber, $hex);

                return CommandResult::success(['wsHolidayMode' => $mode->value]);

            case 'set_holiday_active':
                $activate = (bool) $value;
                if (!$activate) {
                    // K11: Index 73 opens leakage protection and ends holiday & sleep mode
                    $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, 73));

                    return CommandResult::success(['holiday' => false, 'holidayActive' => false]);
                }

                // K5: Two-step holiday start sequence (3/5/9 then empty after 3.5 s)
                $modeInt = isset($context['holidayMode']) && is_numeric($context['holidayMode'])
                    ? (int) $context['holidayMode']
                    : HolidayMode::Mode1->value;
                $mode = HolidayMode::tryFrom($modeInt) ?? HolidayMode::Mode1;
                $sequence = ISoftSafeCodec::encodeHolidayStartSequence($mode);

                foreach ($sequence as $stepIndex => $stepData) {
                    if ($stepIndex > 0) {
                        $this->clock->sleepMs(self::HOLIDAY_START_DELAY_MS);
                    }
                    $this->withKnmAuth(fn (): array => $this->euClient->writeData(
                        $serialNumber,
                        $deviceType,
                        $da,
                        77,
                        $stepData,
                    ));
                }

                return CommandResult::success(['holiday' => true, 'holidayActive' => true]);

            case 'set_sleep_mode':
                $activate = (bool) $value;
                $index = $activate ? 171 : 73;
                $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, $index));

                return CommandResult::success(['sleepMode' => $activate]);

            case 'set_sleep_mode_duration':
                // K7: Sleep duration 1..10 h encoded as hex
                $hours = (int) $value;
                $hex = ISoftSafeCodec::encodeSleepHoursHex($hours);
                $this->withKnmAuth(fn (): array => $this->euClient->writeData($serialNumber, $deviceType, $da, 171, $hex));

                return CommandResult::success(['wsSleepModeDuration' => $hours]);

            case 'set_salt_stock':
                // F4: Salt stock in grams (Index 94, uint16 LE)
                $grams = (int) $value;
                $this->withKnmAuth(fn (): array => $this->euClient->writeSaltStock($serialNumber, $deviceType, $da, $grams));

                return CommandResult::success(['saltGrams' => $grams, 'saltLevel' => (int) round($grams / 1000.0)]);

            case 'start_battery_test':
                // F6: Index 93 data="1"
                $this->withKnmAuth(fn (): array => $this->euClient->startBatteryTest($serialNumber, $deviceType, $da));

                return CommandResult::success();

            case 'start_micro_leak_test':
                // F7: Index 115
                $this->withKnmAuth(fn (): array => $this->euClient->startMicroLeakTest($serialNumber, $deviceType, $da));

                return CommandResult::success();

            case 'set_micro_leak_config':
                if (!is_array($value) || !isset($value['auto'], $value['closeOnLeak'])) {
                    return CommandResult::failure('invalid_argument', 'Expected auto and closeOnLeak booleans.');
                }
                $byte18 = $this->resolveCurrentByte18($serialNumber, $context);
                if ($byte18 === null) {
                    return self::leakageRegisterUnknown();
                }
                $this->withKnmAuth(fn (): array => $this->euClient->writeMicroLeakConfig(
                    $serialNumber,
                    $deviceType,
                    $da,
                    $byte18,
                    (bool) $value['auto'],
                    (bool) $value['closeOnLeak'],
                ));
                $this->rememberByte18(
                    $serialNumber,
                    ISoftSafeCodec::encodeMicroLeakConfigRmw($byte18, (bool) $value['auto'], (bool) $value['closeOnLeak']),
                );

                return CommandResult::success([
                    'microLeakAuto' => (bool) $value['auto'],
                    'microLeakAction' => (bool) $value['closeOnLeak'],
                ]);

            default:
                return CommandResult::failure('unknown_command', sprintf('Unsupported command: %s', $command));
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function executeOptiSoftCommand(
        string $serialNumber,
        string $deviceType,
        string $command,
        mixed $value,
        array $context,
    ): CommandResult {
        if (!$this->enableOptiSoftRelay) {
            return CommandResult::failure('relay_disabled', 'OptiSoft relay (my-judo.com:8124) is disabled.');
        }

        switch ($command) {
            case 'start_regeneration':
                return CommandResult::failure('not_supported', 'Starting regeneration is not supported on i-soft plus.');

            case 'set_water_stop':
                $close = (bool) $value;
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setWaterStopValve($close));

                return CommandResult::success(['waterStop' => $close]);

            case 'set_hardness_normal':
                $hardness = (int) $value;
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setResidualHardness($hardness));
                $this->withKnmAuth(fn (): array => $this->euClient->setOptiSoftWaterHardness($serialNumber, $hardness));

                return CommandResult::success(['Hardness_Normal' => $hardness, 'targetHardness' => $hardness]);

            case 'set_scene_hardness':
                if (!is_array($value) || !isset($value['scene'], $value['hardness'])) {
                    return CommandResult::failure('invalid_argument', 'Expected scene and hardness.');
                }
                $scene = WaterScene::fromApiSlug((string) $value['scene']);
                $hardness = (int) $value['hardness'];
                $this->withKnmAuth(fn (): array => $this->euClient->setWaterSceneHardness($serialNumber, $scene, $hardness));

                return CommandResult::success();

            case 'set_active_scene':
                $scene = WaterScene::from((int) $value);
                $this->withKnmAuth(fn (): array => $this->euClient->setOptiSoftWaterScene($serialNumber, $scene));

                return CommandResult::success(['activeScene' => $scene->value]);

            case 'set_scene_duration':
                if (!is_array($value) || !isset($value['scene'], $value['hours'])) {
                    return CommandResult::failure('invalid_argument', 'Expected scene and hours.');
                }
                $scene = WaterScene::fromApiSlug((string) $value['scene']);
                $hours = (int) $value['hours'];
                $this->withKnmAuth(fn (): array => $this->euClient->setOptiSoftWaterSceneTime($serialNumber, $scene, $hours));

                return CommandResult::success();

            case 'set_max_period_of_use':
                $minutes = (int) $value;
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setAbstractionTime($minutes));

                return CommandResult::success(['wsMaxPeriodOfUse' => $minutes]);

            case 'set_max_quantity':
                $quantity = (int) $value;
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setQuantity($quantity));

                return CommandResult::success(['wsMaxQuantity' => $quantity]);

            case 'set_max_water_flow':
                $flow = (int) $value;
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setFlowRate($flow));

                return CommandResult::success(['wsMaxWaterFlow' => $flow]);

            case 'set_holiday_mode':
                $mode = HolidayMode::from((int) $value);
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setVacation($mode));

                return CommandResult::success(['wsHolidayMode' => $mode->value, 'holiday' => $mode !== HolidayMode::None]);

            case 'set_sleep_mode':
                $active = (bool) $value;
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setStandby($active));

                return CommandResult::success(['sleepMode' => $active]);

            case 'set_sleep_mode_duration':
                $hours = (int) $value;
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setStandbyTime($hours));

                return CommandResult::success(['wsSleepModeDuration' => $hours]);

            case 'set_salt_stock':
                $grams = (int) $value;
                $this->withJudoDevice($serialNumber, $deviceType, fn (): array => $this->comClient->setSaltQuantity($grams));

                return CommandResult::success(['saltGrams' => $grams, 'saltLevel' => (int) round($grams / 1000.0)]);

            default:
                return CommandResult::failure('unknown_command', sprintf('Unsupported command for i-soft plus: %s', $command));
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function withKnmAuth(callable $operation): mixed
    {
        if ($this->tokenStore->getTokenKnm() === null) {
            $this->euClient->login($this->username, $this->password);
        }

        try {
            return $operation();
        } catch (AuthExpiredException) {
            $this->log('CloudFacade.ReAuth', 'myjudo.eu token expired, performing single re-login.');
            $this->tokenStore->setTokenKnm(null);
            $this->euClient->login($this->username, $this->password);

            return $operation();
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function withJudoAuth(callable $operation): mixed
    {
        if ($this->tokenStore->getTokenJudo() === null) {
            $this->comClient->login($this->username, $this->password);
        }

        try {
            return $operation();
        } catch (AuthExpiredException) {
            $this->log('CloudFacade.ReAuth', 'my-judo.com token expired, performing single re-login.');
            $this->tokenStore->setTokenJudo(null);
            $this->comClient->login($this->username, $this->password);

            return $operation();
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function withJudoDevice(string $serialNumber, string $deviceType, callable $operation): mixed
    {
        return $this->withJudoAuth(function () use ($serialNumber, $deviceType, $operation): mixed {
            $this->comClient->disconnect();
            $this->comClient->connect($serialNumber, $deviceType);

            return $operation();
        });
    }

    private static function leakageRegisterUnknown(): CommandResult
    {
        return CommandResult::failure('register_unknown', 'No complete leakage protection data (register 792) received yet.');
    }

    /**
     * Returns null while register 792 is unknown: writing 792/18 from an assumed 0 would reset
     * the micro-leakage and holiday bits that are not part of the command.
     *
     * @param array<string, mixed> $context
     */
    private function resolveCurrentByte18(string $serialNumber, array $context): ?int
    {
        if (isset($context['currentByte18']) && is_numeric($context['currentByte18'])) {
            return ((int) $context['currentByte18']) & 0xFF;
        }

        $reg792 = $this->registerCache[$serialNumber]['792']['data'] ?? null;
        if (is_string($reg792)) {
            $bytes = BinaryHelper::hexToBytes($reg792);
            if (isset($bytes[18])) {
                return $bytes[18];
            }
        }

        return null;
    }

    /**
     * The next read-modify-write may follow before the cloud reports the new register content.
     */
    private function rememberByte18(string $serialNumber, string $hexByte): void
    {
        $reg792 = $this->registerCache[$serialNumber]['792']['data'] ?? null;
        if (is_string($reg792) && isset(BinaryHelper::hexToBytes($reg792)[18])) {
            $this->registerCache[$serialNumber]['792']['data'] = BinaryHelper::replaceByte($reg792, 18, (int) hexdec($hexByte));
        }
    }

    private function log(string $topic, string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($topic, SecretSanitizer::sanitizeString($message));
        }
    }
}
