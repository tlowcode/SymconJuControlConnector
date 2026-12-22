<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/autoload.php';

use JuControl\Client\Cloud\AuthExpiredException;
use JuControl\Client\Cloud\ClockInterface;
use JuControl\Client\Cloud\CloudApiException;
use JuControl\Client\Cloud\JuControlCloudFacade;
use JuControl\Client\Cloud\MyJudoComClient;
use JuControl\Client\Cloud\MyJudoEuClient;
use JuControl\Client\Cloud\SystemClock;
use JuControl\Client\Cloud\TokenStore;
use JuControl\Codec\BinaryHelper;
use JuControl\Codec\ISoftSafeCodec;
use JuControl\Domain\CommandResult;
use JuControl\Domain\DeviceInfo;
use JuControl\Domain\DeviceState;
use JuControl\Domain\DeviceTypeRegistry;
use JuControl\Domain\HolidayMode;
use JuControl\Domain\TransportType;
use JuControl\Domain\WaterScene;
use JuControl\Http\CurlHttpClient;
use JuControl\Http\HttpClientInterface;
use JuControl\Http\HttpException;
use JuControl\Http\SecretSanitizer;
use JuControl\Protocol\DataFlow;

class JuControlCloudGateway extends IPSModuleStrict
{
    public const STATUS_ACTIVE = 102;
    public const STATUS_AUTH_FAILED = 201;
    public const STATUS_CLOUD_UNREACHABLE = 202;
    public const STATUS_RATE_LIMIT_OR_TIMEOUT = 203;
    public const STATUS_INCOMPLETE = 205;

    private const MIN_REFRESH_INTERVAL = 15;
    private const MAX_BACKOFF_INTERVAL = 300;
    private const COMMAND_COOLDOWN_SECONDS = 20;
    private const HOLIDAY_FOLLOWUP_DELAY_MS = 3500;
    private const SCENE_FOLLOWUP_DELAY_MS = 5000;
    private const SEMAPHORE_TIMEOUT_MS = 5000;

    /** Ab so vielen Fehlschlägen in Folge gilt die Cloud als gestört; einzelne Aussetzer sind normal. */
    private const OUTAGE_FAILURES = 3;

    private ?HttpClientInterface $injectedHttpClient = null;
    private ?ClockInterface $injectedClock = null;

    protected function setTestDependencies(HttpClientInterface $httpClient, ?ClockInterface $clock = null): void
    {
        $this->injectedHttpClient = $httpClient;
        $this->injectedClock = $clock;
    }

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyInteger('RefreshInterval', 60);
        $this->RegisterPropertyInteger('StatsIntervalMinutes', 60);
        $this->RegisterPropertyBoolean('EnableOptiSoftRelay', true);

        $this->RegisterAttributeString('TokenKnm', '');
        $this->RegisterAttributeString('TokenJudo', '');
        $this->RegisterAttributeString('LastKnownDevices', '[]');

        $this->SetBuffer('DeviceStates', '{}');
        $this->SetBuffer('RawDeviceData', '{}');
        $this->SetBuffer('DeviceAddresses', '{}');
        $this->SetBuffer('CommandCooldowns', '{}');
        $this->SetBuffer('WrittenLeakageBytes', '{}');
        $this->SetBuffer('PendingFollowUps', '[]');
        $this->SetBuffer('DeviceStats', '{}');
        $this->SetBuffer('FailureCount', '0');
        $this->SetBuffer('FailingSince', '0');
        $this->SetBuffer('OutageLogged', '0');
        $this->SetBuffer('LastLatencyMs', '0');
        $this->SetBuffer('LastSuccessTs', '0');
        $this->SetBuffer('LastError', '');

        $this->RegisterTimer('InitTimer', 0, 'JCG_Poll($_IPS[\'TARGET\']);');
        $this->RegisterTimer('PollTimer', 0, 'JCG_Poll($_IPS[\'TARGET\']);');
        $this->RegisterTimer('StatsTimer', 0, 'JCG_PollStats($_IPS[\'TARGET\']);');
        $this->RegisterTimer('FollowUpTimer', 0, 'JCG_ProcessFollowUps($_IPS[\'TARGET\']);');

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $username = trim($this->ReadPropertyString('Username'));
        $password = $this->ReadPropertyString('Password');

        $this->SetTimerInterval('InitTimer', 0);

        if ($username === '' || $password === '') {
            $this->SetTimerInterval('PollTimer', 0);
            $this->SetTimerInterval('StatsTimer', 0);
            $this->SetTimerInterval('FollowUpTimer', 0);
            $this->SetStatus(self::STATUS_INCOMPLETE);
            $this->broadcastGatewayStatus(false, self::STATUS_INCOMPLETE, 'Credentials incomplete');

            return;
        }

        $this->SetBuffer('FailureCount', '0');
        $this->SetStatus(self::STATUS_ACTIVE);

        $pollInterval = $this->getEffectiveRefreshInterval();
        $this->SetTimerInterval('PollTimer', $pollInterval * 1000);

