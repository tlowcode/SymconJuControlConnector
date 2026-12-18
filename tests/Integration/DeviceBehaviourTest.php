<?php

declare(strict_types=1);

namespace JuControl\Tests\Integration;

use JuControl\Protocol\DataFlow;
use JuControl\Tests\Stubs\FakeCloudGateway;
use JuControl\Tests\Stubs\SymconRuntime;
use JuControlDevice;
use PHPUnit\Framework\TestCase;

final class DeviceBehaviourTest extends TestCase
{
    private const DEVICE_ID = 300;
    private const GATEWAY_ID = 100;
    private const SERIAL = '00000001';

    private FakeCloudGateway $gateway;
    private JuControlDevice $device;

    protected function setUp(): void
    {
        SymconRuntime::reset(KR_READY);
        $this->gateway = new FakeCloudGateway();
        SymconRuntime::registerInstance(self::GATEWAY_ID, $this->gateway, DataFlow::MODULE_CLOUD_GATEWAY);

        $this->device = new JuControlDevice(self::DEVICE_ID);
        SymconRuntime::registerInstance(self::DEVICE_ID, $this->device, DataFlow::MODULE_DEVICE, self::GATEWAY_ID);
        $this->device->Create();
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', self::SERIAL);
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', '0x33');
    }

