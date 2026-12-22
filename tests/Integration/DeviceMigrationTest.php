<?php

declare(strict_types=1);

namespace JuControl\Tests\Integration;

use JuControl\Protocol\DataFlow;
use JuControl\Symcon\VariableCatalog;
use JuControl\Tests\Stubs\FakeCloudGateway;
use JuControl\Tests\Stubs\SymconRuntime;
use JuControlDevice;
use PHPUnit\Framework\TestCase;

final class DeviceMigrationTest extends TestCase
{
    private const DEVICE_ID = 200;
    private const GATEWAY_ID = 100;

    private const LEGACY_IDENTS = [
        'deviceState', 'inputHardness', 'targetHardness', 'saltLevel', 'rangeSaltPercent', 'rangeSaltDays',
        'currentFlow', 'wsMaxPeriodOfUse', 'wsMaxQuantity', 'wsMaxWaterFlow', 'waterStop', 'Regeneration',
        'Hardness_Normal', 'Hardness_Washing', 'Hardness_Heater', 'Hardness_Watering', 'Hardness_Shower',
        'Time_Washing', 'Time_Heater', 'Time_Watering', 'Time_Shower', 'InstallationDate', 'nextServiceDate',
        'totalWater', 'totalRegeneration', 'deviceType', 'deviceSN', 'swVersion', 'hwVersion', 'activeScene',
        'deviceID', 'wsHolidayMode', 'holiday', 'sleepMode', 'wsSleepModeDuration', 'batteryState',
        'batteryRuntime', 'ccuVersion', 'nextService', 'hasEmergencySupply', 'totalService', 'remainingTime',
    ];

    private FakeCloudGateway $gateway;

    protected function setUp(): void
    {
        SymconRuntime::reset(KR_READY);
        $this->gateway = new FakeCloudGateway();
        SymconRuntime::registerInstance(self::GATEWAY_ID, $this->gateway, DataFlow::MODULE_CLOUD_GATEWAY);
    }

    public function testV13InstanceKeepsVariableIdsValuesAndDropsLegacyTimers(): void
    {
        $this->seedLegacyInstance();
        $originalIds = $this->variableIds();

        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;
        $this->gateway->responses[DataFlow::ACTION_GET_DEVICE_STATE] = [
            'ok' => true,
            'state' => $this->deviceState(['targetHardness' => 12, 'waterStop' => true]),
        ];

        $this->device()->ApplyChanges();

        $this->assertSame($originalIds, $this->variableIds(), 'Variable IDs must survive the upgrade');
        $this->assertSame('preserved-runtime', SymconRuntime::$variables[self::DEVICE_ID]['batteryRuntime']['value']);
        $this->assertSame(12, SymconRuntime::$variables[self::DEVICE_ID]['targetHardness']['value']);
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['value']);

        $this->assertFalse(IPS_EventExists(60001));
        $this->assertFalse(IPS_EventExists(60002));
        $this->assertSame(102, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
    }

    public function testUpgradeRegistersReceiveFilterForSerialNumberAndGatewayStatus(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;

        $this->device()->ApplyChanges();

        $filter = SymconRuntime::$receiveDataFilters[self::DEVICE_ID] ?? '';
        $this->assertStringContainsString('"SerialNumber":"00000001"', $filter);
        $this->assertStringContainsString('"Action":"GatewayStatus"', $filter);
    }

