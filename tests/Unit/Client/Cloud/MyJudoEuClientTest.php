<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Client\Cloud;

use InvalidArgumentException;
use JuControl\Client\Cloud\AuthExpiredException;
use JuControl\Client\Cloud\MyJudoEuClient;
use JuControl\Client\Cloud\TokenStore;
use JuControl\Domain\WaterScene;
use PHPUnit\Framework\TestCase;

final class MyJudoEuClientTest extends TestCase
{
    public function testLoginStoresTokenRotatesOnSubsequentResponsesAndSanitizesLogs(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => 'initial-token-123']);
        $http->enqueueJson(['status' => 'ok', 'token' => 'rotated-token-456', 'data' => []]);

        $rotatedEvents = [];
        $tokenStore = new TokenStore(onChange: static function (TokenStore $store) use (&$rotatedEvents): void {
            $rotatedEvents[] = $store->getTokenKnm();
        });

        $logs = [];
        $client = new MyJudoEuClient(
            httpClient: $http,
            tokenStore: $tokenStore,
            clock: new FakeClock(),
            logger: static function (string $topic, string $msg) use (&$logs): void {
                $logs[] = "$topic: $msg";
            },
        );

        $token = $client->login('alice', 'SuperSecretPw!');
        $this->assertSame('initial-token-123', $token);

        $client->getDeviceData();
        $this->assertSame('rotated-token-456', $tokenStore->getTokenKnm());
        $this->assertSame(['initial-token-123', 'rotated-token-456'], $rotatedEvents);

        $joinedLogs = implode("\n", $logs);
        $this->assertStringNotContainsString('SuperSecretPw!', $joinedLogs);
        $this->assertStringNotContainsString(md5('SuperSecretPw!'), $joinedLogs);
        $this->assertStringNotContainsString('initial-token-123', $joinedLogs);
    }

    public function testFieldNameEncapsulationBetweenWriteDataCheckUpdateAndChartData(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok', 'data' => ['available' => false]]);
        $http->enqueueJson(['status' => 'ok', 'data' => '0000000000000000']);
        $http->enqueueJson(['status' => 'ok']);

        $client = new MyJudoEuClient($http, new TokenStore(tokenKnm: 'tok'), new FakeClock());

        $client->writeData('SN123', '0x33', '0x1', 60, 'c', ['action' => 'normal']);
        $client->checkUpdate('SN123', '0x33');
        $client->getChartData('SN123', 'day', '18122026');
        $client->setWaterSceneHardness('SN123', WaterScene::Shower, 4);

        $this->assertStringContainsString('serial_number=SN123', $http->requests[0]->url);
        $this->assertStringNotContainsString('&&', $http->requests[0]->url);
        $this->assertStringContainsString('serial_number=SN123', $http->requests[1]->url);
        $this->assertStringContainsString('serialnumber=SN123', $http->requests[2]->url);
        $this->assertStringContainsString('serialnumber=SN123', $http->requests[3]->url);
    }

    public function testGetChartDataHandlesRequestedRetriesAndPendingFailure(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 3) . '/fixtures/myjudo-eu-get-chart-data-day.json');
        $this->assertNotFalse($raw);
        /** @var array<string, mixed> $fixture */
        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'requested']);
        $http->enqueueJson(['status' => 'requested']);
        $http->enqueueJson($fixture['response']);

        $clock = new FakeClock();
        $client = new MyJudoEuClient($http, new TokenStore(tokenKnm: 'tok'), $clock);

        $result = $client->getChartData('SN123', 'day', '18122026');
        $this->assertTrue($result->ok);
        $this->assertSame($fixture['_expected_decoded']['values'], $result->updatedState['values']);
        $this->assertSame(391, $result->updatedState['total']);
        $this->assertSame([2000, 2000], $clock->sleepsMs);

        // Exhausting all 4 retries returns data_pending failure
        $http2 = new FakeHttpClient();
        for ($i = 0; $i < 5; $i++) {
            $http2->enqueueJson(['status' => 'requested']);
        }
        $clock2 = new FakeClock();
        $client2 = new MyJudoEuClient($http2, new TokenStore(tokenKnm: 'tok'), $clock2);
        $pending = $client2->getChartData('SN123', 'day', '18122026');

        $this->assertFalse($pending->ok);
        $this->assertSame('data_pending', $pending->errorCode);
        $this->assertSame([2000, 2000, 2000, 2000], $clock2->sleepsMs);
    }

    public function testErrorMessagesCheckUpdateNewWriteCommandsAndBlockedIndex1000(): void
    {
        $rawCheck = file_get_contents(dirname(__DIR__, 3) . '/fixtures/myjudo-eu-check-update.json');
        $this->assertNotFalse($rawCheck);
        /** @var array<string, mixed> $checkFixture */
        $checkFixture = json_decode($rawCheck, true, 512, JSON_THROW_ON_ERROR);

        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'data' => [['id' => '1', 'type' => 28]]]);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson($checkFixture['response']);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok']);

        $client = new MyJudoEuClient($http, new TokenStore(tokenKnm: 'tok'), new FakeClock());

        $errors = $client->getErrorMessages();
        $this->assertCount(1, $errors);
        $this->assertTrue($client->confirmErrorMessage('1'));

        $update = $client->checkUpdate('SN123', '0x33');
        $this->assertFalse($update['available']);
        $this->assertNull($update['version']);

        $client->writeSaltStock('SN123', '0x33', '0x1', 25000);
        $client->startBatteryTest('SN123', '0x33', '0x1');
        $client->startMicroLeakTest('SN123', '0x33', '0x1');

        $this->assertStringContainsString('index=94&data=a861', $http->requests[3]->url);
        $this->assertStringContainsString('index=93&data=1', $http->requests[4]->url);
        $this->assertStringContainsString('index=115&data=', $http->requests[5]->url);

        $this->expectException(InvalidArgumentException::class);
        $client->writeData('SN123', '0x33', '0x1', 1000, '3.20');
    }

    public function testLoginFailedThrowsAuthExpiredException(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'error', 'data' => 'login failed']);

        $client = new MyJudoEuClient($http, new TokenStore(tokenKnm: 'expired'), new FakeClock());

        $this->expectException(AuthExpiredException::class);
        $client->getDeviceData();
    }

    public function testSyncJudoDeviceEncodesDevicesPayload(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok']);

        $client = new MyJudoEuClient($http, new TokenStore(tokenKnm: 'tok'), new FakeClock());
        $client->syncJudoDevice([['serial number' => '00000001', 'wtuType' => 'i-soft plus']]);

        $this->assertStringContainsString('command=sync_judo_device', $http->requests[0]->url);
        $this->assertStringContainsString('00000001', $http->requests[0]->url);
    }
}
