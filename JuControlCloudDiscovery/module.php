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
use JuControl\Domain\DeviceInfo;
use JuControl\Http\CurlHttpClient;
use JuControl\Http\HttpClientInterface;
use JuControl\Http\HttpException;
use JuControl\Http\SecretSanitizer;
use JuControl\Protocol\DataFlow;

class JuControlCloudDiscovery extends IPSModuleStrict
{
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
        $this->RegisterPropertyBoolean('EnableOptiSoftRelay', true);

        $this->SetBuffer('DiscoveredAccount', '{}');
        $this->SetBuffer('LastError', '');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->SetBuffer('LastError', '');
        $cached = $this->readDiscoveredAccount();
        $currentUser = strtolower(trim($this->ReadPropertyString('Username')));
        $cachedUser = strtolower(trim((string) ($cached['username'] ?? '')));
        if ($cachedUser !== '' && $cachedUser !== $currentUser) {
            $this->SetBuffer('DiscoveredAccount', '{}');
        }

        $this->SetStatus(102);
    }

    public function GetConfigurationForm(): string
    {
        /** @var array<string, mixed> $form */
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);

        $result = $this->buildDiscoveryData();

        if (is_array($form['actions'] ?? null)) {
            foreach ($form['actions'] as &$action) {
                $name = (string) ($action['name'] ?? '');
                if ($name === 'StatusBanner') {
                    $action['caption'] = $result['banner'];
                    $action['visible'] = $result['banner'] !== '';
                } elseif ($name === 'CloudAccountsConfigurator') {
                    $action['values'] = $result['values'];
                }
            }
            unset($action);
        }

        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident !== 'Discover') {
            return;
        }

        $this->runDiscovery();
        $result = $this->buildDiscoveryData();
        $this->UpdateFormField('StatusBanner', 'caption', $result['banner']);
        $this->UpdateFormField('StatusBanner', 'visible', $result['banner'] !== '');
        $this->UpdateFormField('CloudAccountsConfigurator', 'values', json_encode($result['values'], JSON_THROW_ON_ERROR));
    }

    private function runDiscovery(): void
    {
        $username = trim($this->ReadPropertyString('Username'));
        $password = $this->ReadPropertyString('Password');
        $enableOptiSoft = $this->ReadPropertyBoolean('EnableOptiSoftRelay');

        if ($username === '' || $password === '') {
            $this->SetBuffer('LastError', $this->Translate('Please enter username and password and save the settings first.'));

            return;
        }

        $httpClient = $this->injectedHttpClient ?? new CurlHttpClient();
        $clock = $this->injectedClock ?? new SystemClock();
        $tokenStore = new TokenStore();

        $logger = function (string $topic, string $message): void {
            $this->SendDebug($topic, SecretSanitizer::sanitizeString($message), 0);
        };

        $facade = new JuControlCloudFacade(
            euClient: new MyJudoEuClient($httpClient, $tokenStore, clock: $clock, logger: $logger),
            comClient: new MyJudoComClient($httpClient, $tokenStore, logger: $logger),
            tokenStore: $tokenStore,
            username: $username,
            password: $password,
            enableOptiSoftRelay: $enableOptiSoft,
            clock: $clock,
            logger: $logger,
        );

        try {
            $devices = $facade->listDevices();
            $this->SetBuffer('DiscoveredAccount', json_encode([
                'username' => $username,
                'enableOptiSoftRelay' => $enableOptiSoft,
                'devices' => array_map(static fn (DeviceInfo $d): array => $d->toArray(), $devices),
                'timestamp' => $clock->now(),
            ], JSON_THROW_ON_ERROR));
            $this->SetBuffer('LastError', '');
        } catch (AuthExpiredException) {
            $this->SetBuffer('LastError', $this->Translate('Authentication failed. Please check username and password.'));
        } catch (CloudApiException|HttpException $e) {
            $safeMessage = SecretSanitizer::sanitizeString($e->getMessage());
            $this->SendDebug('Discovery', $safeMessage, 0);
            $this->SetBuffer('LastError', $this->Translate('Cloud discovery failed') . ': ' . $safeMessage);
        }
    }

    /**
     * @return array{banner: string, values: list<array<string, mixed>>}
     */
    private function buildDiscoveryData(): array
    {
        $existingGateways = $this->findExistingCloudGateways();
        $configuratorsByGateway = $this->findConfiguratorsByGateway();
        $discovered = $this->readDiscoveredAccount();

        $usernameProp = trim($this->ReadPropertyString('Username'));
        $passwordProp = $this->ReadPropertyString('Password');
        $enableOptiSoftProp = $this->ReadPropertyBoolean('EnableOptiSoftRelay');

        $rowsByKey = [];

        foreach ($existingGateways as $gatewayId => $gatewayInfo) {
            $gwUser = $gatewayInfo['username'];
            $key = $gwUser !== '' ? strtolower($gwUser) : ('gateway_' . $gatewayId);
            $configuratorId = $configuratorsByGateway[$gatewayId] ?? 0;

            $status = $configuratorId > 0
                ? $this->Translate('Configured')
                : $this->Translate('Gateway exists (Configurator missing)');

            $row = [
                'Name' => $gwUser !== '' ? $gwUser : ('Gateway #' . $gatewayId),
                'Devices' => $this->Translate('Not searched yet'),
                'Status' => $status,
                'GatewayID' => '#' . $gatewayId,
                'instanceID' => $configuratorId,
            ];

            if ($configuratorId === 0 && $gwUser !== '') {
                $row['create'] = $this->buildCreateChain(
                    $gwUser,
                    $gatewayInfo['password'],
                    $gatewayInfo['enableOptiSoftRelay'],
                );
            }

            $rowsByKey[$key] = $row;
        }

        $discoveredUser = trim((string) ($discovered['username'] ?? ''));
        if ($discoveredUser !== '') {
            $key = strtolower($discoveredUser);
            /** @var list<array<string, mixed>> $devices */
            $devices = is_array($discovered['devices'] ?? null) ? $discovered['devices'] : [];
            $summary = $this->formatDeviceSummary($devices);

            if (isset($rowsByKey[$key])) {
                $rowsByKey[$key]['Devices'] = $summary;
            } else {
                $row = [
                    'Name' => $discoveredUser,
                    'Devices' => $summary,
                    'Status' => $this->Translate('Ready to create'),
                    'GatewayID' => '-',
                    'instanceID' => 0,
                ];

                if ($passwordProp !== '' && strtolower($usernameProp) === $key) {
                    $row['create'] = $this->buildCreateChain($discoveredUser, $passwordProp, $enableOptiSoftProp);
                }

                $rowsByKey[$key] = $row;
            }
        }

        $banner = trim($this->GetBuffer('LastError'));
        if ($banner === '' && $rowsByKey === []) {
            $banner = $this->Translate('Enter your myjudo.eu credentials, save, and click Search JUDO Cloud to discover your account and create Gateway + Configurator in one click.');
        }

        return [
            'banner' => $banner,
            'values' => array_values($rowsByKey),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildCreateChain(string $username, string $password, bool $enableOptiSoftRelay): array
    {
        return [
            [
                'moduleID' => DataFlow::MODULE_CONFIGURATOR,
                'configuration' => new stdClass(),
            ],
            [
                'moduleID' => DataFlow::MODULE_CLOUD_GATEWAY,
                'configuration' => [
                    'Username' => $username,
                    'Password' => $password,
                    'EnableOptiSoftRelay' => $enableOptiSoftRelay,
                ],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $devices
     */
    private function formatDeviceSummary(array $devices): string
    {
        if ($devices === []) {
            return $this->Translate('No devices found in account');
        }

        $labels = [];
        foreach ($devices as $device) {
            $name = trim((string) ($device['deviceName'] ?? ''));
            $serial = trim((string) ($device['serialNumber'] ?? ''));
            if ($name !== '' && $serial !== '') {
                $labels[] = sprintf('%s (%s)', $name, $serial);
            } elseif ($name !== '') {
                $labels[] = $name;
            } elseif ($serial !== '') {
                $labels[] = $serial;
            }
        }

        return implode(', ', $labels);
    }

    /**
     * @return array<int, array{username: string, password: string, enableOptiSoftRelay: bool}>
     */
    private function findExistingCloudGateways(): array
    {
        $gateways = [];
        foreach (IPS_GetInstanceListByModuleID(DataFlow::MODULE_CLOUD_GATEWAY) as $gatewayId) {
            $gateways[$gatewayId] = [
                'username' => trim((string) IPS_GetProperty($gatewayId, 'Username')),
                'password' => (string) IPS_GetProperty($gatewayId, 'Password'),
                'enableOptiSoftRelay' => (bool) IPS_GetProperty($gatewayId, 'EnableOptiSoftRelay'),
            ];
        }

        return $gateways;
    }

    /**
     * @return array<int, int> GatewayID => ConfiguratorID
     */
    private function findConfiguratorsByGateway(): array
    {
        $map = [];
        foreach (IPS_GetInstanceListByModuleID(DataFlow::MODULE_CONFIGURATOR) as $configuratorId) {
            $connectionId = (int) (IPS_GetInstance($configuratorId)['ConnectionID'] ?? 0);
            if ($connectionId > 0 && !isset($map[$connectionId])) {
                $map[$connectionId] = $configuratorId;
            }
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function readDiscoveredAccount(): array
    {
        $raw = $this->GetBuffer('DiscoveredAccount');
        if ($raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