    public function testLegacyActionsAreEnabledOnlyWhereTheDeviceSupportsThem(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;

        $this->device()->ApplyChanges();

        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['action']);
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Normal']['action']);
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['activeScene']['action']);
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['saltLevel']['action']);
        $this->assertFalse(SymconRuntime::$variables[self::DEVICE_ID]['deviceSN']['action']);
    }

    /**
     * Frühere 2.0-Stände hatten zum Setzen des Salzvorrats eine eigene Variable.
     */
    public function testSaltStockVariableOfEarlierVersionsIsRemoved(): void
    {
        $this->seedLegacyInstance();
        $this->seedVariable('setSaltStock', 70010, 'Salzvorrat setzen');
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;

        $this->device()->ApplyChanges();

        $this->assertArrayNotHasKey('setSaltStock', SymconRuntime::$variables[self::DEVICE_ID]);
    }

    public function testSaltStockVariableOfEarlierVersionsWithChildObjectsIsHidden(): void
    {
        $this->seedLegacyInstance();
        $this->seedVariable('setSaltStock', 70010, 'Salzvorrat setzen');
        SymconRuntime::$variables[self::DEVICE_ID]['setSaltStock']['action'] = true;
        SymconRuntime::$objectChildren[70010] = [70011];
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;

        $this->device()->ApplyChanges();
        $this->device()->ApplyChanges();

        $this->assertSame(70010, SymconRuntime::$variables[self::DEVICE_ID]['setSaltStock']['id']);
        $this->assertFalse(SymconRuntime::$variables[self::DEVICE_ID]['setSaltStock']['action']);
        $this->assertTrue(SymconRuntime::$hiddenObjects[70010] ?? false);
    }

    public function testHidingWaterSceneVariablesRemovesOnlyThoseVariables(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;
        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowWaterSceneConfig', false);

        $this->device()->ApplyChanges();

        $this->assertArrayNotHasKey('Hardness_Normal', SymconRuntime::$variables[self::DEVICE_ID]);
        $this->assertArrayNotHasKey('activeScene', SymconRuntime::$variables[self::DEVICE_ID]);
        $this->assertArrayHasKey('targetHardness', SymconRuntime::$variables[self::DEVICE_ID]);

        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowWaterSceneConfig', true);
        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowDiagnosticVariables', true);
        $this->device()->ApplyChanges();

        $this->assertArrayHasKey('Hardness_Normal', SymconRuntime::$variables[self::DEVICE_ID]);
        $this->assertArrayHasKey('softWaterTotal', SymconRuntime::$variables[self::DEVICE_ID]);
    }

    public function testVariablesHiddenByTheUserStayHidden(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;
        $deviceId = SymconRuntime::$variables[self::DEVICE_ID]['deviceID']['id'];
        $hardnessId = SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Normal']['id'];
        SymconRuntime::$hiddenObjects[$deviceId] = true;
        SymconRuntime::$hiddenObjects[$hardnessId] = true;
        SymconRuntime::$objectChildren[$hardnessId] = [70001];

        $this->device()->ApplyChanges();
        $this->assertTrue(SymconRuntime::$hiddenObjects[$deviceId]);
        $this->assertTrue(SymconRuntime::$hiddenObjects[$hardnessId]);

        // Auch nach dem Aus- und Einschalten der Gruppe bleibt die Wahl des Anwenders erhalten
        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowWaterSceneConfig', false);
        $this->device()->ApplyChanges();
        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowWaterSceneConfig', true);
        $this->device()->ApplyChanges();
        $this->assertTrue(SymconRuntime::$hiddenObjects[$hardnessId]);
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Normal']['action']);
    }

    /**
     * Frühere 2.0-Stände blendeten Variablen abgeschalteter Gruppen aus, ohne es sich zu merken.
     */
    public function testVariablesHiddenByAnEarlierVersionBecomeVisibleAgain(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;
        $ids = [
            SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Normal']['id'],
            SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Shower']['id'],
        ];
        foreach ($ids as $id) {
            SymconRuntime::$objectChildren[$id] = [70001];
            SymconRuntime::$hiddenObjects[$id] = true;
        }
        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowWaterSceneConfig', false);
        $this->device()->ApplyChanges();

        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowWaterSceneConfig', true);
        $this->device()->ApplyChanges();

        foreach ($ids as $id) {
            $this->assertFalse(SymconRuntime::$hiddenObjects[$id]);
        }
    }

    public function testHidingVariablesWithChildObjectsHidesInsteadOfDeletingWithoutWarning(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;
        $hardnessId = SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Normal']['id'];
        SymconRuntime::$objectChildren[$hardnessId] = [70001];

        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowWaterSceneConfig', false);

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $this->device()->ApplyChanges();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertArrayHasKey('Hardness_Normal', SymconRuntime::$variables[self::DEVICE_ID]);
        $this->assertSame($hardnessId, SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Normal']['id']);
        $this->assertTrue(SymconRuntime::$hiddenObjects[$hardnessId] ?? false);
        $this->assertFalse(SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Normal']['action']);
        $this->assertArrayNotHasKey('activeScene', SymconRuntime::$variables[self::DEVICE_ID]);

        SymconRuntime::setProperty(self::DEVICE_ID, 'ShowWaterSceneConfig', true);
        $this->device()->ApplyChanges();

        $this->assertFalse(SymconRuntime::$hiddenObjects[$hardnessId] ?? true);
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['Hardness_Normal']['action']);
    }

    public function testMissingSerialNumberSetsStatus205AndOffersLegacySerialAdoption(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', '');
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;

        $device = $this->device();
        $device->ApplyChanges();

        $this->assertSame(205, SymconRuntime::$instanceStatus[self::DEVICE_ID]);

        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $banner = array_values(array_filter($form['elements'], static fn (array $element): bool => ($element['name'] ?? '') === 'MigrationBanner'));
        $this->assertStringContainsString('00000001', $banner[0]['caption']);

        $device->RequestAction('AdoptSerialNumber', true);
        $this->assertContains(
            ['field' => 'SerialNumber', 'parameter' => 'value', 'value' => '00000001'],
            SymconRuntime::$formFieldUpdates[self::DEVICE_ID],
        );
    }

    public function testWithoutGatewayTheDeviceKeeps206AndStillMaintainsVariables(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::$instanceParents[self::DEVICE_ID] = 0;

        $this->device()->ApplyChanges();

        $this->assertSame(206, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
        $this->assertArrayHasKey('waterStop', SymconRuntime::$variables[self::DEVICE_ID]);
        $this->assertSame([], $this->gateway->requests);
    }

    public function testFormWithoutLegacyDataShowsSerialMissingBanner(): void
    {
        $device = new JuControlDevice(self::DEVICE_ID);
        SymconRuntime::registerInstance(self::DEVICE_ID, $device, DataFlow::MODULE_DEVICE, 0);
        $device->Create();
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', '');

        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $banner = array_values(array_filter($form['elements'], static fn (array $element): bool => ($element['name'] ?? '') === 'MigrationBanner'));

        $this->assertSame('Serial number is missing.', $banner[0]['caption']);
    }

    public function testMigratedV13ISoftSafeInstanceCreatesMicroLeakVariablesAndHandlesActionsWithoutWarnings(): void
    {
        $this->seedLegacyInstance();
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;

        $device = $this->device();
        $device->ApplyChanges();

        $vars = SymconRuntime::$variables[self::DEVICE_ID];
        $this->assertArrayHasKey('microLeakAuto', $vars);
        $this->assertArrayHasKey('microLeakAction', $vars);
        $this->assertArrayHasKey('microLeakDetected', $vars);
        $this->assertArrayHasKey('startMicroLeakTest', $vars);
        $this->assertTrue($vars['microLeakAuto']['action']);
        $this->assertTrue($vars['microLeakAction']['action']);
        $this->assertFalse($vars['microLeakDetected']['action']);
        $this->assertTrue($vars['startMicroLeakTest']['action']);

        $this->gateway->responses[DataFlow::ACTION_EXECUTE_COMMAND] = [
            'ok' => true,
            'updatedState' => [],
        ];

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $device->RequestAction('waterStop', true);
            $device->RequestAction('microLeakAuto', true);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $commands = $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND);
        $this->assertCount(2, $commands);
        $this->assertSame('set_water_stop', $commands[0]['Command']);
        $this->assertSame('set_micro_leak_config', $commands[1]['Command']);
        $this->assertSame(['auto' => true, 'closeOnLeak' => false], $commands[1]['Value']);
    }

    public function testSavingNeverRenamesVariablesAndTheButtonPreservesCustomNames(): void
    {
        $de = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/JuControlDevice/locale.json'), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];
        $device = new class (self::DEVICE_ID, $de) extends JuControlDevice {
            /** @param array<string, string> $de */
            public function __construct(int $instanceId, private readonly array $de)
            {
                parent::__construct($instanceId);
            }

            protected function Translate(string $Text): string
            {
                return $this->de[$Text] ?? $Text;
            }
        };

        SymconRuntime::registerInstance(self::DEVICE_ID, $device, DataFlow::MODULE_DEVICE, self::GATEWAY_ID);
        $device->Create();
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', '0x33');
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', '00000001');

        // Simuliert eine Instanz von einem früheren testing-v2-Stand mit gemischten Namen + eigenem Nutzernamen
        SymconRuntime::$variables[self::DEVICE_ID]['waterStop'] = [
            'id' => 61001, 'name' => 'Wasserstopp', 'type' => 0, 'presentation' => [], 'position' => 10, 'value' => false, 'action' => true,
        ];
        SymconRuntime::$variables[self::DEVICE_ID]['waterToday'] = [
            'id' => 61002, 'name' => 'Water today', 'type' => 1, 'presentation' => [], 'position' => 45, 'value' => 120, 'action' => false,
        ];
        SymconRuntime::$variables[self::DEVICE_ID]['targetHardness'] = [
            'id' => 61003, 'name' => 'Meine Wunschhärte Keller', 'type' => 1, 'presentation' => [], 'position' => 2, 'value' => 6, 'action' => false,
        ];

        // Der Name gehört dem Anwender: Speichern benennt nichts um, auch keine bekannten Standardnamen
        $device->ApplyChanges();
        $this->assertSame('Wasserstopp', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);
        $this->assertSame('Water today', SymconRuntime::$variables[self::DEVICE_ID]['waterToday']['name']);
        $this->assertSame('Meine Wunschhärte Keller', SymconRuntime::$variables[self::DEVICE_ID]['targetHardness']['name']);

        // Manueller Reset ohne Überschreiben eigener Namen
        $updated = $device->ResetVariableNames(false);
        $this->assertSame(2, $updated);
        $this->assertSame('Wasserstop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);
        $this->assertSame('Wasserverbrauch heute', SymconRuntime::$variables[self::DEVICE_ID]['waterToday']['name']);
        $this->assertSame('Meine Wunschhärte Keller', SymconRuntime::$variables[self::DEVICE_ID]['targetHardness']['name']);

        // Manueller Reset mit Option "eigene Namen überschreiben" über Formular-Aktion
        $device->RequestAction('ResetVariableNames', true);
        $this->assertSame('Ziel-Wasserhärte', SymconRuntime::$variables[self::DEVICE_ID]['targetHardness']['name']);
        $this->assertContains(
            ['field' => 'ActionResultLabel', 'parameter' => 'caption', 'value' => '1 Variablennamen aktualisiert.'],
            SymconRuntime::$formFieldUpdates[self::DEVICE_ID],
        );
    }

    public function testNewVariablesAreCreatedWithGermanNamesWhenSymconRunsInGerman(): void
    {
        $de = $this->germanTranslations();
        $device = $this->createGermanDevice($de);
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;

        $device->ApplyChanges();

        $variables = SymconRuntime::$variables[self::DEVICE_ID];
        $this->assertNotEmpty($variables);
        foreach ($variables as $ident => $variable) {
            $definition = VariableCatalog::byIdent((string) $ident);
            $this->assertNotNull($definition, 'Unexpected variable ' . $ident);
            $this->assertSame($de[$definition->name], $variable['name'], 'Variable ' . $ident . ' must be created with the German name');
        }

        $this->assertSame('Wasserstop', $variables['waterStop']['name']);
        $this->assertSame('Ziel-Wasserhärte', $variables['targetHardness']['name']);
        $this->assertSame('Rohwasserhärte', $variables['inputHardness']['name']);
        $this->assertSame('Salzvorrat', $variables['saltLevel']['name']);
    }

    public function testResetRenamesEnglishDefaultNamesAndKeepsCustomNames(): void
    {
        $de = $this->germanTranslations();
        $device = $this->createGermanDevice($de);
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;

        $this->seedVariable('waterStop', 61001, 'Water stop');
        $this->seedVariable('inputHardness', 61002, 'Input water hardness');
        $this->seedVariable('Hardness_Shower', 61003, "Water scene hardness 'Shower'");
        $this->seedVariable('waterToday', 61004, 'waterToday');
        $this->seedVariable('targetHardness', 61005, 'Meine Wunschhärte Keller');

        $device->ApplyChanges();
        $this->assertSame('Water stop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);
        $this->assertSame(4, $device->ResetVariableNames(false));

        $variables = SymconRuntime::$variables[self::DEVICE_ID];
        $this->assertSame('Wasserstop', $variables['waterStop']['name']);
        $this->assertSame('Rohwasserhärte', $variables['inputHardness']['name']);
        $this->assertSame("Wasserszenenhärte 'Duschen'", $variables['Hardness_Shower']['name']);
        $this->assertSame('Wasserverbrauch heute', $variables['waterToday']['name']);
        $this->assertSame('Meine Wunschhärte Keller', $variables['targetHardness']['name']);
    }

    public function testLanguageChangeRenamesVariablesOnlyOnRequest(): void
    {
        $de = $this->germanTranslations();
        $device = $this->createGermanDevice($de);
        SymconRuntime::$instanceParents[self::DEVICE_ID] = self::GATEWAY_ID;
        $this->seedVariable('waterStop', 61001, 'Water stop');

        $device->translationActive = false;
        $device->ApplyChanges();

        $this->assertSame('Water stop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);

        $device->translationActive = true;
        $device->ApplyChanges();
        $this->assertSame('Water stop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);

        $device->RequestAction('ResetVariableNames', false);
        $this->assertSame('Wasserstop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);
    }

    public function testGermanSettingRenamesEnglishNamesEvenWhenServerOsLanguageIsEnglish(): void
    {
        // Realtest-Fall: Konsole deutsch, Server-OS en_US -> Translate() liefert Englisch
        SymconRuntime::$systemLanguage = 'en_US';
        $device = $this->createPlainDevice();
        SymconRuntime::setProperty(self::DEVICE_ID, 'VariableNameLanguage', 'de');
        $this->seedVariable('waterStop', 61001, 'Water stop');
        $this->seedVariable('targetHardness', 61002, 'Meine Wunschhärte Keller');

        $device->ApplyChanges();
        $device->ResetVariableNames(false);

        $variables = SymconRuntime::$variables[self::DEVICE_ID];
        $this->assertSame('Wasserstop', $variables['waterStop']['name']);
        $this->assertSame('Meine Wunschhärte Keller', $variables['targetHardness']['name']);
        $this->assertSame('Rohwasserhärte', $variables['inputHardness']['name']);
        $this->assertSame('Salzvorrat', $variables['saltLevel']['name']);

        $log = $this->logText();
        $this->assertStringContainsString('systemLanguage=en_US setting=de effectiveLanguage=de', $log);
        $this->assertStringContainsString("'Water stop' => 'Water stop' (locale.json de: 'Wasserstop', used: 'Wasserstop')", $log);
        $this->assertStringContainsString("waterStop 'Water stop' -> 'Wasserstop'", $log);
        $this->assertStringContainsString("targetHardness='Meine Wunschhärte Keller'", $log);
    }

    public function testAutomaticLanguageUsesGermanForGermanSystemLanguageEvenIfTranslateDoesNotTranslate(): void
    {
        SymconRuntime::$systemLanguage = 'de_DE';
        $device = $this->createPlainDevice();

        $device->ApplyChanges();

        $this->assertSame('Wasserstop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);
        $this->assertSame('Ziel-Wasserhärte', SymconRuntime::$variables[self::DEVICE_ID]['targetHardness']['name']);
    }

    public function testAutomaticLanguageWithEnglishServerOsKeepsEnglishAndExplainsItInTheDebugOutput(): void
    {
        SymconRuntime::$systemLanguage = 'en_US';
        $device = $this->createPlainDevice();

        $device->ApplyChanges();

        $this->assertSame('Water stop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);
        $this->assertSame(0, $device->ResetVariableNames(false));
        $this->assertStringContainsString('Effective language is English', $this->logText());
        $this->assertSame([], SymconRuntime::$logMessages, 'IPS_LogMessage() must not be used');
        $this->assertSame([], SymconRuntime::$moduleLog);
    }

    public function testResetButtonWritesDiagnosticsToDebugAndRenamesInTheConfiguredLanguage(): void
    {
        SymconRuntime::$systemLanguage = 'en_US';
        $device = $this->createPlainDevice();
        $device->ApplyChanges();
        $this->assertSame('Water stop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);

        SymconRuntime::setProperty(self::DEVICE_ID, 'VariableNameLanguage', 'de');
        SymconRuntime::$debugLog = [];
        $device->RequestAction('ResetVariableNames', false);

        $this->assertSame('Wasserstop', SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['name']);
        $log = $this->logText();
        $this->assertStringContainsString('RequestAction ResetVariableNames received (overwriteCustom=no)', $log);
        $this->assertStringContainsString('ResetVariableNames trigger=button', $log);
        $this->assertMatchesRegularExpression('/Result family=safe definitions=\d+ found=\d+ renamed=[1-9]\d* /', $log);

        $label = end(SymconRuntime::$formFieldUpdates[self::DEVICE_ID]);
        $this->assertIsArray($label);
        $this->assertSame('ActionResultLabel', $label['field']);
        $this->assertMatchesRegularExpression('/^\d+ Variablennamen aktualisiert\.$/', (string) $label['value']);
    }

    private function createPlainDevice(): JuControlDevice
    {
        $device = new JuControlDevice(self::DEVICE_ID);
        SymconRuntime::registerInstance(self::DEVICE_ID, $device, DataFlow::MODULE_DEVICE, self::GATEWAY_ID);
        $device->Create();
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', '0x33');
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', '00000001');

        return $device;
    }

    private function logText(): string
    {
        return implode("\n", array_column(SymconRuntime::$debugLog, 'data'));
    }

    /**
     * @return array<string, string>
     */
    private function germanTranslations(): array
    {
        /** @var array<string, string> $de */
        $de = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/JuControlDevice/locale.json'), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];

        return $de;
    }

    /**
     * @param array<string, string> $de
     */
    private function createGermanDevice(array $de): JuControlDevice
    {
        $device = new class (self::DEVICE_ID, $de) extends JuControlDevice {
            public bool $translationActive = true;

            /** @param array<string, string> $de */
            public function __construct(int $instanceId, private readonly array $de)
            {
                parent::__construct($instanceId);
            }

            protected function Translate(string $Text): string
            {
                return $this->translationActive ? ($this->de[$Text] ?? $Text) : $Text;
            }
        };

        SymconRuntime::registerInstance(self::DEVICE_ID, $device, DataFlow::MODULE_DEVICE, self::GATEWAY_ID);
        $device->Create();
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', '0x33');
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', '00000001');

        return $device;
    }

    private function seedVariable(string $ident, int $id, string $name): void
    {
        SymconRuntime::$variables[self::DEVICE_ID][$ident] = [
            'id' => $id, 'name' => $name, 'type' => 0, 'presentation' => [], 'position' => 0, 'value' => false, 'action' => false,
        ];
    }

    private function device(): JuControlDevice
    {
        return SymconRuntime::$instances[self::DEVICE_ID] instanceof JuControlDevice
            ? SymconRuntime::$instances[self::DEVICE_ID]
            : $this->fail('Device instance not registered');
    }

    /**
     * Simuliert eine v1.3-Instanz: Properties, Variablen mit IDs und Werten sowie RefreshTimer/SleepTimer.
     */
    private function seedLegacyInstance(): void
    {
        $device = new JuControlDevice(self::DEVICE_ID);
        SymconRuntime::registerInstance(self::DEVICE_ID, $device, DataFlow::MODULE_DEVICE, 0);
        $device->Create();

        SymconRuntime::setProperty(self::DEVICE_ID, 'Username', 'legacy-user');
        SymconRuntime::setProperty(self::DEVICE_ID, 'Password', 'legacy-secret');
        SymconRuntime::setProperty(self::DEVICE_ID, 'RefreshRate', 60);
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', '0x33');
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', '00000001');

        foreach (self::LEGACY_IDENTS as $position => $ident) {
            SymconRuntime::$variables[self::DEVICE_ID][$ident] = [
                'id' => 50000 + $position,
                'name' => $ident,
                'type' => 0,
                'presentation' => [],
                'position' => $position,
                'value' => match ($ident) {
                    'batteryRuntime' => 'preserved-runtime',
                    'deviceSN' => '00000001',
                    default => 0,
                },
                'action' => false,
            ];
        }

        SymconRuntime::$orphanedEvents[self::DEVICE_ID]['RefreshTimer'] = 60001;
        SymconRuntime::$orphanedEvents[self::DEVICE_ID]['SleepTimer'] = 60002;
    }

    /**
     * @return array<string, int>
     */
    private function variableIds(): array
    {
        $ids = [];
        foreach (self::LEGACY_IDENTS as $ident) {
            $ids[$ident] = SymconRuntime::$variables[self::DEVICE_ID][$ident]['id'];
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function deviceState(array $values): array
    {
        return [
            'SerialNumber' => '00000001',
            'DeviceType' => '0x33',
            'Online' => true,
            'Capabilities' => [],
            'State' => $values,
        ];
    }
}
