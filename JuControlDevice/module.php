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
    private const PROP_VARIABLE_NAME_LANGUAGE = 'VariableNameLanguage';

    private const ATTR_CAPABILITIES = 'KnownCapabilities';
    private const ATTR_CLOUD_DEVICETYPE = 'CloudDeviceType';
    private const ATTR_CLOUD_DEVICETYPE_SERIAL = 'CloudDeviceTypeSerial';
    private const ATTR_HIDDEN_BY_MODULE = 'HiddenByModule';
    private const ATTR_NAME_MIGRATION_VERSION = 'VariableNameMigrationVersion';
    private const ATTR_NAME_LANGUAGE_APPLIED = 'VariableNameLanguageApplied';
    private const NAME_MIGRATION_TARGET_VERSION = 3;

    private const LANGUAGE_AUTO = 'auto';
    private const LANGUAGE_GERMAN = 'de';
    private const LANGUAGE_ENGLISH = 'en';
    private const LOG_SENDER = 'JuControlDevice';
    private const LOG_SAMPLE_NAMES = ['Water stop', 'Desired water hardness', 'Salt storage'];
    private const LOG_LIST_LIMIT = 10;

    private const LEGACY_TIMERS = ['RefreshTimer', 'SleepTimer'];
    private const LEGACY_SERIAL_IDENT = 'deviceSN';
    private const SALT_STOCK_IDENT = 'setSaltStock';
    private const TRIGGER_IDENTS = ['startBatteryTest', 'startMicroLeakTest'];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString(self::PROP_SERIALNUMBER, '');
        $this->RegisterPropertyString(self::PROP_DEVICETYPE, '');
        $this->RegisterPropertyBoolean(self::PROP_SHOW_WATERSCENE, true);
        $this->RegisterPropertyBoolean(self::PROP_SHOW_DIAGNOSTICS, true);
        $this->RegisterPropertyString(self::PROP_VARIABLE_NAME_LANGUAGE, self::LANGUAGE_AUTO);
        $this->RegisterAttributeString(self::ATTR_CAPABILITIES, '[]');
        $this->RegisterAttributeString(self::ATTR_CLOUD_DEVICETYPE, '');
        $this->RegisterAttributeString(self::ATTR_CLOUD_DEVICETYPE_SERIAL, '');
        $this->RegisterAttributeString(self::ATTR_HIDDEN_BY_MODULE, '');
        $this->RegisterAttributeInteger(self::ATTR_NAME_MIGRATION_VERSION, 0);
        $this->RegisterAttributeString(self::ATTR_NAME_LANGUAGE_APPLIED, '');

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

        $this->migrateVariableNamesIfNeeded();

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
                $this->UpdateFormField('ActionResultLabel', 'caption', $this->localizedText($this->TestConnection() ? 'Success!' : 'Error!'));

                return;

            case 'RefreshData':
                $this->UpdateFormField('ActionResultLabel', 'caption', $this->localizedText($this->RefreshData() ? 'Success!' : 'Error!'));

                return;

            case 'AdoptSerialNumber':
                $this->adoptLegacySerialNumber();

                return;

            case 'ResetVariableNames':
                $this->logNames(sprintf('RequestAction ResetVariableNames received (overwriteCustom=%s)', $this->yesNo((bool) $Value)));
                $updated = $this->applyVariableNames((bool) $Value, 'button');
                $this->UpdateFormField(
                    'ActionResultLabel',
                    'caption',
                    sprintf($this->localizedText('%d variable names updated.'), $updated),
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
        return $this->applyVariableNames($OverwriteCustomNames, 'api');
    }

    private function maintainVariables(string $family, array $capabilities): void
    {
        $this->adoptVariablesHiddenByEarlierVersions($family);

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
                    $this->hideVariable($definition->ident, $existingId);
                    $this->DisableAction($definition->ident);
                    $this->SendDebug(
                        __FUNCTION__,
                        sprintf('Variable "%s" has child objects and was hidden instead of deleted.', $definition->ident),
                        0,
                    );

                    continue;
                }

                $this->MaintainVariable($definition->ident, $this->localizedText($definition->name), $ipsType, [], $position, false);

                continue;
            }

            $this->MaintainVariable(
                $definition->ident,
                $this->localizedText($definition->name),
                $ipsType,
                PresentationFactory::build(
                    $definition,
                    fn (string $text): string => $this->localizedText($text),
                    $definition->ident === self::SALT_STOCK_IDENT ? $this->saltTankCapacityKg() : null,
                ),
                $position,
                true,
            );

            $this->unhideVariable($definition->ident);

            if (in_array($family, $definition->actionFamilies, true)) {
                $this->EnableAction($definition->ident);
            } else {
                $this->DisableAction($definition->ident);
            }
        }
    }

    /**
     * Merkt sich, was das Modul selbst ausblendet: Die Sichtbarkeit gehört dem Anwender, seine
     * ausgeblendeten Variablen dürfen beim Speichern der Instanz nicht wieder auftauchen.
     */
    private function hideVariable(string $ident, int $variableId): void
    {
        if (IPS_GetObject($variableId)['ObjectIsHidden']) {
            return;
        }

        IPS_SetHidden($variableId, true);
        $this->writeHiddenByModule([...$this->hiddenByModule(), $ident]);
    }

    /**
     * Frühere 2.0-Stände blendeten Variablen abgeschalteter Gruppen aus, ohne es sich zu merken.
     */
    private function adoptVariablesHiddenByEarlierVersions(string $family): void
    {
        if ($this->ReadAttributeString(self::ATTR_HIDDEN_BY_MODULE) !== '') {
            return;
        }

        $hidden = [];
        foreach (VariableCatalog::forFamily($family) as $definition) {
            $variableId = $this->isGroupVisible($definition->group) ? false : $this->findObjectIdByIdent($definition->ident);
            if ($variableId !== false && IPS_GetObject($variableId)['ObjectIsHidden']) {
                $hidden[] = $definition->ident;
            }
        }
        $this->writeHiddenByModule($hidden);
    }

    private function unhideVariable(string $ident): void
    {
        $hidden = $this->hiddenByModule();
        if (!in_array($ident, $hidden, true)) {
            return;
        }

        $variableId = $this->findObjectIdByIdent($ident);
        if ($variableId !== false) {
            IPS_SetHidden($variableId, false);
        }
        $this->writeHiddenByModule(array_diff($hidden, [$ident]));
    }

    /**
     * @return list<string>
     */
    private function hiddenByModule(): array
    {
        $decoded = json_decode($this->ReadAttributeString(self::ATTR_HIDDEN_BY_MODULE), true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    /**
     * @param array<int, string> $idents
     */
    private function writeHiddenByModule(array $idents): void
    {
        $this->WriteAttributeString(self::ATTR_HIDDEN_BY_MODULE, json_encode(array_values(array_unique($idents)), JSON_THROW_ON_ERROR));
    }

    private function migrateVariableNamesIfNeeded(): void
    {
        $storedVersion = $this->ReadAttributeInteger(self::ATTR_NAME_MIGRATION_VERSION);
        $appliedLanguage = $this->ReadAttributeString(self::ATTR_NAME_LANGUAGE_APPLIED);
        $language = $this->variableNameLanguage();

        if ($storedVersion >= self::NAME_MIGRATION_TARGET_VERSION && $appliedLanguage === $language) {
            return;
        }

        $this->logNames(sprintf(
            'Name migration: storedVersion=%d target=%d appliedLanguage=%s effectiveLanguage=%s -> running reset',
            $storedVersion,
            self::NAME_MIGRATION_TARGET_VERSION,
            $appliedLanguage === '' ? '-' : $appliedLanguage,
            $language,
        ));

        $this->applyVariableNames(false, 'migration');
        $this->WriteAttributeInteger(self::ATTR_NAME_MIGRATION_VERSION, self::NAME_MIGRATION_TARGET_VERSION);
        $this->WriteAttributeString(self::ATTR_NAME_LANGUAGE_APPLIED, $language);
    }

    private function applyVariableNames(bool $overwriteCustomNames, string $trigger): int
    {
        $setting = $this->ReadPropertyString(self::PROP_VARIABLE_NAME_LANGUAGE);
        $systemLanguage = $this->systemLanguage();
        $language = $this->variableNameLanguage();
        $german = self::germanTranslations();

        $this->logNames(sprintf(
            'ResetVariableNames trigger=%s overwriteCustom=%s systemLanguage=%s setting=%s effectiveLanguage=%s localeDe=%d keys',
            $trigger,
            $this->yesNo($overwriteCustomNames),
            $systemLanguage === '' ? '-' : $systemLanguage,
            $setting,
            $language,
            count($german),
        ));
        $this->logNames('Translate() samples: ' . implode(', ', array_map(
            fn (string $name): string => sprintf("'%s' => '%s' (locale.json de: '%s', used: '%s')", $name, $this->Translate($name), $german[$name] ?? '-', $this->localizedText($name)),
            self::LOG_SAMPLE_NAMES,
        )));
        if ($language === self::LANGUAGE_ENGLISH && $setting === self::LANGUAGE_AUTO) {
            $this->logNames(sprintf(
                "Effective language is English: Translate() follows the operating system language of the Symcon server ('%s'), not the console language. Set \"Variable name language\" to German in the instance configuration.",
                $systemLanguage,
            ));
        }

        $family = $this->configuredFamily();
        if ($family === null) {
            $this->logNames(sprintf("No device family for DeviceType '%s' -> nothing renamed", $this->configuredDeviceType()));

            return 0;
        }

        $definitions = VariableCatalog::forFamily($family);
        $renamed = [];
        $customKept = [];
        $missing = [];
        $alreadyCorrect = 0;
        foreach ($definitions as $definition) {
            $varId = $this->findObjectIdByIdent($definition->ident);
            if ($varId === false) {
                $missing[] = $definition->ident;

                continue;
            }

            $targetName = $this->localizedText($definition->name);
            $currentName = IPS_GetName($varId);
            if ($currentName === $targetName) {
                $alreadyCorrect++;

                continue;
            }

            $isDefaultName = VariableCatalog::isKnownDefaultName($definition, $currentName, $targetName)
                || trim($currentName) === ($german[$definition->name] ?? null);
            if (!$overwriteCustomNames && !$isDefaultName) {
                $customKept[] = sprintf("%s='%s'", $definition->ident, $currentName);

                continue;
            }

            IPS_SetName($varId, $targetName);
            $renamed[] = sprintf("%s '%s' -> '%s'", $definition->ident, $currentName, $targetName);
        }

        $this->logNames(sprintf(
            'Result family=%s definitions=%d found=%d renamed=%d alreadyCorrect=%d customKept=%d missingIdent=%d',
            $family,
            count($definitions),
            count($definitions) - count($missing),
            count($renamed),
            $alreadyCorrect,
            count($customKept),
            count($missing),
        ));
        foreach (['Renamed' => $renamed, 'Kept as custom name (not a known default name)' => $customKept, 'Ident not found (variable not created)' => $missing] as $label => $entries) {
            if ($entries !== []) {
                $this->logNames($label . ': ' . $this->limitedList($entries));
            }
        }

        return count($renamed);
    }

    /**
     * Translate() übersetzt nach der Betriebssystemsprache des Symcon-Servers (IPS_GetSystemLanguage),
     * nicht nach der Sprache der Konsole. Deshalb wird die Sprache der Variablennamen selbst bestimmt.
     */
    private function variableNameLanguage(): string
    {
        $setting = $this->ReadPropertyString(self::PROP_VARIABLE_NAME_LANGUAGE);
        if ($setting === self::LANGUAGE_GERMAN || $setting === self::LANGUAGE_ENGLISH) {
            return $setting;
        }

        if (str_starts_with(strtolower($this->systemLanguage()), 'de')) {
            return self::LANGUAGE_GERMAN;
        }

        foreach (self::LOG_SAMPLE_NAMES as $name) {
            if ($this->Translate($name) !== $name) {
                return self::LANGUAGE_GERMAN;
            }
        }

        return self::LANGUAGE_ENGLISH;
    }

    private function localizedText(string $text): string
    {
        if ($this->variableNameLanguage() !== self::LANGUAGE_GERMAN) {
            return $text;
        }

        return self::germanTranslations()[$text] ?? $this->Translate($text);
    }

    /**
     * @return array<string, string>
     */
    private static function germanTranslations(): array
    {
        static $translations = null;
        if ($translations === null) {
            $locale = json_decode((string) @file_get_contents(__DIR__ . '/locale.json'), true);
            $translations = is_array($locale['translations']['de'] ?? null) ? $locale['translations']['de'] : [];
        }

        return $translations;
    }

    private function systemLanguage(): string
    {
        return function_exists('IPS_GetSystemLanguage') ? (string) IPS_GetSystemLanguage() : '';
    }

    private function logNames(string $message): void
    {
        IPS_LogMessage(self::LOG_SENDER, sprintf('#%d %s', $this->InstanceID, $message));
        $this->SendDebug('VariableNames', $message, 0);
    }

    /**
     * @param list<string> $entries
     */
    private function limitedList(array $entries): string
    {
        $shown = array_slice($entries, 0, self::LOG_LIST_LIMIT);
        $rest = count($entries) - count($shown);

        return implode(', ', $shown) . ($rest > 0 ? sprintf(' (+%d more)', $rest) : '');
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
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

        $cloudDeviceType = trim((string) ($payload['DeviceType'] ?? ''));
        if (VariableCatalog::familyKey($cloudDeviceType) !== $family) {
            $this->SetStatus(self::STATUS_WRONG_DEVICETYPE);

            return;
        }

        $capabilities = $this->capabilityList($payload['Capabilities'] ?? []);
        if ($capabilities !== $this->knownCapabilities() || $cloudDeviceType !== $this->cloudDeviceType()) {
            $this->WriteAttributeString(self::ATTR_CAPABILITIES, json_encode($capabilities, JSON_THROW_ON_ERROR));
            $this->WriteAttributeString(self::ATTR_CLOUD_DEVICETYPE, $cloudDeviceType);
            $this->WriteAttributeString(self::ATTR_CLOUD_DEVICETYPE_SERIAL, $this->serialNumber());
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
            $this->LogMessage(sprintf('Command "%s" not sent: %s', $ident, $exception->getMessage()), KL_WARNING);

            return;
        }

        if ($command === null) {
            $this->SendDebug(__FUNCTION__, sprintf('No device command required for %s.', $ident), 0);

            return;
        }

        $response = $this->sendToParent(DataFlow::encodeToParent(DataFlow::ACTION_EXECUTE_COMMAND, [
            'SerialNumber' => $serial,
            'DeviceType' => $this->effectiveDeviceType(),
            'Command' => $command['command'],
            'Value' => $command['value'],
            'Context' => $command['context'],
        ]));

        if (($response['ok'] ?? false) !== true) {
            $error = (string) ($response['error'] ?? 'No response from the gateway.');
            $this->SendDebug(__FUNCTION__, $error, 0);
            $this->LogMessage(sprintf('Command "%s" failed: %s', $ident, $error), KL_ERROR);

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
            $this->UpdateFormField('ActionResultLabel', 'caption', $this->localizedText('No legacy serial number available.'));

            return;
        }

        $this->UpdateFormField('SerialNumber', 'value', $legacy);
        $this->UpdateFormField('ActionResultLabel', 'caption', $this->localizedText('Serial number adopted. Save the configuration to apply it.'));
    }

    private function migrationBannerText(): string
    {
        if ($this->serialNumber() !== '') {
            return '';
        }

        $legacy = $this->legacySerialNumber();
        if ($legacy !== '') {
            return sprintf($this->localizedText('Legacy serial number found: %s. Press the adopt button and save.'), $legacy);
        }

        return $this->localizedText('Serial number is missing.');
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
            DeviceTypeRegistry::resolve($this->effectiveDeviceType())->capabilities,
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

    /**
     * Maßgeblich ist die Gerätekennung, die die Cloud meldet: Eine als 0x33 eingerichtete K SAFE+ (0x67)
     * wird sonst zwar ausgelesen, beantwortet Kommandos mit dt=0x33 aber leer. Die Property gilt bis zum
     * ersten Datensatz der eingestellten Seriennummer und wenn sie auf eine andere Gerätefamilie geändert wurde.
     */
    private function effectiveDeviceType(): string
    {
        $cloudDeviceType = $this->cloudDeviceType();
        if ($cloudDeviceType !== '' && VariableCatalog::familyKey($cloudDeviceType) === $this->configuredFamily()) {
            return $cloudDeviceType;
        }

        return $this->configuredDeviceType();
    }

    /**
     * Leer, solange die Cloud zur eingestellten Seriennummer noch keine Kennung gemeldet hat.
     */
    private function cloudDeviceType(): string
    {
        if ($this->ReadAttributeString(self::ATTR_CLOUD_DEVICETYPE_SERIAL) !== $this->serialNumber()) {
            return '';
        }

        return $this->ReadAttributeString(self::ATTR_CLOUD_DEVICETYPE);
    }

    private function configuredFamily(): ?string
    {
        return VariableCatalog::familyKey($this->configuredDeviceType());
    }

    private function saltTankCapacityKg(): int
    {
        return DeviceTypeRegistry::resolve($this->effectiveDeviceType())->saltTankCapacityKg;
    }
}
