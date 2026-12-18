<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/autoload.php';

use JuControl\Domain\DeviceTypeRegistry;
use JuControl\Protocol\DataFlow;
use JuControl\Symcon\ActionMapper;
use JuControl\Symcon\PresentationFactory;
use JuControl\Symcon\StateMapper;
use JuControl\Symcon\VariableCatalog;

class JuControlDevice extends IPSModuleStrict
{
    private const STATUS_WRONG_DEVICETYPE = 202;
    private const STATUS_NOT_ONLINE = 203;
    private const STATUS_NOT_FOUND = 204;
    private const STATUS_INFORMATION_INCOMPLETE = 205;
    private const STATUS_NO_GATEWAY = 206;
    private const STATUS_GATEWAY_UNAVAILABLE = 207;

    private const PROP_SERIALNUMBER = 'SerialNumber';
    private const PROP_DEVICETYPE = 'DeviceType';
    private const PROP_SHOW_WATERSCENE = 'ShowWaterSceneConfig';
    private const PROP_SHOW_DIAGNOSTICS = 'ShowDiagnosticVariables';

    private const ATTR_CAPABILITIES = 'KnownCapabilities';
    private const ATTR_NAME_MIGRATION_VERSION = 'VariableNameMigrationVersion';
    private const NAME_MIGRATION_TARGET_VERSION = 2;

