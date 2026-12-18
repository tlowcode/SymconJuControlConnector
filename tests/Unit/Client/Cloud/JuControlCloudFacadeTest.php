<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Client\Cloud;

use JuControl\Client\Cloud\AuthExpiredException;
use JuControl\Client\Cloud\JuControlCloudFacade;
use JuControl\Client\Cloud\MyJudoComClient;
use JuControl\Client\Cloud\MyJudoEuClient;
use JuControl\Client\Cloud\TokenStore;
use JuControl\Domain\HolidayMode;
use JuControl\Domain\TransportType;
use JuControl\Domain\WaterScene;
use JuControl\Http\HttpException;
use PHPUnit\Framework\TestCase;

final class JuControlCloudFacadeTest extends TestCase
{
    public function testMultiDevicePollAndLazyPort8124Login(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');
        $plusFixture = $this->loadJsonFixture('isoft_plus_combined_data.json');

        $euHttp = new FakeHttpClient();
        $comHttp = new FakeHttpClient();
        $tokenStore = new TokenStore();

        // Pure SAFE+ account => Port 8124 must NOT be contacted at all
        $euHttp->enqueueJson(['status' => 'ok', 'token' => 'knm-tok']);
        $euHttp->enqueueJson($safeFixture);

        $facade = new JuControlCloudFacade(
            euClient: new MyJudoEuClient($euHttp, $tokenStore, new FakeClock()),
            comClient: new MyJudoComClient($comHttp, $tokenStore),
            tokenStore: $tokenStore,
            username: 'alice',
            password: 'MySecretPassword!',
            clock: new FakeClock(),
        );

        $result = $facade->pollAllDevices();
        $this->assertCount(1, $result['devices']);
        $this->assertNull($result['optisoftError']);
        $this->assertCount(0, $comHttp->requests);

        // Multi-device account (SAFE+ and i-soft plus) => lazy login to Port 8124
        $multiDeviceData = $safeFixture;
        $multiDeviceData['data'][] = [
            'serialnumber' => '00000001',
            'status' => 'online',
            'waterscene' => 'normal',
            'data' => [['dt' => 'i-soft plus']],
        ];
        $euHttp->enqueueJson($multiDeviceData);

        $comHttp->enqueueJson(['status' => 'ok', 'token' => 'judo-tok']);
        $comHttp->enqueueJson(['status' => 'ok']); // disconnect
        $comHttp->enqueueJson(['status' => 'ok']); // connect
        $comHttp->enqueueJson($plusFixture);       // combined data

        $multiResult = $facade->pollAllDevices();
        $this->assertCount(2, $multiResult['devices']);
        $this->assertNull($multiResult['optisoftError']);
        $this->assertSame(TransportType::CloudKnm, $multiResult['devices'][0]->transport);
        $this->assertSame(TransportType::CloudOptisoft, $multiResult['devices'][1]->transport);
        $this->assertCount(4, $comHttp->requests);
    }

    public function testPort8124OutageDoesNotBreakSafePlusDevices(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');
        $safeFixture['data'][] = [
            'serialnumber' => '00000001',
            'status' => 'online',
            'data' => [['dt' => 'i-soft plus']],
        ];

        $euHttp = new FakeHttpClient();
        $euHttp->enqueueJson($safeFixture);

        $comHttp = new FakeHttpClient();
        $comHttp->enqueue(new HttpException('Connection timed out on port 8124', 28, 5000.0, 'https://www.my-judo.com:8124/'));

        $tokenStore = new TokenStore(tokenKnm: 'knm-tok');
        $facade = new JuControlCloudFacade(
            euClient: new MyJudoEuClient($euHttp, $tokenStore, new FakeClock()),
            comClient: new MyJudoComClient($comHttp, $tokenStore),
            tokenStore: $tokenStore,
            username: 'alice',
            password: 'secret',
            clock: new FakeClock(),
        );

        $result = $facade->pollAllDevices();
        $this->assertCount(1, $result['devices']);
        $this->assertSame('00000000', $result['devices'][0]->serialNumber);
        $this->assertNotNull($result['optisoftError']);
        $this->assertStringContainsString('8124', $result['optisoftError']);
    }

    public function testSingleReAuthRetrySucceedsAndDoesNotLoopInfinitely(): void
    {
        $euHttp = new FakeHttpClient();
        // First call returns expired token -> triggers 1 re-login -> retry succeeds
        $euHttp->enqueueJson(['status' => 'error', 'data' => 'login failed']);
        $euHttp->enqueueJson(['status' => 'ok', 'token' => 'fresh-knm-tok']);
        $euHttp->enqueueJson(['status' => 'ok', 'data' => []]);

        $tokenStore = new TokenStore(tokenKnm: 'expired-knm-tok');
        $facade = new JuControlCloudFacade(
            euClient: new MyJudoEuClient($euHttp, $tokenStore, new FakeClock()),
            comClient: new MyJudoComClient(new FakeHttpClient(), $tokenStore),
            tokenStore: $tokenStore,
            username: 'alice',
            password: 'secret',
            clock: new FakeClock(),
        );

        $devices = $facade->listDevices();
        $this->assertSame([], $devices);
        $this->assertSame('fresh-knm-tok', $tokenStore->getTokenKnm());
        $this->assertCount(3, $euHttp->requests);

        // Persistent auth failure fails cleanly after 1 re-login without looping
        $euHttp->enqueueJson(['status' => 'error', 'data' => 'login failed']);
        $euHttp->enqueueJson(['status' => 'ok', 'token' => 'still-bad-tok']);
        $euHttp->enqueueJson(['status' => 'error', 'data' => 'login failed']);

        $this->expectException(AuthExpiredException::class);
        $facade->listDevices();
    }