    public function testApplyChangesWithoutCompleteConfigurationSets205(): void
    {
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', '');

        $this->device->ApplyChanges();

        $this->assertSame(205, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
    }

    public function testUnsupportedDeviceTypeSets202(): void
    {
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', '0x58');

        $this->device->ApplyChanges();

        $this->assertSame(202, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
    }

    public function testStateUpdateFromSafePlusDeviceIsAcceptedByZeroThirtyThreeInstance(): void
    {
        $this->device->ApplyChanges();

        $this->routeState('0x57', ['targetHardness' => 15, 'deviceState' => 'Normal']);

        $this->assertSame(102, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
        $this->assertSame(15, SymconRuntime::$variables[self::DEVICE_ID]['targetHardness']['value']);
        $this->assertSame('Normal', SymconRuntime::$variables[self::DEVICE_ID]['deviceState']['value']);
    }

    public function testStateUpdateOfWrongFamilySets202AndDoesNotWriteValues(): void
    {
        $this->device->ApplyChanges();

        $this->routeState('i-soft plus', ['targetHardness' => 20]);

        $this->assertSame(202, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
        $this->assertSame(0, SymconRuntime::$variables[self::DEVICE_ID]['targetHardness']['value']);
    }

    public function testStateUpdateForAnotherSerialNumberIsIgnored(): void
    {
        $this->device->ApplyChanges();

        $this->device->ReceiveData(DataFlow::encodeToChildren(DataFlow::ACTION_STATE_UPDATE, [
            'SerialNumber' => '00000099',
            'DeviceType' => '0x33',
            'Online' => true,
            'Capabilities' => [],
            'State' => ['targetHardness' => 30],
        ]));

        $this->assertSame(0, SymconRuntime::$variables[self::DEVICE_ID]['targetHardness']['value']);
    }

    public function testSafeOnlyVariablesAreNotCreatedForPlusFamily(): void
    {
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', 'i-soft plus');

        $this->device->ApplyChanges();

        $this->assertArrayHasKey('waterStop', SymconRuntime::$variables[self::DEVICE_ID]);
        $this->assertArrayNotHasKey('holiday', SymconRuntime::$variables[self::DEVICE_ID]);
        $this->assertArrayNotHasKey('batteryState', SymconRuntime::$variables[self::DEVICE_ID]);
    }

    public function testDeviceStatusMapsOfflineAndNotFound(): void
    {
        $this->device->ApplyChanges();

        $this->device->ReceiveData(DataFlow::encodeToChildren(DataFlow::ACTION_DEVICE_STATUS, [
            'SerialNumber' => self::SERIAL,
            'Status' => 'offline',
        ]));
        $this->assertSame(203, SymconRuntime::$instanceStatus[self::DEVICE_ID]);

        $this->device->ReceiveData(DataFlow::encodeToChildren(DataFlow::ACTION_DEVICE_STATUS, [
            'SerialNumber' => self::SERIAL,
            'Status' => 'not_found',
        ]));
        $this->assertSame(204, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
    }

    public function testGatewayOutageSets207AndRecoveryRestoresActive(): void
    {
        $this->device->ApplyChanges();

        $this->device->ReceiveData(DataFlow::encodeToChildren(DataFlow::ACTION_GATEWAY_STATUS, ['Online' => false, 'StatusCode' => 201]));
        $this->assertSame(207, SymconRuntime::$instanceStatus[self::DEVICE_ID]);

        $this->device->ReceiveData(DataFlow::encodeToChildren(DataFlow::ACTION_GATEWAY_STATUS, ['Online' => true, 'StatusCode' => 102]));
        $this->assertSame(102, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
    }

    public function testWaterStopSendsExecuteCommandAndUpdatesOnOk(): void
    {
        $this->device->ApplyChanges();
        $this->gateway->responses[DataFlow::ACTION_EXECUTE_COMMAND] = [
            'ok' => true,
            'updatedState' => ['waterStop' => true],
        ];

        $this->device->RequestAction('waterStop', true);

        $commands = $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND);
        $this->assertCount(1, $commands);
        $this->assertSame(self::SERIAL, $commands[0]['SerialNumber']);
        $this->assertSame('0x33', $commands[0]['DeviceType']);
        $this->assertSame('set_water_stop', $commands[0]['Command']);
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['value']);
    }

    public function testFailedCommandKeepsVariableUnchanged(): void
    {
        $this->device->ApplyChanges();
        $this->gateway->responses[DataFlow::ACTION_EXECUTE_COMMAND] = ['ok' => false, 'error' => 'Device busy'];

        $this->device->RequestAction('waterStop', true);

        $this->assertFalse(SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['value']);
    }

    public function testInvalidValueSendsNoCommand(): void
    {
        $this->device->ApplyChanges();

        $this->device->RequestAction('wsMaxWaterFlow', 6000);

        $this->assertSame([], $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND));
    }

    public function testRegenerationFalseSendsNothingAndDoesNotFail(): void
    {
        $this->device->ApplyChanges();

        $this->device->RequestAction('Regeneration', false);

        $this->assertSame([], $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND));
    }

    public function testHolidayStartWithoutConfiguredModeIsRejectedLocally(): void
    {
        $this->device->ApplyChanges();
        SymconRuntime::$variables[self::DEVICE_ID]['wsHolidayMode']['value'] = 0;

        $this->device->RequestAction('holiday', true);

        $this->assertSame([], $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND));
    }

    public function testHolidayStartSendsConfiguredModeAsContext(): void
    {
        $this->device->ApplyChanges();
        SymconRuntime::$variables[self::DEVICE_ID]['wsHolidayMode']['value'] = 2;
        $this->gateway->responses[DataFlow::ACTION_EXECUTE_COMMAND] = ['ok' => true, 'updatedState' => ['holiday' => true]];

        $this->device->RequestAction('holiday', true);

        $commands = $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND);
        $this->assertSame('set_holiday_active', $commands[0]['Command']);
        $this->assertSame(['holidayMode' => 2], $commands[0]['Context']);
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['holiday']['value']);
    }

    public function testBatteryTestTriggerResetsToFalseAfterSuccess(): void
    {
        $this->device->ApplyChanges();
        $this->routeState('0x33', [], ['emergency_supply']);
        $this->gateway->responses[DataFlow::ACTION_EXECUTE_COMMAND] = ['ok' => true, 'updatedState' => []];

        $this->device->RequestAction('startBatteryTest', true);

        $commands = $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND);
        $this->assertSame('start_battery_test', $commands[0]['Command']);
        $this->assertFalse(SymconRuntime::$variables[self::DEVICE_ID]['startBatteryTest']['value']);
    }

    public function testRefreshAndTestConnectionDelegateToGateway(): void
    {
        $this->device->ApplyChanges();
        $this->gateway->responses[DataFlow::ACTION_REQUEST_REFRESH] = ['ok' => true];
        $this->gateway->responses[DataFlow::ACTION_TEST_CONNECTION] = ['ok' => false];

        $this->assertTrue($this->device->RefreshData());
        $this->assertFalse($this->device->TestConnection());
    }

    public function testRequestActionOnDeviceWithoutMicroLeakVariablesEmitsNoWarning(): void
    {
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', 'i-soft plus');
        $this->device->ApplyChanges();

        $this->assertArrayNotHasKey('microLeakAuto', SymconRuntime::$variables[self::DEVICE_ID]);
        $this->assertArrayNotHasKey('microLeakAction', SymconRuntime::$variables[self::DEVICE_ID]);

        $this->gateway->responses[DataFlow::ACTION_EXECUTE_COMMAND] = [
            'ok' => true,
            'updatedState' => ['waterStop' => true],
        ];

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $this->device->RequestAction('waterStop', true);
            $this->device->RequestAction('Hardness_Normal', 8);
            $this->routeState('i-soft plus', ['targetHardness' => 8, 'microLeakAuto' => true]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertCount(2, $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND));
        $this->assertTrue(SymconRuntime::$variables[self::DEVICE_ID]['waterStop']['value']);
    }

    public function testRequestActionRemainsWarningFreeWhenOptionalContextIdentIsMissing(): void
    {
        $this->device->ApplyChanges();
        unset(SymconRuntime::$variables[self::DEVICE_ID]['microLeakAction']);

        $this->gateway->responses[DataFlow::ACTION_EXECUTE_COMMAND] = [
            'ok' => true,
            'updatedState' => ['microLeakAuto' => true],
        ];

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $this->device->RequestAction('microLeakAuto', true);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $commands = $this->gateway->requestsFor(DataFlow::ACTION_EXECUTE_COMMAND);
        $this->assertCount(1, $commands);
        $this->assertSame('set_micro_leak_config', $commands[0]['Command']);
        $this->assertSame(['auto' => true, 'closeOnLeak' => false], $commands[0]['Value']);
    }

    /**
     * @param array<string, mixed> $state
     * @param list<string> $capabilities
     */
    private function routeState(string $deviceType, array $state, array $capabilities = []): void
    {
        SymconRuntime::routeDataToChildren(self::GATEWAY_ID, DataFlow::encodeToChildren(DataFlow::ACTION_STATE_UPDATE, [
            'SerialNumber' => self::SERIAL,
            'DeviceType' => $deviceType,
            'Online' => true,
            'Capabilities' => $capabilities,
            'State' => $state,
        ]));
    }
}
