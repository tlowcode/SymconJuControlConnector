<?php

declare(strict_types=1);

namespace JuControl\Tests\Integration;

use JuControl\Domain\TransportType;
use JuControl\Protocol\DataFlow;
use JuControl\Tests\Stubs\FakeCloudGateway;
use JuControl\Tests\Stubs\SymconRuntime;
use JuControlConfigurator;
use JuControlDevice;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ConfiguratorTest extends TestCase
{
    private const GATEWAY_A = 100;
    private const GATEWAY_B = 101;
    private const CONFIGURATOR_ID = 400;

    protected function setUp(): void
    {
        SymconRuntime::reset(KR_READY);
    }

    public function testGetCompatibleParentsReturnsCloudGateway(): void
    {
        $configurator = new JuControlConfigurator(self::CONFIGURATOR_ID);

        $parents = json_decode($configurator->GetCompatibleParents(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('connect', $parents['type']);
        $this->assertSame([DataFlow::MODULE_CLOUD_GATEWAY], $parents['moduleIDs']);
    }

    public function testWithoutParentAndNoGatewayShowsGatewayHint(): void
    {
        $configurator = $this->createConfigurator(0);

        $form = json_decode($configurator->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $banner = $this->findAction($form, 'StatusBanner');
        $list = $this->findAction($form, 'DevicesConfigurator');

        $this->assertTrue($banner['visible']);
        $this->assertStringContainsString('JuControlCloudGateway', $banner['caption']);
        $this->assertStringNotContainsString('Discovery', $banner['caption']);
        $this->assertSame([], $list['values']);
    }

    public function testWithoutParentButExistingGatewayShowsConnectHint(): void
    {
        $this->registerGateway(self::GATEWAY_A);
        $configurator = $this->createConfigurator(0);

        $form = json_decode($configurator->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $banner = $this->findAction($form, 'StatusBanner');

        $this->assertTrue($banner['visible']);
        $this->assertStringContainsString('parent instance', $banner['caption']);
    }

    public function testEmptyDeviceListReturnsNoValuesAndHiddenBanner(): void
    {
        $gateway = $this->registerGateway(self::GATEWAY_A);
        $gateway->responses[DataFlow::ACTION_GET_DEVICES] = [
            'ok' => true,
            'devices' => [],
            'error' => null,
        ];
        $configurator = $this->createConfigurator(self::GATEWAY_A);

        $form = json_decode($configurator->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $banner = $this->findAction($form, 'StatusBanner');
        $list = $this->findAction($form, 'DevicesConfigurator');

        $this->assertFalse($banner['visible']);
        $this->assertSame([], $list['values']);
    }

    public function testMultiDeviceListMatchesSameParentOnlyAndDisplaysAllRegistryTypesCleanly(): void
    {
        $gatewayA = $this->registerGateway(self::GATEWAY_A);
        $this->registerGateway(self::GATEWAY_B);

        // Existing device on Gateway A (should match)
        $this->registerDevice(201, self::GATEWAY_A, '10000001', '0x57');
        // Existing device on Gateway B with same serial as second device (must NOT match Gateway A)
        $this->registerDevice(202, self::GATEWAY_B, '10000002', 'i-soft plus');

        $gatewayA->responses[DataFlow::ACTION_GET_DEVICES] = [
            'ok' => true,
            'devices' => [
                [
                    'serialNumber' => '10000001',
                    'deviceType' => '0x57',
                    'deviceName' => 'Keller Enthärter',
                    'family' => 'softener_safe',
                    'transport' => TransportType::CloudKnm->value,
                    'online' => true,
                    'supported' => true,
                ],
                [
                    'serialNumber' => '10000002',
                    'deviceType' => 'i-soft plus',
                    'deviceName' => '',
                    'family' => 'optisoft_plus',
                    'transport' => TransportType::CloudOptisoft->value,
                    'online' => false,
                    'supported' => true,
                ],
                [
                    'serialNumber' => '10000003',
                    'deviceType' => '0x58',
                    'deviceName' => 'i-soft PRO',
                    'family' => 'softener_pro_cloud',
                    'transport' => TransportType::CloudKnm->value,
                    'online' => true,
                    'supported' => false,
                ],
                [
                    'serialNumber' => '10000004',
                    'deviceType' => '0x44',
                    'deviceName' => 'ZEWA i-SAFE',
                    'family' => 'leakage_zewa',
                    'transport' => TransportType::LocalRest->value,
                    'online' => true,
                    'supported' => false,
                ],
                [
                    'serialNumber' => '10000005',
                    'deviceType' => '0x99',
                    'deviceName' => '',
                    'family' => 'unknown',
                    'transport' => TransportType::CloudKnm->value,
                    'online' => true,
                    'supported' => false,
                ],
            ],
            'error' => null,
        ];

        $configurator = $this->createConfigurator(self::GATEWAY_A);
        $formJson = $configurator->GetConfigurationForm();
        $form = json_decode($formJson, true, 512, JSON_THROW_ON_ERROR);
        $values = $this->findAction($form, 'DevicesConfigurator')['values'];

        // Verify raw JSON serializes every create.configuration as a JSON object ({})
        $formObject = json_decode($formJson, false, 512, JSON_THROW_ON_ERROR);
        foreach ($formObject->actions as $action) {
            if (($action->name ?? '') !== 'DevicesConfigurator') {
                continue;
            }
            foreach ($action->values as $row) {
                if (isset($row->create)) {
                    $this->assertInstanceOf(stdClass::class, $row->create);
                    $this->assertInstanceOf(stdClass::class, $row->create->configuration);
                }
            }
        }

        $this->assertCount(5, $values);

        // 1. i-soft SAFE+ (0x57), already exists on Gateway A
        $this->assertSame('Keller Enthärter', $values[0]['Name']);
        $this->assertSame('10000001', $values[0]['SerialNumber']);
        $this->assertSame('i-soft SAFE+ (0x57)', $values[0]['DeviceType']);
        $this->assertSame('i-soft SAFE', $values[0]['Family']);
        $this->assertSame('Online', $values[0]['Status']);
        $this->assertSame('Cloud', $values[0]['Transport']);
        $this->assertSame(201, $values[0]['instanceID']);
        $this->assertSame([
            'moduleID' => DataFlow::MODULE_DEVICE,
            'configuration' => [
                'SerialNumber' => '10000001',
                'DeviceType' => '0x57',
            ],
        ], $values[0]['create']);

        // 2. i-soft plus, exists only on Gateway B -> instanceID must be 0, no duplicate type suffix
        $this->assertSame('i-soft plus', $values[1]['Name']);
        $this->assertSame('10000002', $values[1]['SerialNumber']);
        $this->assertSame('i-soft plus', $values[1]['DeviceType']);
        $this->assertSame('i-soft plus', $values[1]['Family']);
        $this->assertSame('Offline', $values[1]['Status']);
        $this->assertSame('Cloud', $values[1]['Transport']);
        $this->assertSame(0, $values[1]['instanceID']);
        $this->assertSame([
            'moduleID' => DataFlow::MODULE_DEVICE,
            'configuration' => [
                'SerialNumber' => '10000002',
                'DeviceType' => 'i-soft plus',
            ],
        ], $values[1]['create']);

        // 3. i-soft PRO (0x58), unsupported -> visible as planned, no create payload
        $this->assertSame('i-soft PRO', $values[2]['Name']);
        $this->assertSame('10000003', $values[2]['SerialNumber']);
        $this->assertSame('i-soft PRO (0x58)', $values[2]['DeviceType']);
        $this->assertSame('i-soft PRO', $values[2]['Family']);
        $this->assertSame('Not supported (planned)', $values[2]['Status']);
        $this->assertSame('Cloud', $values[2]['Transport']);
        $this->assertSame(0, $values[2]['instanceID']);
        $this->assertArrayNotHasKey('create', $values[2]);

        // 4. ZEWA i-SAFE (0x44), local REST transport
        $this->assertSame('ZEWA i-SAFE (0x44)', $values[3]['DeviceType']);
        $this->assertSame('Leakage guard (ZEWA)', $values[3]['Family']);
        $this->assertSame('Not supported (planned)', $values[3]['Status']);
        $this->assertSame('Local (REST)', $values[3]['Transport']);
        $this->assertArrayNotHasKey('create', $values[3]);

        // 5. Unknown device type (0x99)
        $this->assertSame('0x99', $values[4]['DeviceType']);
        $this->assertSame('Unknown', $values[4]['Family']);
        $this->assertSame('Unknown device type', $values[4]['Status']);
        $this->assertArrayNotHasKey('create', $values[4]);
    }

    public function testExistingInstancesOfTheGatewayAreListedEvenIfTheCloudDoesNotReportThem(): void
    {
        $gateway = $this->registerGateway(self::GATEWAY_A);
        $this->registerGateway(self::GATEWAY_B);
        $this->registerDevice(201, self::GATEWAY_A, '10000001', '0x33');
        $this->registerDevice(202, self::GATEWAY_A, '19999999', '0x67');
        $this->registerDevice(203, self::GATEWAY_A, '', '0x33');
        $this->registerDevice(204, self::GATEWAY_A, '10000001', '0x33');
        $this->registerDevice(205, self::GATEWAY_B, '18888888', '0x33');
        SymconRuntime::$instanceNames[202] = 'Alte Anlage';
        $gateway->responses[DataFlow::ACTION_GET_DEVICES] = [
            'ok' => true,
            'devices' => [$this->safeDevice('10000001')],
            'error' => null,
        ];

        $values = $this->formValues($this->createConfigurator(self::GATEWAY_A));

        // Gemeldetes Gerät, dann 202 (nicht gemeldet), 203 (ohne Nummer), 204 (doppelt); 205 hängt an einem anderen Gateway
        $this->assertSame([201, 202, 203, 204], array_column($values, 'instanceID'));
        $this->assertArrayHasKey('create', $values[0]);
        $this->assertSame([
            'Name' => 'Alte Anlage',
            'SerialNumber' => '19999999',
            'DeviceType' => 'i-soft K SAFE+ (0x67)',
            'Family' => 'i-soft K SAFE+',
            'Status' => 'Not reported by the cloud',
            'Transport' => 'Cloud',
            'instanceID' => 202,
        ], $values[1]);
        $this->assertSame('Serial number is missing', $values[2]['Status']);
        $this->assertSame('Duplicate serial number', $values[3]['Status']);
    }

    public function testExistingInstancesAreListedWhileTheCloudOrTheGatewayIsNotAvailable(): void
    {
        $gateway = $this->registerGateway(self::GATEWAY_A);
        $this->registerDevice(201, self::GATEWAY_A, '10000001', '0x33');
        $gateway->responses[DataFlow::ACTION_GET_DEVICES] = ['ok' => false, 'devices' => [], 'error' => 'HTTP 503'];
        $configurator = $this->createConfigurator(self::GATEWAY_A);

        $values = $this->formValues($configurator);
        $this->assertSame([201], array_column($values, 'instanceID'));
        $this->assertSame('Unknown', $values[0]['Status']);

        SymconRuntime::$instanceStatus[self::GATEWAY_A] = 104;
        $values = $this->formValues($configurator);
        $this->assertSame([201], array_column($values, 'instanceID'));
        $this->assertSame('Unknown', $values[0]['Status']);
    }

    public function testReloadActionForcesRefreshAndUpdatesFormFields(): void
    {
        $gateway = $this->registerGateway(self::GATEWAY_A);
        $gateway->responses[DataFlow::ACTION_GET_DEVICES] = [
            'ok' => true,
            'devices' => [
                [
                    'serialNumber' => '10000010',
                    'deviceType' => '0x33',
                    'deviceName' => 'i-soft safe',
                    'family' => 'softener_safe',
                    'transport' => TransportType::CloudKnm->value,
                    'online' => true,
                    'supported' => true,
                ],
            ],
            'error' => null,
        ];

        $configurator = $this->createConfigurator(self::GATEWAY_A);
        $configurator->RequestAction('Reload', true);

        $requests = $gateway->requestsFor(DataFlow::ACTION_GET_DEVICES);
        $this->assertCount(1, $requests);
        $this->assertTrue($requests[0]['forceRefresh']);

        $updates = SymconRuntime::$formFieldUpdates[self::CONFIGURATOR_ID];
        $valuesUpdate = array_values(array_filter(
            $updates,
            static fn (array $update): bool => $update['field'] === 'DevicesConfigurator' && $update['parameter'] === 'values',
        ));
        $this->assertCount(1, $valuesUpdate);

        $decoded = json_decode((string) $valuesUpdate[0]['value'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $decoded);
        $this->assertSame('10000010', $decoded[0]['SerialNumber']);
        $this->assertSame('Cloud', $decoded[0]['Transport']);
    }

    /**
     * @return array<string, mixed>
     */
    private function safeDevice(string $serial): array
    {
        return [
            'serialNumber' => $serial,
            'deviceType' => '0x33',
            'deviceName' => 'i-soft safe',
            'family' => 'softener_safe',
            'transport' => TransportType::CloudKnm->value,
            'online' => true,
            'supported' => true,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function formValues(JuControlConfigurator $configurator): array
    {
        $form = json_decode($configurator->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);

        return $this->findAction($form, 'DevicesConfigurator')['values'];
    }

    private function registerGateway(int $id): FakeCloudGateway
    {
        $gateway = new FakeCloudGateway();
        SymconRuntime::registerInstance($id, $gateway, DataFlow::MODULE_CLOUD_GATEWAY);

        return $gateway;
    }

    private function registerDevice(int $id, int $parentId, string $serial, string $deviceType): void
    {
        $device = new JuControlDevice($id);
        SymconRuntime::registerInstance($id, $device, DataFlow::MODULE_DEVICE, $parentId);
        $device->Create();
        SymconRuntime::setProperty($id, 'SerialNumber', $serial);
        SymconRuntime::setProperty($id, 'DeviceType', $deviceType);
    }

    private function createConfigurator(int $parentId): JuControlConfigurator
    {
        $configurator = new JuControlConfigurator(self::CONFIGURATOR_ID);
        SymconRuntime::registerInstance(self::CONFIGURATOR_ID, $configurator, DataFlow::MODULE_CONFIGURATOR, $parentId);
        $configurator->Create();

        return $configurator;
    }

    /**
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private function findAction(array $form, string $name): array
    {
        foreach ($form['actions'] as $action) {
            if (($action['name'] ?? '') === $name) {
                return $action;
            }
        }

        $this->fail('Action not found: ' . $name);
    }
}
