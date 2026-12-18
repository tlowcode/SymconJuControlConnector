<?php

declare(strict_types=1);

namespace JuControl\Tests\Integration;

use JuControl\Protocol\DataFlow;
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
        $this->assertFalse(SymconRuntime::$variables[self::DEVICE_ID]['deviceSN']['action']);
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