    public function testCommandsApplyK1K2K5K7K8RmwAndRejectRegenerationFalse(): void
    {
        $euHttp = new FakeHttpClient();
        for ($i = 0; $i < 10; $i++) {
            $euHttp->enqueueJson(['status' => 'ok']);
        }

        $clock = new FakeClock(1766060400);
        $tokenStore = new TokenStore(tokenKnm: 'knm-tok');
        $facade = new JuControlCloudFacade(
            euClient: new MyJudoEuClient($euHttp, $tokenStore, $clock),
            comClient: new MyJudoComClient(new FakeHttpClient(), $tokenStore),
            tokenStore: $tokenStore,
            username: 'alice',
            password: 'secret',
            clock: $clock,
        );

        // start_regeneration(false) => clean failure
        $regenFalse = $facade->executeCommand('SN1', '0x33', 'start_regeneration', false);
        $this->assertFalse($regenFalse->ok);
        $this->assertSame('not_supported', $regenFalse->errorCode);

        // K1: set_hardness_normal(12) => index=60&data=c&action=normal
        $r1 = $facade->executeCommand('SN1', '0x33', 'set_hardness_normal', 12);
        $this->assertTrue($r1->ok);
        $this->assertStringContainsString('index=60&data=c&role=customer&action=normal', $euHttp->requests[0]->url);

        // K2 + K8: set_active_scene(0, hardness=12) => index=201&data=c repeated once after 5000 ms
        $r2 = $facade->executeCommand('SN1', '0x33', 'set_active_scene', WaterScene::Normal->value, ['hardness' => 12]);
        $this->assertTrue($r2->ok);
        $this->assertStringContainsString('index=201&data=c', $euHttp->requests[1]->url);
        $this->assertStringContainsString('index=201&data=c', $euHttp->requests[2]->url);
        $this->assertSame([5000], $clock->sleepsMs);

        // K5: set_holiday_active(true, Mode2) => index=77&data=5, sleep 3500 ms, index=77&data=
        $r3 = $facade->executeCommand('SN1', '0x33', 'set_holiday_active', true, ['holidayMode' => HolidayMode::Mode2->value]);
        $this->assertTrue($r3->ok);
        $this->assertStringContainsString('index=77&data=5', $euHttp->requests[3]->url);
        $this->assertStringContainsString('index=77&data=&', $euHttp->requests[4]->url);
        $this->assertSame([5000, 3500], $clock->sleepsMs);

        // RMW holiday mode preserving bits 5..7 (0b11100010 -> Mode3 => 0xE8)
        $r4 = $facade->executeCommand('SN1', '0x33', 'set_holiday_mode', HolidayMode::ShutOff->value, ['currentByte18' => 0b11100010]);
        $this->assertTrue($r4->ok);
        $this->assertStringContainsString('index=77&data=e8', $euHttp->requests[5]->url);

        // K7: set_sleep_mode_duration(10) => index=171&data=a
        $r5 = $facade->executeCommand('SN1', '0x33', 'set_sleep_mode_duration', 10);
        $this->assertTrue($r5->ok);
        $this->assertStringContainsString('index=171&data=a', $euHttp->requests[6]->url);

        // F4: set_salt_stock(25000) => index=94&data=a861
        $r6 = $facade->executeCommand('SN1', '0x33', 'set_salt_stock', 25000);
        $this->assertTrue($r6->ok);
        $this->assertStringContainsString('index=94&data=a861', $euHttp->requests[7]->url);
    }

    public function testDiagnosticReportAndLogsNeverExposeSecretsOrPlainSerial(): void
    {
        $safeFixture = $this->loadJsonFixture('isoft_safe_plus_get_device_data.json');
        $safeFixture['data'][0]['serialnumber'] = 'SECRET-SN-987654';

        $euHttp = new FakeHttpClient();
        $euHttp->enqueueJson(['status' => 'ok', 'token' => 'secret-knm-token-xyz']);
        $euHttp->enqueueJson($safeFixture);

        $logs = [];
        $logger = static function (string $topic, string $msg) use (&$logs): void {
            $logs[] = "$topic: $msg";
        };

        $tokenStore = new TokenStore();
        $facade = new JuControlCloudFacade(
            euClient: new MyJudoEuClient($euHttp, $tokenStore, new FakeClock(), logger: $logger),
            comClient: new MyJudoComClient(new FakeHttpClient(), $tokenStore, logger: $logger),
            tokenStore: $tokenStore,
            username: 'alice.secret@example.test',
            password: 'UltraSecretPassword99',
            clock: new FakeClock(),
            logger: $logger,
        );

        $poll = $facade->pollAllDevices();
        $reportJson = json_encode($facade->buildDiagnosticReport($poll['devices']), JSON_THROW_ON_ERROR);
        $logsText = implode("\n", $logs);

        $this->assertStringNotContainsString('UltraSecretPassword99', $logsText);
        $this->assertStringNotContainsString('secret-knm-token-xyz', $logsText);

        $this->assertStringNotContainsString('alice.secret@example.test', $reportJson);
        $this->assertStringNotContainsString('UltraSecretPassword99', $reportJson);
        $this->assertStringNotContainsString('secret-knm-token-xyz', $reportJson);
        $this->assertStringNotContainsString('SECRET-SN-987654', $reportJson);
        $this->assertStringContainsString('serialHash', $reportJson);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJsonFixture(string $filename): array
    {
        $raw = file_get_contents(dirname(__DIR__, 3) . '/fixtures/' . $filename);
        $this->assertNotFalse($raw);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
