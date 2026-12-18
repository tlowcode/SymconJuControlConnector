<?php

declare(strict_types=1);

namespace JuControl\Tests\Integration;

use JuControl\Protocol\DataFlow;
use JuControl\Tests\Stubs\FakeCloudGateway;
use JuControl\Tests\Stubs\SymconRuntime;
use JuControl\Tests\Stubs\TestableCloudDiscovery;
use JuControl\Tests\Stubs\TestableCloudGateway;
use JuControl\Tests\Unit\Client\Cloud\FakeClock;
use JuControl\Tests\Unit\Client\Cloud\FakeHttpClient;
use JuControlConfigurator;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CloudDiscoveryTest extends TestCase
{
    private const DISCOVERY_ID = 500;
    private const GATEWAY_ID = 100;
    private const CONFIGURATOR_ID = 400;

    protected function setUp(): void
    {
        SymconRuntime::reset(KR_READY);
    }

    public function testEmptyStateShowsGuidanceBannerWithoutHttpCalls(): void
    {
        $http = new FakeHttpClient();
        $discovery = $this->createDiscovery($http);

        $form = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $banner = $this->findAction($form, 'StatusBanner');
        $list = $this->findAction($form, 'CloudAccountsConfigurator');

        $this->assertTrue($banner['visible']);
        $this->assertNotSame('', $banner['caption']);
        $this->assertSame([], $list['values']);
        $this->assertSame([], $http->requests);
    }

    public function testExistingGatewayAndConfiguratorAreMatchedWithoutDuplicates(): void
    {
        $gateway = new TestableCloudGateway(self::GATEWAY_ID);
        SymconRuntime::registerInstance(self::GATEWAY_ID, $gateway, DataFlow::MODULE_CLOUD_GATEWAY);
        $gateway->Create();
        SymconRuntime::setProperty(self::GATEWAY_ID, 'Username', 'alice@example.com');
        SymconRuntime::setProperty(self::GATEWAY_ID, 'Password', 'secret-pw');

        $configurator = new JuControlConfigurator(self::CONFIGURATOR_ID);
        SymconRuntime::registerInstance(self::CONFIGURATOR_ID, $configurator, DataFlow::MODULE_CONFIGURATOR, self::GATEWAY_ID);
        $configurator->Create();

        $discovery = $this->createDiscovery(new FakeHttpClient());
        $form = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $values = $this->findAction($form, 'CloudAccountsConfigurator')['values'];

        $this->assertCount(1, $values);
        $this->assertSame('alice@example.com', $values[0]['Name']);
        $this->assertSame('#' . self::GATEWAY_ID, $values[0]['GatewayID']);
        $this->assertSame(self::CONFIGURATOR_ID, $values[0]['instanceID']);
        $this->assertSame('Configured', $values[0]['Status']);
        $this->assertArrayNotHasKey('create', $values[0]);
    }

    public function testDiscoverBuildsOneClickGatewayAndConfiguratorCreateChain(): void
    {
        $http = new FakeHttpClient();
        // 1. Login on myjudo.eu
        $http->enqueueJson([
            'status' => 'ok',
            'token' => '0123456789abcdef0123456789abcdef',
        ]);
        // 2. get device data
        $http->enqueueJson([
            'status' => 'ok',
            'data' => [
                [
                    'serialnumber' => '12345678',
                    'status' => 'online',
                    'data' => [
                        ['dt' => '0x33', 'da' => '0x1', 'data' => []],
                    ],
                ],
                [
                    'serialnumber' => '87654321',
                    'status' => 'offline',
                    'data' => [
                        ['dt' => '0x58', 'da' => '0x1', 'data' => []],
                    ],
                ],
            ],
        ]);

        $discovery = $this->createDiscovery($http);
        SymconRuntime::setProperty(self::DISCOVERY_ID, 'Username', 'demo@example.com');
        SymconRuntime::setProperty(self::DISCOVERY_ID, 'Password', 'SuperSecret123');
        SymconRuntime::setProperty(self::DISCOVERY_ID, 'EnableOptiSoftRelay', false);
        $discovery->ApplyChanges();

        $discovery->RequestAction('Discover', true);

        $formJson = $discovery->GetConfigurationForm();
        $form = json_decode($formJson, true, 512, JSON_THROW_ON_ERROR);
        $banner = $this->findAction($form, 'StatusBanner');
        $values = $this->findAction($form, 'CloudAccountsConfigurator')['values'];

        $this->assertFalse($banner['visible']);
        $this->assertCount(1, $values);
        $this->assertSame('demo@example.com', $values[0]['Name']);
        $this->assertSame('i-soft safe (12345678), i-soft PRO (87654321)', $values[0]['Devices']);
        $this->assertSame('Ready to create', $values[0]['Status']);
        $this->assertSame(0, $values[0]['instanceID']);

        // Verify raw JSON serializes every create[].configuration as a JSON object ({}), never an array ([])
        $formObject = json_decode($formJson, false, 512, JSON_THROW_ON_ERROR);
        $configuratorAction = null;
        foreach ($formObject->actions as $action) {
            if (($action->name ?? '') === 'CloudAccountsConfigurator') {
                $configuratorAction = $action;
                break;
            }
        }
        $this->assertInstanceOf(stdClass::class, $configuratorAction);
        $this->assertIsArray($configuratorAction->values[0]->create);
        foreach ($configuratorAction->values[0]->create as $createStep) {
            $this->assertInstanceOf(stdClass::class, $createStep);
            $this->assertInstanceOf(stdClass::class, $createStep->configuration);
        }

        // Also verify UpdateFormField payload serializes create[].configuration as JSON object ({})
        $updates = SymconRuntime::$formFieldUpdates[self::DISCOVERY_ID] ?? [];
        $valuesUpdate = array_values(array_filter(
            $updates,
            static fn (array $update): bool => $update['field'] === 'CloudAccountsConfigurator' && $update['parameter'] === 'values',
        ));
        $this->assertCount(1, $valuesUpdate);
        $updatedValuesObject = json_decode((string) $valuesUpdate[0]['value'], false, 512, JSON_THROW_ON_ERROR);
        foreach ($updatedValuesObject[0]->create as $createStep) {
            $this->assertInstanceOf(stdClass::class, $createStep->configuration);
        }

        $this->assertSame([
            [
                'moduleID' => DataFlow::MODULE_CONFIGURATOR,
                'configuration' => [],
            ],
            [
                'moduleID' => DataFlow::MODULE_CLOUD_GATEWAY,
                'configuration' => [
                    'Username' => 'demo@example.com',
                    'Password' => 'SuperSecret123',
                    'EnableOptiSoftRelay' => false,
                ],
            ],
        ], $values[0]['create']);

        // Ensure no secrets leaked into debug log
        foreach (SymconRuntime::$debugLogs[self::DISCOVERY_ID] ?? [] as $entry) {
            $this->assertStringNotContainsString('SuperSecret123', $entry['data']);
            $this->assertStringNotContainsString('0123456789abcdef0123456789abcdef', $entry['data']);
        }
    }

    public function testDiscoverWithAuthFailureShowsErrorAndSanitizesSecrets(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson([
            'status' => 'error',
            'data' => 'login failed',
        ]);

        $discovery = $this->createDiscovery($http);
        SymconRuntime::setProperty(self::DISCOVERY_ID, 'Username', 'demo@example.com');
        SymconRuntime::setProperty(self::DISCOVERY_ID, 'Password', 'WrongPass99');
        $discovery->ApplyChanges();

        $discovery->RequestAction('Discover', true);

        $form = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $banner = $this->findAction($form, 'StatusBanner');

        $this->assertTrue($banner['visible']);
        $this->assertStringNotContainsString('WrongPass99', $banner['caption']);
    }

    public function testAllDiscoveryAndConfiguratorCreateChainsHaveCompatibleDataFlowGuids(): void
    {
        $modulesById = $this->loadModuleMetadataById();

        // 1. Discovery create chain for newly discovered account ([Configurator, CloudGateway])
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => '0123456789abcdef0123456789abcdef']);
        $http->enqueueJson([
            'status' => 'ok',
            'data' => [[
                'serialnumber' => '12345678',
                'status' => 'online',
                'data' => [['dt' => '0x33', 'da' => '0x1', 'data' => []]],
            ]],
        ]);

        $discovery = $this->createDiscovery($http);
        SymconRuntime::setProperty(self::DISCOVERY_ID, 'Username', 'demo@example.com');
        SymconRuntime::setProperty(self::DISCOVERY_ID, 'Password', 'SuperSecret123');
        $discovery->ApplyChanges();
        $discovery->RequestAction('Discover', true);

        $discoveryForm = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $discoveryRows = $this->findAction($discoveryForm, 'CloudAccountsConfigurator')['values'];
        $this->assertCount(1, $discoveryRows);
        $this->assertArrayHasKey('create', $discoveryRows[0]);
        $this->assertCreateChainDataFlowCompatible($discoveryRows[0]['create'], $modulesById);

        // 2. Discovery create chain when Gateway already exists without Configurator
        $gateway = new TestableCloudGateway(self::GATEWAY_ID);
        SymconRuntime::registerInstance(self::GATEWAY_ID, $gateway, DataFlow::MODULE_CLOUD_GATEWAY);
        $gateway->Create();
        SymconRuntime::setProperty(self::GATEWAY_ID, 'Username', 'existing@example.com');
        SymconRuntime::setProperty(self::GATEWAY_ID, 'Password', 'secret-pw');

        $discoveryForm2 = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        foreach ($this->findAction($discoveryForm2, 'CloudAccountsConfigurator')['values'] as $row) {
            if (isset($row['create'])) {
                $this->assertCreateChainDataFlowCompatible($row['create'], $modulesById);
            }
        }

        // 3. Configurator create item (JuControlDevice) connected to its parent (JuControlCloudGateway)
        $fakeGateway = new FakeCloudGateway();
        SymconRuntime::registerInstance(self::GATEWAY_ID, $fakeGateway, DataFlow::MODULE_CLOUD_GATEWAY);
        $fakeGateway->responses[DataFlow::ACTION_GET_DEVICES] = [
            'ok' => true,
            'devices' => [[
                'serialNumber' => '12345678',
                'deviceType' => '0x33',
                'deviceName' => 'i-soft safe',
                'family' => 'softener_safe',
                'transport' => 'cloud_knm',
                'online' => true,
                'supported' => true,
            ]],
            'error' => null,
        ];

        $configurator = new JuControlConfigurator(self::CONFIGURATOR_ID);
        SymconRuntime::registerInstance(self::CONFIGURATOR_ID, $configurator, DataFlow::MODULE_CONFIGURATOR, self::GATEWAY_ID);
        $configurator->Create();

        $configuratorForm = json_decode($configurator->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $configuratorRows = $this->findAction($configuratorForm, 'DevicesConfigurator')['values'];
        $this->assertCount(1, $configuratorRows);
        $this->assertArrayHasKey('create', $configuratorRows[0]);
        $this->assertDataFlowPairCompatible(
            (string) $configuratorRows[0]['create']['moduleID'],
            DataFlow::MODULE_CLOUD_GATEWAY,
            $modulesById,
        );
    }

    /**
     * @param list<array<string, mixed>> $chain
     * @param array<string, array{name: string, parentRequirements: list<string>, childRequirements: list<string>, implemented: list<string>}> $modulesById
     */
    private function assertCreateChainDataFlowCompatible(array $chain, array $modulesById): void
    {
        $this->assertGreaterThanOrEqual(2, count($chain), 'Expected multi-step create chain');
        for ($i = 0; $i < count($chain) - 1; $i++) {
            $childId = (string) ($chain[$i]['moduleID'] ?? '');
            $parentId = (string) ($chain[$i + 1]['moduleID'] ?? '');
            $this->assertDataFlowPairCompatible($childId, $parentId, $modulesById);
        }
    }

    /**
     * @param array<string, array{name: string, parentRequirements: list<string>, childRequirements: list<string>, implemented: list<string>}> $modulesById
     */
    private function assertDataFlowPairCompatible(string $childId, string $parentId, array $modulesById): void
    {
        $this->assertArrayHasKey($childId, $modulesById, 'Unknown child moduleID: ' . $childId);
        $this->assertArrayHasKey($parentId, $modulesById, 'Unknown parent moduleID: ' . $parentId);

        $child = $modulesById[$childId];
        $parent = $modulesById[$parentId];

        foreach ($child['parentRequirements'] as $guid) {
            $this->assertContains(
                $guid,
                $parent['implemented'],
                sprintf('Child %s parentRequirement %s missing in parent %s.implemented', $child['name'], $guid, $parent['name']),
            );
        }

        foreach ($parent['childRequirements'] as $guid) {
            $this->assertContains(
                $guid,
                $child['implemented'],
                sprintf('Parent %s childRequirement %s missing in child %s.implemented', $parent['name'], $guid, $child['name']),
            );
        }
    }

    /**
     * @return array<string, array{name: string, parentRequirements: list<string>, childRequirements: list<string>, implemented: list<string>}>
     */
    private function loadModuleMetadataById(): array
    {
        $root = dirname(__DIR__, 2);
        $modules = [];
        foreach (['JuControlCloudDiscovery', 'JuControlCloudGateway', 'JuControlDevice', 'JuControlConfigurator'] as $dir) {
            $path = $root . '/' . $dir . '/module.json';
            if (!is_file($path)) {
                continue;
            }
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $modules[(string) $decoded['id']] = [
                'name' => (string) $decoded['name'],
                'parentRequirements' => array_values((array) ($decoded['parentRequirements'] ?? [])),
                'childRequirements' => array_values((array) ($decoded['childRequirements'] ?? [])),
                'implemented' => array_values((array) ($decoded['implemented'] ?? [])),
            ];
        }

        return $modules;
    }

    private function createDiscovery(FakeHttpClient $http): TestableCloudDiscovery
    {
        $discovery = new TestableCloudDiscovery(self::DISCOVERY_ID);
        SymconRuntime::registerInstance(self::DISCOVERY_ID, $discovery, DataFlow::MODULE_CLOUD_DISCOVERY);
        $discovery->injectTestDependencies($http, new FakeClock(1_766_060_400));
        $discovery->Create();

        return $discovery;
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