    private const LEGACY_TIMERS = ['RefreshTimer', 'SleepTimer'];
    private const LEGACY_SERIAL_IDENT = 'deviceSN';
    private const TRIGGER_IDENTS = ['startBatteryTest', 'startMicroLeakTest'];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString(self::PROP_SERIALNUMBER, '');
        $this->RegisterPropertyString(self::PROP_DEVICETYPE, '');
        $this->RegisterPropertyBoolean(self::PROP_SHOW_WATERSCENE, true);
        $this->RegisterPropertyBoolean(self::PROP_SHOW_DIAGNOSTICS, true);
        $this->RegisterAttributeString(self::ATTR_CAPABILITIES, '[]');
        $this->RegisterAttributeInteger(self::ATTR_NAME_MIGRATION_VERSION, 0);

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
    }

    public function GetCompatibleParents(): string
    {
        return json_encode([
            'type' => 'connect',
            'moduleIDs' => [DataFlow::MODULE_CLOUD_GATEWAY],
        ], JSON_THROW_ON_ERROR);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        foreach (self::LEGACY_TIMERS as $timer) {
            $timerId = $this->findObjectIdByIdent($timer);
            if ($timerId !== false && IPS_EventExists($timerId)) {
                IPS_DeleteEvent($timerId);
            }
        }

        $serial = $this->serialNumber();
        $this->SetReceiveDataFilter($this->buildReceiveFilter($serial));
        $this->registerParentMessage();

        if ($serial === '' || $this->configuredDeviceType() === '') {
            $this->SetStatus(self::STATUS_INFORMATION_INCOMPLETE);

            return;
        }

        $family = $this->configuredFamily();
        if ($family === null) {
            $this->SetStatus(self::STATUS_WRONG_DEVICETYPE);

            return;
        }

        $this->maintainVariables($family, $this->effectiveCapabilities());

        if ($this->ReadAttributeInteger(self::ATTR_NAME_MIGRATION_VERSION) < self::NAME_MIGRATION_TARGET_VERSION) {
            $this->ResetVariableNames(false);
            if ($this->isTranslationActive()) {
                $this->WriteAttributeInteger(self::ATTR_NAME_MIGRATION_VERSION, self::NAME_MIGRATION_TARGET_VERSION);
            }
        }

        if (!$this->HasActiveParent()) {
            $this->SetStatus(self::STATUS_NO_GATEWAY);

            return;
        }

        $this->SetStatus(IS_ACTIVE);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->pullState();
        }
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELMESSAGE && ($Data[0] ?? null) === KR_READY) {
            $this->pullState();

            return;
        }

        if ($Message === IM_CHANGESTATUS) {
            $this->refreshParentStatus();
        }
    }

    public function ReceiveData(string $JSONString): string
    {
        try {
            $payload = json_decode($JSONString, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return '';
        }

        if (!is_array($payload)) {
            return '';
        }

        match ((string) ($payload['Action'] ?? '')) {
            DataFlow::ACTION_STATE_UPDATE => $this->applyState($payload),
            DataFlow::ACTION_DEVICE_STATUS => $this->applyDeviceStatus($payload),
            DataFlow::ACTION_GATEWAY_STATUS => $this->applyGatewayStatus($payload),
            default => null,
        };

        return '';
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'TestConnection':
                $this->UpdateFormField('ActionResultLabel', 'caption', $this->Translate($this->TestConnection() ? 'Success!' : 'Error!'));

                return;

            case 'RefreshData':
                $this->UpdateFormField('ActionResultLabel', 'caption', $this->Translate($this->RefreshData() ? 'Success!' : 'Error!'));

                return;

            case 'AdoptSerialNumber':
                $this->adoptLegacySerialNumber();

                return;

            case 'ResetVariableNames':
                $updated = $this->ResetVariableNames((bool) $Value);
                $this->UpdateFormField(
                    'ActionResultLabel',
                    'caption',
                    sprintf($this->Translate('%d variable names updated.'), $updated),
                );

                return;

            default:
                $this->handleVariableAction($Ident, $Value);
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'MigrationBanner') {
                $element['caption'] = $this->migrationBannerText();
            }
        }
        unset($element);

        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    public function RefreshData(): bool
    {
        return ($this->sendToParent(DataFlow::encodeToParent(DataFlow::ACTION_REQUEST_REFRESH))['ok'] ?? false) === true;
    }

    public function TestConnection(): bool
    {
        return ($this->sendToParent(DataFlow::encodeToParent(DataFlow::ACTION_TEST_CONNECTION))['ok'] ?? false) === true;
    }

    public function ResetVariableNames(bool $OverwriteCustomNames = false): int
    {
        $family = $this->configuredFamily();
        if ($family === null) {
            return 0;
        }

        $updated = 0;
        foreach (VariableCatalog::forFamily($family) as $definition) {
            $varId = $this->findObjectIdByIdent($definition->ident);
            if ($varId === false) {
                continue;
            }

            $targetName = $this->Translate($definition->name);
            $currentName = IPS_GetName($varId);
            if ($currentName === $targetName) {
                continue;
            }

            if (!$OverwriteCustomNames && !VariableCatalog::isKnownDefaultName($definition, $currentName, $targetName)) {
                continue;
            }

            IPS_SetName($varId, $targetName);
            $updated++;
        }

        return $updated;
    }

    private function maintainVariables(string $family, array $capabilities): void
    {
        foreach (VariableCatalog::forFamily($family) as $position => $definition) {
            if ($definition->requires !== null && !in_array($definition->requires, $capabilities, true)) {
                continue;
            }

            $ipsType = $this->ipsVariableType($definition->type);

            if (!$this->isGroupVisible($definition->group)) {
                $existingId = $this->findObjectIdByIdent($definition->ident);
                if ($existingId === false) {
                    continue;
                }
                if (IPS_HasChildren($existingId)) {
                    IPS_SetHidden($existingId, true);
                    $this->DisableAction($definition->ident);
                    $this->SendDebug(
                        __FUNCTION__,
                        sprintf('Variable "%s" has child objects and was hidden instead of deleted.', $definition->ident),
                        0,
                    );

                    continue;
                }

                $this->MaintainVariable($definition->ident, $this->Translate($definition->name), $ipsType, [], $position, false);

                continue;
            }

            $this->MaintainVariable(
                $definition->ident,
                $this->Translate($definition->name),
                $ipsType,
                PresentationFactory::build($definition, fn (string $text): string => $this->Translate($text)),
                $position,
                true,
            );

            $varId = $this->findObjectIdByIdent($definition->ident);
            if ($varId !== false) {
                IPS_SetHidden($varId, false);
            }

            if (in_array($family, $definition->actionFamilies, true)) {
                $this->EnableAction($definition->ident);
            } else {
                $this->DisableAction($definition->ident);
            }
        }
    }

    /**
     * Die Namensmigration gilt erst als erledigt, wenn Translate() im aktuellen Kontext tatsächlich übersetzt.
     * Läuft ApplyChanges() in einem Kontext ohne Übersetzung (z. B. Kernel-Start), würde sonst ein
     * englischer Zustand dauerhaft als „migriert“ markiert und die deutschen Namen nie gesetzt.
     */
    private function isTranslationActive(): bool
    {
        foreach (VariableCatalog::all() as $definition) {
            if ($this->Translate($definition->name) !== $definition->name) {
                return true;
            }
        }

        return false;
    }

    private function isGroupVisible(string $group): bool
    {
        return match ($group) {
            'water_scenes' => $this->ReadPropertyBoolean(self::PROP_SHOW_WATERSCENE),
            'diagnostics' => $this->ReadPropertyBoolean(self::PROP_SHOW_DIAGNOSTICS),
            default => true,
        };
    }

    private function ipsVariableType(int $type): int
    {
        return match ($type) {
            VariableCatalog::TYPE_BOOLEAN => VARIABLETYPE_BOOLEAN,
            VariableCatalog::TYPE_INTEGER => VARIABLETYPE_INTEGER,
            VariableCatalog::TYPE_FLOAT => VARIABLETYPE_FLOAT,
            default => VARIABLETYPE_STRING,
        };
    }

    private function applyState(array $payload): void
    {
        if (!$this->isForThisDevice($payload)) {
            return;
        }

        $family = $this->configuredFamily();
        if ($family === null) {
            return;
        }

        if (VariableCatalog::familyKey((string) ($payload['DeviceType'] ?? '')) !== $family) {
            $this->SetStatus(self::STATUS_WRONG_DEVICETYPE);

            return;
        }

        $capabilities = $this->capabilityList($payload['Capabilities'] ?? []);
        if ($capabilities !== $this->knownCapabilities()) {
            $this->WriteAttributeString(self::ATTR_CAPABILITIES, json_encode($capabilities, JSON_THROW_ON_ERROR));
            $this->maintainVariables($family, $this->effectiveCapabilities($capabilities));
        }

        $state = is_array($payload['State'] ?? null) ? $payload['State'] : [];
        foreach (StateMapper::map($state, $family) as $ident => $value) {
            $this->setIfExists($ident, $value);
        }

        $this->SetStatus((bool) ($payload['Online'] ?? false) ? IS_ACTIVE : self::STATUS_NOT_ONLINE);
    }

    private function applyDeviceStatus(array $payload): void
    {
        if (!$this->isForThisDevice($payload)) {
            return;
        }

        match ((string) ($payload['Status'] ?? '')) {
            'online' => $this->SetStatus(IS_ACTIVE),
            'offline' => $this->SetStatus(self::STATUS_NOT_ONLINE),
            'not_found' => $this->SetStatus(self::STATUS_NOT_FOUND),
            'wrong_type' => $this->SetStatus(self::STATUS_WRONG_DEVICETYPE),
            default => null,
        };
    }

    private function applyGatewayStatus(array $payload): void
    {
        if ($this->GetStatus() === self::STATUS_NO_GATEWAY || $this->GetStatus() === self::STATUS_GATEWAY_UNAVAILABLE) {
            if ((bool) ($payload['Online'] ?? false)) {
                $this->SetStatus(IS_ACTIVE);
            }

            return;
        }

        if (!(bool) ($payload['Online'] ?? false)) {
            $this->SetStatus(self::STATUS_GATEWAY_UNAVAILABLE);
        }
    }

    private function refreshParentStatus(): void
    {
        if ($this->serialNumber() === '' || $this->configuredFamily() === null) {
            return;
        }

        if (!$this->HasActiveParent()) {
            $this->SetStatus(self::STATUS_NO_GATEWAY);

            return;
        }

        if (in_array($this->GetStatus(), [self::STATUS_NO_GATEWAY, self::STATUS_GATEWAY_UNAVAILABLE], true)) {
            $this->SetStatus(IS_ACTIVE);
        }
    }

    private function pullState(): void
    {
        if ($this->serialNumber() === '' || $this->configuredFamily() === null || !$this->HasActiveParent()) {
            return;
        }

        $response = $this->sendToParent(DataFlow::encodeToParent(DataFlow::ACTION_GET_DEVICE_STATE, [
            'SerialNumber' => $this->serialNumber(),
        ]));

        if (is_array($response['state'] ?? null)) {
            $this->applyState($response['state']);
        }
    }

    private function handleVariableAction(string $ident, mixed $value): void
    {
        $serial = $this->serialNumber();
        if ($serial === '' || $this->configuredFamily() === null) {
            $this->SendDebug(__FUNCTION__, 'Device is not configured; action ignored.', 0);

            return;
        }

        try {
            $context = $this->currentValues(ActionMapper::contextIdentsFor($ident));
            $command = ActionMapper::map($ident, $value, $context, $this->saltTankCapacityKg());
        } catch (InvalidArgumentException $exception) {
            $this->SendDebug(__FUNCTION__, $exception->getMessage(), 0);

            return;
        }

        if ($command === null) {
            $this->SendDebug(__FUNCTION__, sprintf('No device command required for %s.', $ident), 0);

            return;
        }

        $response = $this->sendToParent(DataFlow::encodeToParent(DataFlow::ACTION_EXECUTE_COMMAND, [
            'SerialNumber' => $serial,
            'DeviceType' => $this->configuredDeviceType(),
            'Command' => $command['command'],
            'Value' => $command['value'],
            'Context' => $command['context'],
        ]));

        if (($response['ok'] ?? false) !== true) {
            $this->SendDebug(__FUNCTION__, (string) ($response['error'] ?? 'Command failed.'), 0);

            return;
        }

        $updated = is_array($response['updatedState'] ?? null) ? $response['updatedState'] : [];
        foreach ($updated as $updatedIdent => $updatedValue) {
            $this->setIfExists((string) $updatedIdent, $updatedValue);
        }

        if (in_array($ident, self::TRIGGER_IDENTS, true)) {
            $this->setIfExists($ident, false);
        } elseif (!array_key_exists($ident, $updated)) {
            $this->setIfExists($ident, $value);
        }
    }

    private function adoptLegacySerialNumber(): void
    {
        $legacy = $this->legacySerialNumber();
        if ($legacy === '') {
            $this->UpdateFormField('ActionResultLabel', 'caption', $this->Translate('No legacy serial number available.'));

            return;
        }

        $this->UpdateFormField('SerialNumber', 'value', $legacy);
        $this->UpdateFormField('ActionResultLabel', 'caption', $this->Translate('Serial number adopted. Save the configuration to apply it.'));
    }

    private function migrationBannerText(): string
    {
        if ($this->serialNumber() !== '') {
            return '';
        }

        $legacy = $this->legacySerialNumber();
        if ($legacy !== '') {
            return sprintf($this->Translate('Legacy serial number found: %s. Press the adopt button and save.'), $legacy);
        }

        return $this->Translate('Serial number is missing.');
    }

    private function legacySerialNumber(): string
    {
        if ($this->findObjectIdByIdent(self::LEGACY_SERIAL_IDENT) === false) {
            return '';
        }

        return trim((string) $this->GetValue(self::LEGACY_SERIAL_IDENT));
    }

    private function registerParentMessage(): void
    {
        $parentId = (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        if ($parentId > 0) {
            $this->RegisterMessage($parentId, IM_CHANGESTATUS);
        }
    }

    private function sendToParent(string $json): array
    {
        $raw = $this->SendDataToParent($json);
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

    private function findObjectIdByIdent(string $ident): int|false
    {
        return @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
    }

    private function setIfExists(string $ident, mixed $value): void
    {
        if ($this->findObjectIdByIdent($ident) !== false) {
            $this->SetValue($ident, $value);
        }
    }

    /**
     * @param list<string> $idents
     * @return array<string, mixed>
     */
    private function currentValues(array $idents): array
    {
        $values = [];
        foreach ($idents as $ident) {
            if ($this->findObjectIdByIdent($ident) !== false) {
                $values[$ident] = $this->GetValue($ident);
            }
        }

        return $values;
    }

    private function isForThisDevice(array $payload): bool
    {
        return (string) ($payload['SerialNumber'] ?? '') === $this->serialNumber();
    }

    private function buildReceiveFilter(string $serial): string
    {
        if ($serial === '') {
            return '.*"Action":"GatewayStatus".*';
        }

        return '.*("SerialNumber":"' . preg_quote($serial, '/') . '"|"Action":"GatewayStatus").*';
    }

    /**
     * @return list<string>
     */
    private function capabilityList(mixed $capabilities): array
    {
        if (!is_array($capabilities)) {
            return [];
        }

        $names = array_filter($capabilities, 'is_string');
        sort($names);

        return array_values(array_unique($names));
    }

    /**
     * @return list<string>
     */
    private function knownCapabilities(): array
    {
        $decoded = json_decode($this->ReadAttributeString(self::ATTR_CAPABILITIES), true);

        return is_array($decoded) ? $this->capabilityList($decoded) : [];
    }

    /**
     * Kombiniert statische Geräte-Capabilities aus der Registry mit dynamisch gemeldeten Capabilities.
     *
     * @param list<string>|null $dynamicCapabilities
     * @return list<string>
     */
    private function effectiveCapabilities(?array $dynamicCapabilities = null): array
    {
        $static = array_map(
            static fn ($capability): string => $capability->value,
            DeviceTypeRegistry::resolve($this->configuredDeviceType())->capabilities,
        );

        return $this->capabilityList(array_merge($static, $dynamicCapabilities ?? $this->knownCapabilities()));
    }

    private function serialNumber(): string
    {
        return trim($this->ReadPropertyString(self::PROP_SERIALNUMBER));
    }

    private function configuredDeviceType(): string
    {
        return trim($this->ReadPropertyString(self::PROP_DEVICETYPE));
    }

    private function configuredFamily(): ?string
    {
        return VariableCatalog::familyKey($this->configuredDeviceType());
    }

    private function saltTankCapacityKg(): int
    {
        return DeviceTypeRegistry::resolve($this->configuredDeviceType())->saltTankCapacityKg;
    }
}
