<?php

declare(strict_types=1);

namespace JuControl\Tests\Integration;

use JuControl\Domain\HolidayMode;
use JuControl\Domain\WaterScene;
use JuControl\Http\HttpException;
use JuControl\Protocol\DataFlow;
use JuControl\Tests\Stubs\SymconRuntime;
use JuControl\Tests\Stubs\TestableCloudGateway;
use JuControl\Tests\Unit\Client\Cloud\FakeClock;
use JuControl\Tests\Unit\Client\Cloud\FakeHttpClient;
use JuControlCloudGateway;
use PHPUnit\Framework\TestCase;

final class CloudGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        SymconRuntime::reset(KR_READY);
    }

    public function testIncompleteCredentialsSetsStatus205AndMakesNoHttpCalls(): void
    {
        $http = new FakeHttpClient();
        $gateway = $this->createGateway(100, $http, new FakeClock(), '', '');

        $gateway->ApplyChanges();

        $this->assertSame(JuControlCloudGateway::STATUS_INCOMPLETE, SymconRuntime::$instanceStatus[100]);
        $this->assertSame(0, SymconRuntime::$timers[100]['PollTimer']['interval']);
        $this->assertCount(0, $http->requests);
    }

    public function testDoesNotPerformHttpBeforeKrReadyAndArmsInitTimerOnKrReady(): void
    {
        SymconRuntime::reset(KR_INIT);

        $http = new FakeHttpClient();
        $gateway = $this->createGateway(100, $http, new FakeClock(), 'alice', 'secret');
        $gateway->ApplyChanges();

        $this->assertCount(0, $http->requests);
        $this->assertSame(0, SymconRuntime::$timers[100]['InitTimer']['interval']);

        SymconRuntime::$kernelRunlevel = KR_READY;
        $gateway->MessageSink(time(), 0, IPS_KERNELMESSAGE, [KR_READY]);

        $this->assertSame(500, SymconRuntime::$timers[100]['InitTimer']['interval']);
        $this->assertCount(0, $http->requests);
    }

    public function testMultiDevicePollBroadcastsIndividualStateUpdatesAndStats(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');
        $secondSafe = $safeFixture['data'][0];
        $secondSafe['serialnumber'] = '00000002';
        $safeFixture['data'][] = $secondSafe;

        $chartFixture = $this->loadJsonFixture('myjudo-eu-get-chart-data-day.json');
        $checkFixture = $this->loadJsonFixture('myjudo-eu-check-update.json');

        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $http->enqueueJson($safeFixture);

        // PollStats calls for 2 devices: today + yesterday + check-update each (6 calls)
        for ($i = 0; $i < 2; $i++) {
            $http->enqueueJson($chartFixture['response']);
            $http->enqueueJson($chartFixture['response']);
            $http->enqueueJson($checkFixture['response']);
        }

        $clock = new FakeClock(1766060400);
        $gateway = $this->createGateway(100, $http, $clock, 'alice', 'secret');
        $gateway->ApplyChanges();

        $this->assertTrue($gateway->Poll());

        // Single login + single get device data call for both devices
        $this->assertCount(2, $http->requests);
        $stateUpdates = array_values(array_filter(
            SymconRuntime::$sentToChildren[100],
            static fn (string $json): bool => str_contains($json, '"Action":"StateUpdate"'),
        ));
        $this->assertCount(2, $stateUpdates);

        // PollStats enriches cached states with waterToday, waterYesterday, firmwareUpdateAvailable
        $this->assertTrue($gateway->PollStats());
        $stateResp = json_decode(
            $gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_GET_DEVICE_STATE, ['SerialNumber' => '00000000'])),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertTrue($stateResp['ok']);
        $this->assertSame(391, $stateResp['state']['State']['waterToday']);
        $this->assertSame(391, $stateResp['state']['State']['waterYesterday']);
        $this->assertFalse($stateResp['state']['State']['firmwareUpdateAvailable']);
    }

    public function testForwardDataHandlesAllFiveUpwardActions(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');

        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $http->enqueueJson($safeFixture); // TestConnection
        $http->enqueueJson($safeFixture); // RequestRefresh -> Poll
        $http->enqueueJson(['status' => 'ok']); // ExecuteCommand (waterStop)

        $gateway = $this->createGateway(100, $http, new FakeClock(), 'alice', 'secret');
        $gateway->ApplyChanges();

        // 1. TestConnection
        $testResp = DataFlow::decode($gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_TEST_CONNECTION)));
        $this->assertTrue($testResp['ok']);

        // 2. GetDevices (uses cache from TestConnection)
        $devResp = DataFlow::decode($gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_GET_DEVICES, ['forceRefresh' => false])));
        $this->assertTrue($devResp['ok']);
        $this->assertCount(1, $devResp['devices']);
        $this->assertSame('00000000', $devResp['devices'][0]['serialNumber']);

        // 3. RequestRefresh
        $refreshResp = DataFlow::decode($gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_REQUEST_REFRESH)));
        $this->assertTrue($refreshResp['ok']);

        // 4. GetDeviceState
        $stateResp = DataFlow::decode($gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_GET_DEVICE_STATE, ['SerialNumber' => '00000000'])));
        $this->assertTrue($stateResp['ok']);
        $this->assertSame('00000000', $stateResp['state']['SerialNumber']);

        // 5. ExecuteCommand
        $cmdResp = DataFlow::decode($gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_EXECUTE_COMMAND, [
            'SerialNumber' => '00000000',
            'DeviceType' => '0x33',
            'Command' => DataFlow::CMD_SET_WATER_STOP,
            'Value' => true,
        ])));
        $this->assertTrue($cmdResp['ok']);
        $this->assertTrue($cmdResp['updatedState']['waterStop']);
    }

    public function testExponentialBackoffIncreasesOnErrorsAndResetsOnRecovery(): void
    {
        $http = new FakeHttpClient();
        $http->enqueue(new HttpException('Timeout', 28, 10000.0, 'https://www.myjudo.eu/'));
        $http->enqueue(new HttpException('Timeout', 28, 10000.0, 'https://www.myjudo.eu/'));
        $http->enqueue(new HttpException('Timeout', 28, 10000.0, 'https://www.myjudo.eu/'));
        $http->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $http->enqueueJson(['status' => 'ok', 'data' => []]);

        $gateway = $this->createGateway(100, $http, new FakeClock(), 'alice', 'secret');
        $gateway->ApplyChanges();
        $this->assertSame(60000, SymconRuntime::$timers[100]['PollTimer']['interval']);

        $this->assertFalse($gateway->Poll());
        $this->assertSame(120000, SymconRuntime::$timers[100]['PollTimer']['interval']);
        $this->assertSame(JuControlCloudGateway::STATUS_RATE_LIMIT_OR_TIMEOUT, SymconRuntime::$instanceStatus[100]);

        $this->assertFalse($gateway->Poll());
        $this->assertSame(240000, SymconRuntime::$timers[100]['PollTimer']['interval']);

        $this->assertFalse($gateway->Poll());
        $this->assertSame(300000, SymconRuntime::$timers[100]['PollTimer']['interval']); // capped at 300 s

        $this->assertTrue($gateway->Poll());
        $this->assertSame(60000, SymconRuntime::$timers[100]['PollTimer']['interval']); // reset on recovery
        $this->assertSame(JuControlCloudGateway::STATUS_ACTIVE, SymconRuntime::$instanceStatus[100]);
    }

    public function testPerSerialCooldownOnlySuppressesAffectedDevice(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');
        $secondSafe = $safeFixture['data'][0];
        $secondSafe['serialnumber'] = '00000002';
        $safeFixture['data'][] = $secondSafe;

        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $http->enqueueJson($safeFixture); // initial poll
        $http->enqueueJson(['status' => 'ok']); // ExecuteCommand on 00000000
        $http->enqueueJson($safeFixture); // second poll during cooldown

        $clock = new FakeClock(1766060400);
        $gateway = $this->createGateway(100, $http, $clock, 'alice', 'secret');
        $gateway->ApplyChanges();
        $gateway->Poll();

        // Execute command on SN 00000000 -> sets 20s cooldown ONLY for 00000000
        $gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_EXECUTE_COMMAND, [
            'SerialNumber' => '00000000',
            'DeviceType' => '0x33',
            'Command' => DataFlow::CMD_SET_WATER_STOP,
            'Value' => true,
        ]));

        SymconRuntime::$sentToChildren[100] = [];
        $gateway->Poll();

        // Only 00000002 should receive a StateUpdate during 00000000's cooldown
        $this->assertCount(1, SymconRuntime::$sentToChildren[100]);
        $this->assertStringContainsString('"SerialNumber":"00000002"', SymconRuntime::$sentToChildren[100][0]);
    }

    public function testNonBlockingK5AndK8FollowUpsUseTimerWithoutSleep(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok']); // K8 step 1 (scene Normal)
        $http->enqueueJson(['status' => 'ok']); // K8 step 2 (via ProcessFollowUps)
        $http->enqueueJson(['status' => 'ok']); // K5 step 1 (holiday start data=5)
        $http->enqueueJson(['status' => 'ok']); // K5 step 2 (data='')

        $clock = new FakeClock(1766060400);
        $gateway = $this->createGateway(100, $http, $clock, 'alice', 'secret');
        SymconRuntime::$attributes[100]['TokenKnm'] = 'knm-tok';
        $gateway->ApplyChanges();

        // K8: set_active_scene schedules 5000 ms timer, zero blocking sleep
        $resp = DataFlow::decode($gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_EXECUTE_COMMAND, [
            'SerialNumber' => 'SN1',
            'DeviceType' => '0x33',
            'Command' => DataFlow::CMD_SET_ACTIVE_SCENE,
            'Value' => WaterScene::Normal->value,
            'Context' => ['hardness' => 12],
        ])));
        $this->assertTrue($resp['ok']);
        $this->assertSame([], $clock->sleepsMs);
        $this->assertSame(5000, SymconRuntime::$timers[100]['FollowUpTimer']['interval']);
        $this->assertCount(1, $http->requests);

        // Advance clock by 5 s and run ProcessFollowUps
        $clock->sleepMs(5000);
        $gateway->ProcessFollowUps();
        $this->assertCount(2, $http->requests);
        $this->assertStringContainsString('index=201&data=c', $http->requests[1]->url);
        $this->assertSame(0, SymconRuntime::$timers[100]['FollowUpTimer']['interval']);

        // K5: set_holiday_active(true) schedules 3500 ms timer
        $resp2 = DataFlow::decode($gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_EXECUTE_COMMAND, [
            'SerialNumber' => 'SN1',
            'DeviceType' => '0x33',
            'Command' => DataFlow::CMD_SET_HOLIDAY_ACTIVE,
            'Value' => true,
            'Context' => ['holidayMode' => HolidayMode::Mode2->value],
        ])));
        $this->assertTrue($resp2['ok']);
        $this->assertSame(3500, SymconRuntime::$timers[100]['FollowUpTimer']['interval']);
        $this->assertStringContainsString('index=77&data=5', $http->requests[2]->url);

        $clock->sleepMs(4000);
        $gateway->ProcessFollowUps();
        $this->assertCount(4, $http->requests);
        $this->assertStringContainsString('index=77&data=&', $http->requests[3]->url);
    }

    public function testOptiSoftRelaySemaphoreIsReleasedEvenOnException(): void
    {
        $multiFixture = [
            'status' => 'ok',
            'data' => [
                [
                    'serialnumber' => '00000001',
                    'status' => 'online',
                    'data' => [['dt' => 'i-soft plus']],
                ],
            ],
        ];

        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $http->enqueueJson($multiFixture);
        // Port 8124 login throws HttpException inside semaphore
        $http->enqueue(new HttpException('Port 8124 down', 7, 100.0, 'https://www.my-judo.com:8124/'));

        $gateway = $this->createGateway(100, $http, new FakeClock(), 'alice', 'secret');
        $gateway->ApplyChanges();

        $this->assertTrue($gateway->Poll());

        $this->assertSame([], SymconRuntime::$activeSemaphores);
        $this->assertSame(
            [
                ['action' => 'enter', 'key' => 'JCG_Relay_100'],
                ['action' => 'leave', 'key' => 'JCG_Relay_100'],
            ],
            SymconRuntime::$semaphoreLog,
        );
    }

    public function testDiagnosticReportIsAnonymized(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');
        $safeFixture['data'][0]['serialnumber'] = 'SENSITIVE-SN-42';

        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => 'secret-tok-abc']);
        $http->enqueueJson($safeFixture);

        $gateway = $this->createGateway(100, $http, new FakeClock(), 'alice@secret.test', 'UltraSecretPw');
        $gateway->ApplyChanges();
        $gateway->Poll();

        $report = $gateway->GetDiagnosticReport();
        $this->assertStringNotContainsString('alice@secret.test', $report);
        $this->assertStringNotContainsString('UltraSecretPw', $report);
        $this->assertStringNotContainsString('secret-tok-abc', $report);
        $this->assertStringNotContainsString('SENSITIVE-SN-42', $report);
        $this->assertStringContainsString('serialHash', $report);
    }

    public function testDetectedDevicesListMapsCloudKnmOptiSoftAndLocalRestTransports(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');
        $safeFixture['data'][] = [
            'serialnumber' => '00000001',
            'status' => 'offline',
            'data' => [['dt' => 'i-soft plus']],
        ];

        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $http->enqueueJson($safeFixture);

        $gateway = $this->createGateway(100, $http, new FakeClock(1766060400), 'alice', 'secret');
        SymconRuntime::setProperty(100, 'EnableOptiSoftRelay', false);
        $gateway->ApplyChanges();
        $this->assertTrue($gateway->Poll());

        $form = json_decode($gateway->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $detectedRows = null;
        foreach ($form['actions'] as $action) {
            if (($action['type'] ?? '') !== 'ExpansionPanel') {
                continue;
            }
            foreach ($action['items'] as $item) {
                if (($item['name'] ?? '') === 'DetectedDevicesList') {
                    $detectedRows = $item['values'];
                }
            }
        }

        $this->assertIsArray($detectedRows);
        $this->assertCount(2, $detectedRows);
        $this->assertSame('Cloud', $detectedRows[0]['transport']);
        $this->assertSame('Cloud', $detectedRows[1]['transport']);
    }

    public function testOptiSoftSetSceneHardnessAndOfflineSyncRespectRelayFlag(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok']); // set_scene_hardness on myjudo.eu

        $gateway = $this->createGateway(100, $http, new FakeClock(1766060400), 'alice', 'secret');
        SymconRuntime::$attributes[100]['TokenKnm'] = 'knm-tok';
        SymconRuntime::$attributes[100]['TokenJudo'] = 'judo-tok';
        $gateway->ApplyChanges();

        $cmdResp = DataFlow::decode($gateway->ForwardData(DataFlow::encodeToParent(DataFlow::ACTION_EXECUTE_COMMAND, [
            'SerialNumber' => '00000001',
            'DeviceType' => 'i-soft plus',
            'Command' => DataFlow::CMD_SET_SCENE_HARDNESS,
            'Value' => ['scene' => 'watering', 'hardness' => 10],
        ])));
        $this->assertTrue($cmdResp['ok']);
        $this->assertStringContainsString('command=set%20waterscene%20watering&serialnumber=00000001&parameter=10', $http->requests[0]->url);

        // When EnableOptiSoftRelay is false, offline i-soft plus must NOT trigger show/sync_judo_device
        SymconRuntime::setProperty(100, 'EnableOptiSoftRelay', false);
        $http->enqueueJson([
            'status' => 'ok',
            'data' => [[
                'serialnumber' => '00000001',
                'status' => 'offline',
                'data' => [['dt' => 'i-soft plus']],
            ]],
        ]);
        $this->assertTrue($gateway->Poll());
        $this->assertCount(2, $http->requests);

        // When EnableOptiSoftRelay is true and offline i-soft plus appears, show -> sync_judo_device runs under semaphore
        SymconRuntime::setProperty(100, 'EnableOptiSoftRelay', true);
        SymconRuntime::$semaphoreLog = [];
        $plusFixture = $this->loadJsonFixture('isoft_plus_combined_data.json');
        $plusFixture['data']['service date'] = '1797596400';

        $http->enqueueJson([
            'status' => 'ok',
            'data' => [[
                'serialnumber' => '00000001',
                'status' => 'offline',
                'waterscene' => 'normal',
                'data' => [['dt' => 'i-soft plus']],
            ]],
        ]);
        $http->enqueueJson(['status' => 'ok', 'data' => [['serial number' => '00000001', 'wtuType' => 'i-soft plus']]]); // show
        $http->enqueueJson(['status' => 'ok']); // sync_judo_device
        $http->enqueueJson(['status' => 'ok']); // disconnect
        $http->enqueueJson(['status' => 'ok']); // connect
        $http->enqueueJson($plusFixture);       // combined data
        $http->enqueueJson(['status' => 'ok', 'data' => ['waterscene' => 'heaterfilling']]); // get_optisoft_waterscene

        $this->assertTrue($gateway->Poll());
        $this->assertSame([], SymconRuntime::$activeSemaphores);
        $this->assertStringContainsString('command=show&application=JC', $http->requests[3]->url);
        $this->assertStringContainsString('command=sync_judo_device', $http->requests[4]->url);
        $this->assertStringContainsString('command=get_optisoft_waterscene', $http->requests[8]->url);
    }

    private function createGateway(
        int $id,
        FakeHttpClient $http,
        FakeClock $clock,
        string $username,
        string $password,
    ): JuControlCloudGateway {
        $gateway = new TestableCloudGateway($id);
        SymconRuntime::registerInstance($id, $gateway, DataFlow::MODULE_CLOUD_GATEWAY);
        $gateway->injectTestDependencies($http, $clock);
        $gateway->Create();
        SymconRuntime::setProperty($id, 'Username', $username);
        SymconRuntime::setProperty($id, 'Password', $password);

        return $gateway;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJsonFixture(string $filename): array
    {
        $raw = file_get_contents(dirname(__DIR__) . '/fixtures/' . $filename);
        $this->assertNotFalse($raw);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