        $statsMinutes = max(0, $this->ReadPropertyInteger('StatsIntervalMinutes'));
        $this->SetTimerInterval('StatsTimer', $statsMinutes > 0 ? $statsMinutes * 60 * 1000 : 0);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->SetTimerInterval('InitTimer', 500);
        }
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELMESSAGE && isset($Data[0]) && (int) $Data[0] === KR_READY) {
            if ($this->hasCredentials()) {
                $this->SetTimerInterval('InitTimer', 500);
            }
        }
    }

    public function TestConnection(): bool
    {
        if (!$this->hasCredentials()) {
            $this->SetStatus(self::STATUS_INCOMPLETE);

            return false;
        }

        try {
            $facade = $this->buildFacade();
            $devices = $facade->listDevices();
            $this->storeLastKnownDevices($devices);
            $this->recordSuccess($facade);

            return true;
        } catch (AuthExpiredException $e) {
            $this->recordFailure(self::STATUS_AUTH_FAILED, $e->getMessage());

            return false;
        } catch (HttpException $e) {
            $status = ($e->curlErrno === 28) ? self::STATUS_RATE_LIMIT_OR_TIMEOUT : self::STATUS_CLOUD_UNREACHABLE;
            $this->recordFailure($status, $e->getMessage());

            return false;
        } catch (CloudApiException $e) {
            $this->recordFailure(self::STATUS_CLOUD_UNREACHABLE, $e->getMessage());

            return false;
        }
    }

    public function Poll(): bool
    {
        $this->SetTimerInterval('InitTimer', 0);

        if (!$this->hasCredentials()) {
            $this->SetStatus(self::STATUS_INCOMPLETE);

            return false;
        }

        $clock = $this->getClock();
        $now = $clock->now();
        $euClient = $this->createEuClient();
        $safeCodec = new ISoftSafeCodec();

        try {
            $rawDevices = $this->withKnmAuth($euClient, fn (): array => $euClient->getDeviceData());
        } catch (AuthExpiredException $e) {
            $this->recordFailure(self::STATUS_AUTH_FAILED, $e->getMessage());

            return false;
        } catch (HttpException $e) {
            $status = ($e->curlErrno === 28) ? self::STATUS_RATE_LIMIT_OR_TIMEOUT : self::STATUS_CLOUD_UNREACHABLE;
            $this->recordFailure($status, $e->getMessage());

            return false;
        } catch (CloudApiException $e) {
            $this->recordFailure(self::STATUS_CLOUD_UNREACHABLE, $e->getMessage());

            return false;
        }

        $rawCache = $this->decodeJsonBuffer('RawDeviceData');
        $daCache = $this->decodeJsonBuffer('DeviceAddresses');
        $cooldowns = $this->decodeJsonBuffer('CommandCooldowns');
        $writtenLeakageBytes = $this->decodeJsonBuffer('WrittenLeakageBytes');
        $deviceStates = $this->decodeJsonBuffer('DeviceStates');
        $deviceStats = $this->decodeJsonBuffer('DeviceStats');

        $deviceInfos = [];
        $optiSoftEntries = [];

        foreach ($rawDevices as $deviceObject) {
            $sn = is_string($deviceObject['serialnumber'] ?? null) ? trim($deviceObject['serialnumber']) : '';
            $dataContainer = is_array($deviceObject['data'][0] ?? null) ? $deviceObject['data'][0] : [];
            $dt = is_string($dataContainer['dt'] ?? null) ? trim($dataContainer['dt']) : '';
            $da = is_string($dataContainer['da'] ?? null) && $dataContainer['da'] !== '' ? $dataContainer['da'] : '0x1';

            if ($sn !== '') {
                $daCache[$sn] = $da;
            }

            $def = DeviceTypeRegistry::resolve($dt);
            $online = strtolower((string) ($deviceObject['status'] ?? '')) === 'online';
            $transport = DeviceTypeRegistry::isOptiSoftCompatible($dt)
                ? TransportType::CloudOptisoft
                : TransportType::CloudKnm;

            $deviceInfos[] = new DeviceInfo(
                serialNumber: $sn,
                deviceType: $dt,
                deviceName: $def->name,
                family: $def->family,
                transport: $transport,
                online: $online,
                supported: $def->supported,
                ewuid: is_string($deviceObject['ewuid'] ?? null) ? $deviceObject['ewuid'] : null,
                location: is_string($deviceObject['location'] ?? null) ? $deviceObject['location'] : null,
            );

            if ($sn === '') {
                continue;
            }

            if (DeviceTypeRegistry::isISoftSafeCompatible($dt)) {
                $previousRegs = is_array($rawCache[$sn] ?? null) ? $rawCache[$sn] : null;
                $state = $safeCodec->decode($deviceObject, $previousRegs, $now);
                $rawCache[$sn] = $this->keepWrittenLeakageByte($state->rawRegisters, $writtenLeakageBytes[$sn] ?? null, $now);

                if (!$this->isInCooldown($cooldowns, $sn, $now)) {
                    $payload = $this->mergeStatsIntoStatePayload($state->toArray(), $deviceStats[$sn] ?? null);
                    $this->sendStateUpdateToChildren($payload);

                    // Registers without usable content are missing in this state: keep their last known values
                    $payload['State'] += is_array($deviceStates[$sn]['State'] ?? null) ? $deviceStates[$sn]['State'] : [];
                    $deviceStates[$sn] = $payload;
                } else {
                    $this->SendDebug('Poll', sprintf('Skipping StateUpdate for SN %s during cooldown.', $sn), 0);
                }
            } elseif (DeviceTypeRegistry::isOptiSoftCompatible($dt) && $this->ReadPropertyBoolean('EnableOptiSoftRelay')) {
                $optiSoftEntries[] = [
                    'serialNumber' => $sn,
                    'deviceType' => $dt,
                    'waterScene' => $deviceObject,
                    'online' => $online,
                ];
            }
        }

        // Sync OptiSoft devices (show -> sync_judo_device) only when relay is enabled and an OptiSoft device is offline or disappeared
        $enableRelay = $this->ReadPropertyBoolean('EnableOptiSoftRelay');
        $needsOptiSoftSync = false;
        if ($enableRelay) {
            $seenOptiSoftSerials = [];
            foreach ($optiSoftEntries as $entry) {
                $seenOptiSoftSerials[$entry['serialNumber']] = true;
                if (!$entry['online']) {
                    $needsOptiSoftSync = true;
                }
            }
            if (!$needsOptiSoftSync) {
                foreach ($this->getLastKnownDevicesArray() as $knownDevice) {
                    $knownSn = is_string($knownDevice['serialNumber'] ?? null) ? $knownDevice['serialNumber'] : '';
                    $knownDt = is_string($knownDevice['deviceType'] ?? null) ? $knownDevice['deviceType'] : '';
                    if ($knownSn !== '' && DeviceTypeRegistry::isOptiSoftCompatible($knownDt) && !isset($seenOptiSoftSerials[$knownSn])) {
                        $needsOptiSoftSync = true;
                        break;
                    }
                }
            }
        }

        if ($needsOptiSoftSync || $optiSoftEntries !== []) {
            $facade = $this->buildFacade();

            if ($needsOptiSoftSync) {
                try {
                    $this->withRelaySemaphore(static fn (): bool => $facade->syncOptiSoftDevices());
                } catch (Throwable $e) {
                    $this->SendDebug('OptiSoftSync', SecretSanitizer::sanitizeString($e->getMessage()), 0);
                }
            }

            // Poll OptiSoft devices under semaphore protection; failure never breaks SAFE+ devices
            foreach ($optiSoftEntries as $entry) {
                $sn = $entry['serialNumber'];
                try {
                    $state = $this->withRelaySemaphore(
                        static fn (): DeviceState => $facade->pollOptiSoftDevice(
                            $sn,
                            $entry['deviceType'],
                            $entry['waterScene'],
                            $now,
                        ),
                    );

                    if (!$this->isInCooldown($cooldowns, $sn, $now)) {
                        $payload = $this->mergeStatsIntoStatePayload($state->toArray(), $deviceStats[$sn] ?? null);
                        $deviceStates[$sn] = $payload;
                        $this->sendStateUpdateToChildren($payload);
                    }
                } catch (Throwable $e) {
                    $this->SendDebug('OptiSoft', SecretSanitizer::sanitizeString($e->getMessage()), 0);
                }
            }
        }

        $this->SetBuffer('RawDeviceData', json_encode($rawCache, JSON_THROW_ON_ERROR));
        $this->SetBuffer('DeviceAddresses', json_encode($daCache, JSON_THROW_ON_ERROR));
        $this->SetBuffer('DeviceStates', json_encode($deviceStates, JSON_THROW_ON_ERROR));
        $this->storeLastKnownDevices($deviceInfos);

        $this->SetBuffer('LastLatencyMs', (string) round($euClient->getLastLatencyMs(), 2));
        $this->recordSuccess();

        return true;
    }

    /**
     * F3 & F11: Infrequent statistics poll (`get_chart_data` for today/yesterday and daily `check-update`).
     */
    public function PollStats(): bool
    {
        if (!$this->hasCredentials()) {
            return false;
        }

        $clock = $this->getClock();
        $now = $clock->now();
        $todayDateParam = gmdate('j', $now) . gmdate('mY', $now);
        $yesterdayTs = $now - 86400;
        $yesterdayDateParam = gmdate('j', $yesterdayTs) . gmdate('mY', $yesterdayTs);
        $todayKey = gmdate('Y-m-d', $now);

        $euClient = $this->createEuClient();
        $knownDevices = $this->getLastKnownDevicesArray();
        $deviceStats = $this->decodeJsonBuffer('DeviceStats');
        $deviceStates = $this->decodeJsonBuffer('DeviceStates');

        $updatedAny = false;

        foreach ($knownDevices as $device) {
            $sn = is_string($device['serialNumber'] ?? null) ? $device['serialNumber'] : '';
            $dt = is_string($device['deviceType'] ?? null) ? $device['deviceType'] : '';

            if ($sn === '' || !DeviceTypeRegistry::isISoftSafeCompatible($dt)) {
                continue;
            }

            $stats = is_array($deviceStats[$sn] ?? null) ? $deviceStats[$sn] : [];

            try {
                $todayResult = $this->withKnmAuth(
                    $euClient,
                    fn (): CommandResult => $euClient->getChartData($sn, 'day', $todayDateParam),
                );
                if ($todayResult->ok && isset($todayResult->updatedState['total'])) {
                    $stats['waterToday'] = (int) $todayResult->updatedState['total'];
                    $updatedAny = true;
                }

                if (($stats['lastYesterdayDate'] ?? '') !== $todayKey) {
                    $yesterdayResult = $this->withKnmAuth(
                        $euClient,
                        fn (): CommandResult => $euClient->getChartData($sn, 'day', $yesterdayDateParam),
                    );
                    if ($yesterdayResult->ok && isset($yesterdayResult->updatedState['total'])) {
                        $stats['waterYesterday'] = (int) $yesterdayResult->updatedState['total'];
                        $stats['lastYesterdayDate'] = $todayKey;
                        $updatedAny = true;
                    }
                }

                if (($stats['lastUpdateCheckDate'] ?? '') !== $todayKey) {
                    $updateInfo = $this->withKnmAuth(
                        $euClient,
                        fn (): array => $euClient->checkUpdate($sn, $dt),
                    );
                    $stats['firmwareUpdateAvailable'] = $updateInfo['available'];
                    $stats['firmwareUpdateVersion'] = $updateInfo['version'];
                    $stats['lastUpdateCheckDate'] = $todayKey;
                    $updatedAny = true;
                }
            } catch (Throwable $e) {
                $this->SendDebug('PollStats', SecretSanitizer::sanitizeString($e->getMessage()), 0);
                continue;
            }

            $deviceStats[$sn] = $stats;

            if (is_array($deviceStates[$sn] ?? null)) {
                $merged = $this->mergeStatsIntoStatePayload($deviceStates[$sn], $stats);
                $deviceStates[$sn] = $merged;
                $this->sendStateUpdateToChildren($merged);
            }
        }

        $this->SetBuffer('DeviceStats', json_encode($deviceStats, JSON_THROW_ON_ERROR));
        $this->SetBuffer('DeviceStates', json_encode($deviceStates, JSON_THROW_ON_ERROR));

        return $updatedAny;
    }

    /**
     * Executes scheduled non-blocking follow-up steps (K5 holiday step 2 / K8 scene repeat).
     */
    public function ProcessFollowUps(): void
    {
        $this->SetTimerInterval('FollowUpTimer', 0);

        $raw = json_decode($this->GetBuffer('PendingFollowUps'), true);
        if (!is_array($raw) || $raw === []) {
            return;
        }

        $now = $this->getClock()->now();
        $remaining = [];
        $euClient = $this->createEuClient();

        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }

            $dueAt = (int) ($item['dueAt'] ?? 0);
            if ($dueAt > $now) {
                $remaining[] = $item;
                continue;
            }

            try {
                $this->withKnmAuth($euClient, fn (): array => $euClient->writeData(
                    (string) ($item['serialNumber'] ?? ''),
                    (string) ($item['deviceType'] ?? ''),
                    (string) ($item['da'] ?? '0x1'),
                    (int) ($item['index'] ?? 0),
                    (string) ($item['data'] ?? ''),
                    is_array($item['extraParams'] ?? null) ? $item['extraParams'] : [],
                ));
            } catch (Throwable $e) {
                $error = SecretSanitizer::sanitizeString($e->getMessage());
                $this->SendDebug('FollowUp', $error, 0);
                $this->LogMessage(sprintf('Follow-up command (index=%d) failed: %s', (int) ($item['index'] ?? 0), $error), KL_ERROR);
            }
        }

        $this->SetBuffer('PendingFollowUps', json_encode($remaining, JSON_THROW_ON_ERROR));

        if ($remaining !== []) {
            $nextDue = min(array_map(static fn (array $i): int => (int) ($i['dueAt'] ?? $now), $remaining));
            $delayMs = max(500, ($nextDue - $now) * 1000);
            $this->SetTimerInterval('FollowUpTimer', $delayMs);
        }
    }

    public function GetDiagnosticReport(): string
    {
        $statesMap = $this->decodeJsonBuffer('DeviceStates');
        $rawCache = $this->decodeJsonBuffer('RawDeviceData');
        $devices = [];

        foreach ($statesMap as $sn => $payload) {
            if (!is_array($payload)) {
                continue;
            }
            $stateData = is_array($payload['State'] ?? null) ? $payload['State'] : [];
            $rawHex = [];
            if (is_array($rawCache[$sn] ?? null)) {
                foreach ($rawCache[$sn] as $regKey => $regVal) {
                    if (is_array($regVal) && is_string($regVal['data'] ?? null)) {
                        $rawHex[(string) $regKey] = $regVal['data'];
                    }
                }
            }

            $warnings = $stateData['activeWarnings'] ?? [];
            $devices[] = [
                'serialHash' => substr(hash('sha256', (string) $sn), 0, 8),
                'deviceType' => $payload['DeviceType'] ?? '',
                'transport' => $payload['Transport'] ?? '',
                'online' => (bool) ($payload['Online'] ?? false),
                'swVersion' => $stateData['swVersion'] ?? null,
                'hwVersion' => $stateData['hwVersion'] ?? null,
                'warningCount' => is_array($warnings) ? count($warnings) : 0,
                'rawRegisters' => $rawHex,
            ];
        }

        $report = [
            'generatedAt' => $this->getClock()->now(),
            'lastSuccessTs' => (int) $this->GetBuffer('LastSuccessTs'),
            'lastLatencyMs' => (float) $this->GetBuffer('LastLatencyMs'),
            'failureCount' => (int) $this->GetBuffer('FailureCount'),
            'deviceCount' => count($devices),
            'devices' => $devices,
        ];

        return json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    public function GetEventList(int $Offset = 0): string
    {
        if (!$this->hasCredentials()) {
            return '[]';
        }

        try {
            $euClient = $this->createEuClient();
            $messages = $this->withKnmAuth($euClient, fn (): array => $euClient->getErrorMessages());
            if ($Offset > 0) {
                $messages = array_slice($messages, $Offset);
            }

            return json_encode(array_values($messages), JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $this->SendDebug('GetEventList', SecretSanitizer::sanitizeString($e->getMessage()), 0);

            return '[]';
        }
    }

    public function ForwardData(string $JSONString): string
    {
        try {
            $payload = DataFlow::decode($JSONString);
        } catch (Throwable $e) {
            return json_encode(['ok' => false, 'error' => 'Invalid JSON payload'], JSON_THROW_ON_ERROR);
        }

        $action = (string) ($payload['Action'] ?? '');

        return match ($action) {
            DataFlow::ACTION_GET_DEVICES => $this->handleGetDevices((bool) ($payload['forceRefresh'] ?? false)),
            DataFlow::ACTION_GET_DEVICE_STATE => $this->handleGetDeviceState((string) ($payload['SerialNumber'] ?? '')),
            DataFlow::ACTION_EXECUTE_COMMAND => $this->handleExecuteCommand($payload),
            DataFlow::ACTION_REQUEST_REFRESH => $this->handleRequestRefresh(),
            DataFlow::ACTION_TEST_CONNECTION => $this->handleTestConnection(),
            default => json_encode(['ok' => false, 'error' => 'Unknown action: ' . $action], JSON_THROW_ON_ERROR),
        };
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'TestConnection':
                $ok = $this->TestConnection();
                $this->UpdateFormField(
                    'ActionResultLabel',
                    'caption',
                    $this->Translate($ok ? 'Connection successful.' : 'Connection failed!'),
                );
                $this->refreshDiagnosticFormFields();
                break;

            case 'PollNow':
                $ok = $this->Poll();
                $this->UpdateFormField(
                    'ActionResultLabel',
                    'caption',
                    $this->Translate($ok ? 'Poll completed successfully.' : 'Poll failed!'),
                );
                $this->refreshDiagnosticFormFields();
                break;

            case 'GenerateDiagnosticReport':
                $report = $this->GetDiagnosticReport();
                $this->UpdateFormField('DiagnosticReportOutput', 'value', $report);
                $this->UpdateFormField('ActionResultLabel', 'caption', $this->Translate('Diagnostic report generated.'));
                break;
        }
    }

    public function GetConfigurationForm(): string
    {
        $rawForm = file_get_contents(__DIR__ . '/form.json');
        if ($rawForm === false) {
            return '{}';
        }

        /** @var array<string, mixed> $form */
        $form = json_decode($rawForm, true, 512, JSON_THROW_ON_ERROR);

        $summary = $this->buildDiagnosticsSummaryText();
        $deviceRows = $this->buildDetectedDevicesRows();

        if (is_array($form['actions'] ?? null)) {
            foreach ($form['actions'] as &$action) {
                if (($action['type'] ?? '') === 'ExpansionPanel' && is_array($action['items'] ?? null)) {
                    foreach ($action['items'] as &$item) {
                        if (($item['name'] ?? '') === 'DiagnosticsSummaryLabel') {
                            $item['caption'] = $summary;
                        } elseif (($item['name'] ?? '') === 'DetectedDevicesList') {
                            $item['values'] = $deviceRows;
                        }
                    }
                    unset($item);
                }
            }
            unset($action);
        }

        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    private function handleGetDevices(bool $forceRefresh): string
    {
        $devices = $this->getLastKnownDevicesArray();
        if ($forceRefresh || $devices === []) {
            if ($this->hasCredentials()) {
                try {
                    $facade = $this->buildFacade();
                    $infos = $facade->listDevices();
                    $this->storeLastKnownDevices($infos);
                    $devices = array_map(static fn (DeviceInfo $info): array => $info->toArray(), $infos);
                } catch (Throwable $e) {
                    return json_encode([
                        'ok' => false,
                        'devices' => $devices,
                        'error' => SecretSanitizer::sanitizeString($e->getMessage()),
                    ], JSON_THROW_ON_ERROR);
                }
            }
        }

        return json_encode([
            'ok' => true,
            'devices' => $devices,
            'error' => null,
        ], JSON_THROW_ON_ERROR);
    }

    private function handleGetDeviceState(string $serialNumber): string
    {
        $states = $this->decodeJsonBuffer('DeviceStates');
        $state = $serialNumber !== '' && is_array($states[$serialNumber] ?? null)
            ? $states[$serialNumber]
            : null;

        return json_encode([
            'ok' => true,
            'state' => $state,
            'error' => null,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function handleExecuteCommand(array $payload): string
    {
        if (!$this->hasCredentials()) {
            return json_encode(CommandResult::failure('incomplete', 'Gateway credentials incomplete.')->toArray(), JSON_THROW_ON_ERROR);
        }

        $sn = (string) ($payload['SerialNumber'] ?? '');
        $dt = (string) ($payload['DeviceType'] ?? '');
        $command = (string) ($payload['Command'] ?? '');
        $value = $payload['Value'] ?? null;
        $context = is_array($payload['Context'] ?? null) ? $payload['Context'] : [];

        if ($sn === '' || $command === '') {
            return json_encode(CommandResult::failure('invalid_argument', 'SerialNumber and Command are required.')->toArray(), JSON_THROW_ON_ERROR);
        }

        $result = $this->dispatchCommandNonBlocking($sn, $dt, $command, $value, $context);

        if ($result->ok) {
            $this->setCooldown($sn, self::COMMAND_COOLDOWN_SECONDS);
            $this->applyOptimisticStateUpdate($sn, $result->updatedState);
        }

        return json_encode($result->toArray(), JSON_THROW_ON_ERROR);
    }

    private function handleRequestRefresh(): string
    {
        $ok = $this->Poll();

        return json_encode([
            'ok' => $ok,
            'error' => $ok ? null : $this->GetBuffer('LastError'),
        ], JSON_THROW_ON_ERROR);
    }

    private function handleTestConnection(): string
    {
        $ok = $this->TestConnection();

        return json_encode([
            'ok' => $ok,
            'error' => $ok ? null : $this->GetBuffer('LastError'),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Dispatches commands while scheduling K5 (3.5 s holiday step 2) and K8 (5 s scene repeat)
     * asynchronously via FollowUpTimer instead of blocking PHP threads with sleep().
     *
     * @param array<string, mixed> $context
     */
    private function dispatchCommandNonBlocking(
        string $sn,
        string $dt,
        string $command,
        mixed $value,
        array $context,
    ): CommandResult {
        $isOptiSoft = DeviceTypeRegistry::isOptiSoftCompatible($dt);
        $daCache = $this->decodeJsonBuffer('DeviceAddresses');
        $da = is_string($context['da'] ?? null) && $context['da'] !== ''
            ? $context['da']
            : (is_string($daCache[$sn] ?? null) ? $daCache[$sn] : '0x1');

        try {
            // Non-blocking K8: Water scene repeat via FollowUpTimer
            if (!$isOptiSoft && $command === DataFlow::CMD_SET_ACTIVE_SCENE) {
                $scene = WaterScene::from((int) $value);
                $index = $scene->writeIndex();
                $hardness = isset($context['hardness']) && is_numeric($context['hardness'])
                    ? (int) $context['hardness']
                    : 6;
                $durationHours = isset($context['durationHours']) && is_numeric($context['durationHours'])
                    ? (int) $context['durationHours']
                    : 1;

                $data = $scene === WaterScene::Normal
                    ? ISoftSafeCodec::encodeHardnessHex($hardness)
                    : (string) $hardness;

                // Ending a scene requires both fields empty, otherwise the cloud keeps reporting it until it expires
                $extra = ['action' => $scene->apiSlug(), 'sleeptime' => '', 'disable_time' => ''];
                if ($scene !== WaterScene::Normal) {
                    $extra['sleeptime'] = (string) $durationHours;
                    $extra['disable_time'] = (string) ($this->getClock()->now() + ($durationHours * 3600));
                }

                $euClient = $this->createEuClient();
                $this->withKnmAuth($euClient, fn (): array => $euClient->writeData($sn, $dt, $da, $index, $data, $extra));
                $this->scheduleFollowUp($sn, $dt, $da, $index, $data, $extra, self::SCENE_FOLLOWUP_DELAY_MS);

                return CommandResult::success(['activeScene' => $scene->value]);
            }

            // Non-blocking K5: Holiday start 2-step sequence via FollowUpTimer
            if (!$isOptiSoft && $command === DataFlow::CMD_SET_HOLIDAY_ACTIVE && (bool) $value === true) {
                $modeInt = isset($context['holidayMode']) && is_numeric($context['holidayMode'])
                    ? (int) $context['holidayMode']
                    : HolidayMode::Mode1->value;
                $mode = HolidayMode::tryFrom($modeInt) ?? HolidayMode::Mode1;
                $sequence = ISoftSafeCodec::encodeHolidayStartSequence($mode);

                $euClient = $this->createEuClient();
                $this->withKnmAuth($euClient, fn (): array => $euClient->writeData($sn, $dt, $da, 77, $sequence[0]));

                if (isset($sequence[1])) {
                    $this->scheduleFollowUp($sn, $dt, $da, 77, $sequence[1], [], self::HOLIDAY_FOLLOWUP_DELAY_MS);
                }

                return CommandResult::success(['holiday' => true, 'holidayActive' => true]);
            }

            $facade = $this->buildFacade();
            $rawCache = $this->decodeJsonBuffer('RawDeviceData');
            $facade->seedRegisterCache($rawCache);
            $context['da'] = $da;

            if ($isOptiSoft) {
                return $this->withRelaySemaphore(
                    fn (): CommandResult => $facade->executeCommand($sn, $dt, $command, $value, $context),
                );
            }

            $result = $facade->executeCommand($sn, $dt, $command, $value, $context);
            $register792 = $facade->getRegisterCache()[$sn]['792'] ?? null;
            if ($register792 !== ($rawCache[$sn]['792'] ?? null)) {
                $rawCache = $this->decodeJsonBuffer('RawDeviceData');
                $rawCache[$sn]['792'] = $register792;
                $this->SetBuffer('RawDeviceData', json_encode($rawCache, JSON_THROW_ON_ERROR));

                $written = $this->decodeJsonBuffer('WrittenLeakageBytes');
                $written[$sn] = [
                    'byte' => BinaryHelper::hexToBytes($register792['data'])[18],
                    'until' => $this->getClock()->now() + self::COMMAND_COOLDOWN_SECONDS,
                ];
                $this->SetBuffer('WrittenLeakageBytes', json_encode($written, JSON_THROW_ON_ERROR));
            }

            return $result;
        } catch (InvalidArgumentException $e) {
            return CommandResult::failure('invalid_argument', $e->getMessage());
        } catch (Throwable $e) {
            return CommandResult::failure('transport_error', SecretSanitizer::sanitizeString($e->getMessage()));
        }
    }

    /**
     * @param array<string, string|int> $extraParams
     */
    private function scheduleFollowUp(
        string $sn,
        string $dt,
        string $da,
        int $index,
        string $data,
        array $extraParams,
        int $delayMs,
    ): void {
        $pending = json_decode($this->GetBuffer('PendingFollowUps'), true);
        if (!is_array($pending)) {
            $pending = [];
        }

        $dueAt = $this->getClock()->now() + (int) ceil($delayMs / 1000.0);
        $pending[] = [
            'dueAt' => $dueAt,
            'serialNumber' => $sn,
            'deviceType' => $dt,
            'da' => $da,
            'index' => $index,
            'data' => $data,
            'extraParams' => $extraParams,
        ];

        $this->SetBuffer('PendingFollowUps', json_encode($pending, JSON_THROW_ON_ERROR));
        $this->SetTimerInterval('FollowUpTimer', $delayMs);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withRelaySemaphore(callable $callback): mixed
    {
        $key = 'JCG_Relay_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($key, self::SEMAPHORE_TIMEOUT_MS)) {
            throw new CloudApiException('OptiSoft relay semaphore timeout.');
        }

        try {
            return $callback();
        } finally {
            IPS_SemaphoreLeave($key);
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function withKnmAuth(MyJudoEuClient $client, callable $operation): mixed
    {
        $store = $this->createTokenStore();
        if ($store->getTokenKnm() === null) {
            $client->login(trim($this->ReadPropertyString('Username')), $this->ReadPropertyString('Password'));
        }

        try {
            return $operation();
        } catch (AuthExpiredException) {
            $store->setTokenKnm(null);
            $client->login(trim($this->ReadPropertyString('Username')), $this->ReadPropertyString('Password'));

            return $operation();
        }
    }

    private function buildFacade(): JuControlCloudFacade
    {
        $store = $this->createTokenStore();

        return new JuControlCloudFacade(
            euClient: $this->createEuClient($store),
            comClient: $this->createComClient($store),
            tokenStore: $store,
            username: trim($this->ReadPropertyString('Username')),
            password: $this->ReadPropertyString('Password'),
            enableOptiSoftRelay: $this->ReadPropertyBoolean('EnableOptiSoftRelay'),
            clock: $this->getClock(),
            logger: fn (string $topic, string $msg): null => $this->logDebug($topic, $msg),
        );
    }

    private function createEuClient(?TokenStore $store = null): MyJudoEuClient
    {
        return new MyJudoEuClient(
            httpClient: $this->getHttpClient(),
            tokenStore: $store ?? $this->createTokenStore(),
            clock: $this->getClock(),
            logger: fn (string $topic, string $msg): null => $this->logDebug($topic, $msg),
        );
    }

    private function createComClient(?TokenStore $store = null): MyJudoComClient
    {
        return new MyJudoComClient(
            httpClient: $this->getHttpClient(),
            tokenStore: $store ?? $this->createTokenStore(),
            logger: fn (string $topic, string $msg): null => $this->logDebug($topic, $msg),
        );
    }

    private function createTokenStore(): TokenStore
    {
        $tokenKnm = $this->ReadAttributeString('TokenKnm');
        $tokenJudo = $this->ReadAttributeString('TokenJudo');

        return new TokenStore(
            tokenKnm: $tokenKnm !== '' ? $tokenKnm : null,
            tokenJudo: $tokenJudo !== '' ? $tokenJudo : null,
            onChange: function (TokenStore $store): void {
                $this->WriteAttributeString('TokenKnm', $store->getTokenKnm() ?? '');
                $this->WriteAttributeString('TokenJudo', $store->getTokenJudo() ?? '');
            },
        );
    }

    private function getHttpClient(): HttpClientInterface
    {
        return $this->injectedHttpClient ?? new CurlHttpClient();
    }

    private function getClock(): ClockInterface
    {
        return $this->injectedClock ?? new SystemClock();
    }

    private function hasCredentials(): bool
    {
        return trim($this->ReadPropertyString('Username')) !== '' && $this->ReadPropertyString('Password') !== '';
    }

    private function getEffectiveRefreshInterval(): int
    {
        $configured = $this->ReadPropertyInteger('RefreshInterval');
        if ($configured <= 0) {
            return 0;
        }

        return max(self::MIN_REFRESH_INTERVAL, $configured);
    }

    private function recordSuccess(?JuControlCloudFacade $facade = null): void
    {
        $previousFailures = (int) $this->GetBuffer('FailureCount');
        $this->SetBuffer('FailureCount', '0');
        $this->SetBuffer('LastSuccessTs', (string) $this->getClock()->now());
        $this->SetBuffer('LastError', '');
        $this->SetStatus(self::STATUS_ACTIVE);

        $interval = $this->getEffectiveRefreshInterval();
        $this->SetTimerInterval('PollTimer', $interval * 1000);

        if ($previousFailures > 0) {
            $this->broadcastGatewayStatus(true, self::STATUS_ACTIVE, 'Cloud gateway active');
        }

        if ($this->GetBuffer('OutageLogged') === '1') {
            $minutes = intdiv($this->getClock()->now() - (int) $this->GetBuffer('FailingSince'), 60);
            $this->SetBuffer('OutageLogged', '0');
            $this->LogMessage(sprintf('JUDO cloud available again after %d minutes.', $minutes), KL_NOTIFY);
        }
    }

    /**
     * Ein einzelner Aussetzer steht nur im Debug: Status, Abrufintervall und Geräte bleiben unverändert.
     * Eine abgelehnte Anmeldung und ein Gateway, das noch nie Daten hatte, zeigen den Fehler sofort.
     */
    private function recordFailure(int $statusCode, string $message): void
    {
        $sanitized = SecretSanitizer::sanitizeString($message);
        $failures = ((int) $this->GetBuffer('FailureCount')) + 1;
        $outageLogged = $this->GetBuffer('OutageLogged') === '1';

        $this->SetBuffer('FailureCount', (string) $failures);
        $this->SetBuffer('LastError', $sanitized);
        $this->SendDebug('Error', $sanitized, 0);
        if ($failures === 1 && !$outageLogged) {
            $this->SetBuffer('FailingSince', (string) $this->getClock()->now());
        }

        $isOutage = $statusCode === self::STATUS_AUTH_FAILED || $failures >= self::OUTAGE_FAILURES;
        if ($isOutage && !$outageLogged) {
            $this->SetBuffer('OutageLogged', '1');
            $this->LogMessage(sprintf('JUDO cloud not available (%d failed requests in a row): %s', $failures, $sanitized), KL_WARNING);
        }

        if (!$isOutage && !$outageLogged && (int) $this->GetBuffer('LastSuccessTs') > 0) {
            return;
        }

        $this->SetStatus($statusCode);

        $base = $this->getEffectiveRefreshInterval();
        if ($base > 0) {
            $backoff = min(self::MAX_BACKOFF_INTERVAL, $base * (2 ** min($failures, 4)));
            $this->SetTimerInterval('PollTimer', $backoff * 1000);
        }

        $this->broadcastGatewayStatus(false, $statusCode, $sanitized);
    }

    /**
     * @param array<string, mixed> $statePayload
     */
    private function sendStateUpdateToChildren(array $statePayload): void
    {
        $this->SendDataToChildren(DataFlow::encodeToChildren(DataFlow::ACTION_STATE_UPDATE, $statePayload));
    }

    private function broadcastGatewayStatus(bool $online, int $statusCode, string $message): void
    {
        $this->SendDataToChildren(DataFlow::encodeToChildren(DataFlow::ACTION_GATEWAY_STATUS, [
            'Online' => $online,
            'StatusCode' => $statusCode,
            'Message' => $message,
            'Timestamp' => $this->getClock()->now(),
        ]));
    }

    /**
     * @param array<string, mixed> $statePayload
     * @param mixed $stats
     * @return array<string, mixed>
     */
    private function mergeStatsIntoStatePayload(array $statePayload, mixed $stats): array
    {
        if (!is_array($stats) || !is_array($statePayload['State'] ?? null)) {
            return $statePayload;
        }

        foreach (['waterToday', 'waterYesterday', 'firmwareUpdateAvailable', 'firmwareUpdateVersion'] as $key) {
            if (array_key_exists($key, $stats)) {
                $statePayload['State'][$key] = $stats[$key];
            }
        }

        return $statePayload;
    }

    /**
     * @param array<string, mixed> $updatedState
     */
    private function applyOptimisticStateUpdate(string $sn, array $updatedState): void
    {
        if ($updatedState === []) {
            return;
        }

        $states = $this->decodeJsonBuffer('DeviceStates');
        if (!is_array($states[$sn] ?? null) || !is_array($states[$sn]['State'] ?? null)) {
            return;
        }

        $states[$sn]['State'] = array_merge($states[$sn]['State'], $updatedState);
        $states[$sn]['Timestamp'] = $this->getClock()->now();

        $this->SetBuffer('DeviceStates', json_encode($states, JSON_THROW_ON_ERROR));
        $this->sendStateUpdateToChildren($states[$sn]);
    }

    /**
     * @param array<string, mixed> $cooldowns
     */
    private function isInCooldown(array $cooldowns, string $sn, int $now): bool
    {
        $until = isset($cooldowns[$sn]) && is_numeric($cooldowns[$sn]) ? (int) $cooldowns[$sn] : 0;

        return $until > $now;
    }

    /**
     * Right after a write to 792/18 the cloud still reports the old byte. The next read-modify-write has to
     * start from the written one; everything else in the registers is taken from the cloud.
     *
     * @param array<string, mixed> $registers
     * @return array<string, mixed>
     */
    private function keepWrittenLeakageByte(array $registers, mixed $written, int $now): array
    {
        $register792 = $registers['792']['data'] ?? null;
        if (is_array($written) && (int) ($written['until'] ?? 0) > $now && is_string($register792)) {
            $registers['792']['data'] = BinaryHelper::replaceByte($register792, 18, (int) ($written['byte'] ?? 0));
        }

        return $registers;
    }

    private function setCooldown(string $sn, int $seconds): void
    {
        $cooldowns = $this->decodeJsonBuffer('CommandCooldowns');
        $cooldowns[$sn] = $this->getClock()->now() + $seconds;
        $this->SetBuffer('CommandCooldowns', json_encode($cooldowns, JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<DeviceInfo> $devices
     */
    private function storeLastKnownDevices(array $devices): void
    {
        $serialized = array_map(static fn (DeviceInfo $d): array => $d->toArray(), $devices);
        $this->WriteAttributeString('LastKnownDevices', json_encode($serialized, JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getLastKnownDevicesArray(): array
    {
        $decoded = json_decode($this->ReadAttributeString('LastKnownDevices'), true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, static fn (mixed $i): bool => is_array($i)));
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonBuffer(string $name): array
    {
        $decoded = json_decode($this->GetBuffer($name), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function buildDiagnosticsSummaryText(): string
    {
        $ts = (int) $this->GetBuffer('LastSuccessTs');
        $timeStr = $ts > 0 ? date('Y-m-d H:i:s', $ts) : $this->Translate('never');
        $latency = $this->GetBuffer('LastLatencyMs');
        $failures = (int) $this->GetBuffer('FailureCount');

        return sprintf(
            $this->Translate('Last success: %s | Latency: %s ms | Consecutive errors: %d'),
            $timeStr,
            $latency !== '' ? $latency : '0',
            $failures,
        );
    }

    /**
     * @return list<array<string, string>>
     */
    private function buildDetectedDevicesRows(): array
    {
        $rows = [];
        foreach ($this->getLastKnownDevicesArray() as $device) {
            $transportLabel = match ((string) ($device['transport'] ?? '')) {
                TransportType::CloudKnm->value,
                TransportType::CloudOptisoft->value,
                'cloud_myjudo_eu',
                'cloud_myjudo_com' => $this->Translate('Cloud'),
                TransportType::LocalRest->value => $this->Translate('Local (REST)'),
                default => $this->Translate('Unknown'),
            };

            $rows[] = [
                'serialNumber' => (string) ($device['serialNumber'] ?? ''),
                'deviceName' => (string) ($device['deviceName'] ?? ''),
                'status' => ((bool) ($device['online'] ?? false)) ? $this->Translate('Online') : $this->Translate('Offline'),
                'transport' => $transportLabel,
            ];
        }

        return $rows;
    }

    private function refreshDiagnosticFormFields(): void
    {
        $this->UpdateFormField('DiagnosticsSummaryLabel', 'caption', $this->buildDiagnosticsSummaryText());
        $this->UpdateFormField('DetectedDevicesList', 'values', json_encode($this->buildDetectedDevicesRows(), JSON_THROW_ON_ERROR));
    }

    private function logDebug(string $topic, string $message): null
    {
        $this->SendDebug($topic, SecretSanitizer::sanitizeString($message), 0);

        return null;
    }
}
