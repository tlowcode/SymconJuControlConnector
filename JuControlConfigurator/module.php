<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/autoload.php';

use JuControl\Domain\DeviceFamily;
use JuControl\Domain\DeviceTypeRegistry;
use JuControl\Domain\TransportType;
use JuControl\Protocol\DataFlow;
use JuControl\Symcon\VariableCatalog;

class JuControlConfigurator extends IPSModuleStrict
{
    public function GetCompatibleParents(): string
    {
        return json_encode([
            'type' => 'connect',
            'moduleIDs' => [DataFlow::MODULE_CLOUD_GATEWAY],
        ], JSON_THROW_ON_ERROR);
    }

    public function ReceiveData(string $JSONString): string
    {
        return '';
    }

    public function GetConfigurationForm(): string
    {
        /** @var array<string, mixed> $form */
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);

        $result = $this->buildConfiguratorData(false);

        if (is_array($form['actions'] ?? null)) {
            foreach ($form['actions'] as &$action) {
                $name = (string) ($action['name'] ?? '');
                if ($name === 'StatusBanner') {
                    $action['caption'] = $result['banner'];
                    $action['visible'] = $result['banner'] !== '';
                } elseif ($name === 'DevicesConfigurator') {
                    $action['values'] = $result['values'];
                }
            }
            unset($action);
        }

        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident !== 'Reload') {
            return;
        }

        $result = $this->buildConfiguratorData(true);
        $this->UpdateFormField('StatusBanner', 'caption', $result['banner']);
        $this->UpdateFormField('StatusBanner', 'visible', $result['banner'] !== '');
        $this->UpdateFormField('DevicesConfigurator', 'values', json_encode($result['values'], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{banner: string, values: list<array<string, mixed>>}
     */
    private function buildConfiguratorData(bool $forceRefresh): array
    {
        if (!$this->HasActiveParent()) {
            $gateways = IPS_GetInstanceListByModuleID(DataFlow::MODULE_CLOUD_GATEWAY);
            $banner = $gateways === []
                ? $this->Translate('No gateway found. Use Change Gateway to create a JuControlCloudGateway or run JuControlCloudDiscovery.')
                : $this->Translate('No active gateway connected. Please connect a JuControlCloudGateway as parent instance.');

            return [
                'banner' => $banner,
                'values' => [],
            ];
        }

        $response = $this->requestDevices($forceRefresh);
        $devices = is_array($response['devices'] ?? null) ? $response['devices'] : [];
        $ok = ($response['ok'] ?? false) === true;

        $banner = '';
        if (!$ok) {
            $error = trim((string) ($response['error'] ?? ''));
            $banner = $error !== '' ? $error : $this->Translate('Could not load devices from gateway.');
        }

        $parentId = (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        $existingBySerial = $this->findExistingDevicesByParent($parentId);

        $values = [];
        foreach ($devices as $device) {
            if (!is_array($device)) {
                continue;
            }

            $values[] = $this->buildDeviceRow($device, $existingBySerial);
        }

        return [
            'banner' => $banner,
            'values' => $values,
        ];
    }

    /**
     * @param array<string, mixed> $device
     * @param array<string, int> $existingBySerial
     * @return array<string, mixed>
     */
    private function buildDeviceRow(array $device, array $existingBySerial): array
    {
        $serial = trim((string) ($device['serialNumber'] ?? ''));
        $typeCode = trim((string) ($device['deviceType'] ?? ''));
        $definition = DeviceTypeRegistry::resolve($typeCode);
        $supported = VariableCatalog::familyKey($typeCode) !== null;

        $name = trim((string) ($device['deviceName'] ?? ''));
        if ($name === '') {
            $name = $definition->name;
        }

        $deviceTypeLabel = ($typeCode !== '' && strtolower($definition->name) !== strtolower($typeCode))
            ? sprintf('%s (%s)', $definition->name, $typeCode)
            : $definition->name;

        $familyLabel = $this->formatFamily($definition->family);

        $online = (bool) ($device['online'] ?? false);
        if (!$supported) {
            $statusLabel = $definition->family === DeviceFamily::Unknown
                ? $this->Translate('Unknown device type')
                : $this->Translate('Not supported (planned)');
        } else {
            $statusLabel = $online ? $this->Translate('Online') : $this->Translate('Offline');
        }

        $transportLabel = match ((string) ($device['transport'] ?? '')) {
            TransportType::CloudKnm->value,
            TransportType::CloudOptisoft->value,
            'cloud_myjudo_eu',
            'cloud_myjudo_com' => $this->Translate('Cloud'),
            TransportType::LocalRest->value => $this->Translate('Local (REST)'),
            default => $this->Translate('Unknown'),
        };

        $row = [
            'Name' => $name,
            'SerialNumber' => $serial,
            'DeviceType' => $deviceTypeLabel,
            'Family' => $familyLabel,
            'Status' => $statusLabel,
            'Transport' => $transportLabel,
            'instanceID' => $existingBySerial[$serial] ?? 0,
        ];

        if ($supported && $serial !== '') {
            $row['create'] = [
                'moduleID' => DataFlow::MODULE_DEVICE,
                'configuration' => [
                    'SerialNumber' => $serial,
                    'DeviceType' => $typeCode,
                ],
            ];
        }

        return $row;
    }

    private function formatFamily(DeviceFamily $family): string
    {
        return match ($family) {
            DeviceFamily::SoftenerSafe => 'i-soft SAFE',
            DeviceFamily::SoftenerKSafe => 'i-soft K SAFE+',
            DeviceFamily::SoftenerBasic => 'i-soft',
            DeviceFamily::SoftenerProCloud => 'i-soft PRO',
            DeviceFamily::OptiSoftPlus => 'i-soft plus',
            DeviceFamily::Softwell => 'SOFTwell',
            DeviceFamily::LeakageZewa => $this->Translate('Leakage guard (ZEWA)'),
            DeviceFamily::DosingPump => $this->Translate('Dosing pump (i-dos)'),
            DeviceFamily::Specialty => $this->Translate('Specialty device'),
            DeviceFamily::Unknown => $this->Translate('Unknown'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function requestDevices(bool $forceRefresh): array
    {
        $raw = $this->SendDataToParent(DataFlow::encodeToParent(DataFlow::ACTION_GET_DEVICES, [
            'forceRefresh' => $forceRefresh,
        ]));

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

    /**
     * @return array<string, int>
     */
    private function findExistingDevicesByParent(int $parentId): array
    {
        if ($parentId <= 0) {
            return [];
        }

        $matched = [];
        foreach (IPS_GetInstanceListByModuleID(DataFlow::MODULE_DEVICE) as $instanceId) {
            $connectionId = (int) (IPS_GetInstance($instanceId)['ConnectionID'] ?? 0);
            if ($connectionId !== $parentId) {
                continue;
            }

            $serial = trim((string) IPS_GetProperty($instanceId, 'SerialNumber'));
            if ($serial !== '') {
                $matched[$serial] = $instanceId;
            }
        }

        return $matched;
    }
}
