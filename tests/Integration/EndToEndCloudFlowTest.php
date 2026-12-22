<?php

declare(strict_types=1);

namespace JuControl\Tests\Integration;

use JuControl\Protocol\DataFlow;
use JuControl\Tests\Stubs\SymconRuntime;
use JuControl\Tests\Stubs\TestableCloudGateway;
use JuControl\Tests\Unit\Client\Cloud\FakeClock;
use JuControl\Tests\Unit\Client\Cloud\FakeHttpClient;
use JuControlConfigurator;
use JuControlDevice;
use PHPUnit\Framework\TestCase;

final class EndToEndCloudFlowTest extends TestCase
{
    private const GATEWAY_ID = 100;
    private const SAFE_DEVICE_ID = 200;
    private const PLUS_DEVICE_ID = 201;
    private const CONFIGURATOR_ID = 400;

    protected function setUp(): void
    {
        SymconRuntime::reset(KR_READY);
    }

    public function testCloudGatewayConfiguratorAndTwoDevicesWithFilterIsolation(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');
        $plusFixture = $this->loadJsonFixture('isoft_plus_combined_data.json');

        // Build a combined get_device_data response containing both an i-soft SAFE+ (0x33)
        // and an i-soft plus device, so the gateway polls both transports in one cycle.
        $safeFixture['token'] = 'knm-tok';
        $safeFixture['data'][] = [
            'serialnumber' => '00000001',
            'status' => 'online',
            'waterscene' => 'normal',
            'data' => [['dt' => 'i-soft plus']],
        ];

        $http = new FakeHttpClient();
        // 1. Poll(): KNM login + get device data
        $http->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $http->enqueueJson($safeFixture);
        // 2. Poll(): lazy OptiSoft login + disconnect + connect + combined data + service date fallback + get_optisoft_waterscene
        $http->enqueueJson(['status' => 'ok', 'token' => 'judo-tok']);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson($plusFixture);
        $http->enqueueJson(['status' => 'ok', 'data' => '0']);
        $http->enqueueJson(['status' => 'ok', 'data' => ['waterscene' => 'shower']]);
        // 3. ExecuteCommand from SAFE+ device (waterStop = true) + i-soft plus device (Hardness_Shower = 4)
        $http->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $http->enqueueJson(['status' => 'ok']);

        $gateway = new TestableCloudGateway(self::GATEWAY_ID);
        SymconRuntime::registerInstance(self::GATEWAY_ID, $gateway, DataFlow::MODULE_CLOUD_GATEWAY);
        $gateway->Create();
        $gateway->injectTestDependencies($http, new FakeClock(1766060400));
        SymconRuntime::setProperty(self::GATEWAY_ID, 'Username', 'alice');
        SymconRuntime::setProperty(self::GATEWAY_ID, 'Password', 'secret');
        SymconRuntime::setProperty(self::GATEWAY_ID, 'RefreshInterval', 60);
        SymconRuntime::setProperty(self::GATEWAY_ID, 'EnableOptiSoftRelay', true);
        $gateway->ApplyChanges();

        $safeDevice = new JuControlDevice(self::SAFE_DEVICE_ID);
        SymconRuntime::registerInstance(self::SAFE_DEVICE_ID, $safeDevice, DataFlow::MODULE_DEVICE, self::GATEWAY_ID);
        $safeDevice->Create();
        SymconRuntime::setProperty(self::SAFE_DEVICE_ID, 'SerialNumber', '00000000');
        SymconRuntime::setProperty(self::SAFE_DEVICE_ID, 'DeviceType', '0x33');
        $safeDevice->ApplyChanges();

        $plusDevice = new JuControlDevice(self::PLUS_DEVICE_ID);
        SymconRuntime::registerInstance(self::PLUS_DEVICE_ID, $plusDevice, DataFlow::MODULE_DEVICE, self::GATEWAY_ID);
        $plusDevice->Create();
        SymconRuntime::setProperty(self::PLUS_DEVICE_ID, 'SerialNumber', '00000001');
        SymconRuntime::setProperty(self::PLUS_DEVICE_ID, 'DeviceType', 'i-soft plus');
        $plusDevice->ApplyChanges();

        $configurator = new JuControlConfigurator(self::CONFIGURATOR_ID);
        SymconRuntime::registerInstance(self::CONFIGURATOR_ID, $configurator, DataFlow::MODULE_CONFIGURATOR, self::GATEWAY_ID);
        $configurator->Create();

        // Trigger cloud poll -> routes StateUpdates via SymconRuntime filter to matching devices only
        $this->assertTrue($gateway->Poll());

        // SAFE+ device received its own values (fixture targetHardness = 6, serial = 00000000)
        $this->assertSame(IS_ACTIVE, SymconRuntime::$instanceStatus[self::SAFE_DEVICE_ID]);
        $this->assertSame(6, SymconRuntime::$variables[self::SAFE_DEVICE_ID]['targetHardness']['value']);
        $this->assertSame('00000000', SymconRuntime::$variables[self::SAFE_DEVICE_ID]['deviceSN']['value']);

        // i-soft plus device received its own values (fixture totalWater = 125430, waterStop = false)
        // and was NOT overwritten by SAFE+ updates (filter isolation)
        $this->assertSame(IS_ACTIVE, SymconRuntime::$instanceStatus[self::PLUS_DEVICE_ID]);
        $this->assertSame(125430, SymconRuntime::$variables[self::PLUS_DEVICE_ID]['totalWater']['value']);
        $this->assertFalse(SymconRuntime::$variables[self::PLUS_DEVICE_ID]['waterStop']['value']);
        $this->assertArrayNotHasKey('holiday', SymconRuntime::$variables[self::PLUS_DEVICE_ID]);

        // Configurator lists both devices from gateway cache and matches both existing instances
        $form = json_decode($configurator->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ($form['actions'] as $action) {
            if (($action['name'] ?? '') === 'DevicesConfigurator') {
                $rows = $action['values'];
            }
        }
        $this->assertCount(2, $rows);

        $bySerial = [];
        foreach ($rows as $row) {
            $bySerial[$row['SerialNumber']] = $row;
        }
        $this->assertSame(self::SAFE_DEVICE_ID, $bySerial['00000000']['instanceID']);
        $this->assertSame(self::PLUS_DEVICE_ID, $bySerial['00000001']['instanceID']);

        // Command from SAFE+ device flows through Gateway -> HTTP -> updates only SAFE+ device
        $safeDevice->RequestAction('waterStop', true);
        $this->assertTrue(SymconRuntime::$variables[self::SAFE_DEVICE_ID]['waterStop']['value']);
        $this->assertFalse(SymconRuntime::$variables[self::PLUS_DEVICE_ID]['waterStop']['value']);

        // Command from i-soft plus device (Hardness_Shower -> set_scene_hardness) flows through Gateway -> myjudo.eu
        $plusDevice->RequestAction('Hardness_Shower', 4);
        $this->assertSame(4, SymconRuntime::$variables[self::PLUS_DEVICE_ID]['Hardness_Shower']['value']);
        $this->assertSame(1, SymconRuntime::$variables[self::PLUS_DEVICE_ID]['activeScene']['value']);
        $this->assertSame(strtotime('+1 year', 1642204800), SymconRuntime::$variables[self::PLUS_DEVICE_ID]['nextServiceDate']['value']);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJsonFixture(string $filename): array
    {
        $raw = (string) file_get_contents(__DIR__ . '/../fixtures/' . $filename);

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }
}
