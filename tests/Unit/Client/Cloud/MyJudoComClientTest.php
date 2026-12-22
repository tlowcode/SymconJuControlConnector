<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Client\Cloud;

use JuControl\Client\Cloud\AuthExpiredException;
use JuControl\Client\Cloud\MyJudoComClient;
use JuControl\Client\Cloud\TokenStore;
use JuControl\Domain\HolidayMode;
use PHPUnit\Framework\TestCase;

final class MyJudoComClientTest extends TestCase
{
    public function testLoginShowConnectCombinedDataAndF15Endpoints(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'ok', 'token' => 'judo-tok-999']);
        $http->enqueueJson(['status' => 'ok', 'data' => [['serial number' => '00000001']]]);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok', 'data' => ['water total' => '100 l']]);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok']);
        $http->enqueueJson(['status' => 'ok', 'data' => []]);
        $http->enqueueJson(['status' => 'ok', 'data' => []]);
        $http->enqueueJson(['status' => 'ok', 'data' => '120']);
        $http->enqueueJson(['status' => 'ok']);

        $tokenStore = new TokenStore();
        $client = new MyJudoComClient($http, $tokenStore);

        $this->assertSame('judo-tok-999', $client->login('alice', 'secret'));
        $this->assertCount(1, $client->show());
        $client->disconnect();
        $client->connect('00000001', 'i-soft plus');
        $combined = $client->getCombinedData();
        $this->assertSame('100 l', $combined['data']['water total']);

        // F15 endpoints
        $client->setVacation(HolidayMode::Mode2);
        $client->setStandby(true);
        $client->setStandbyTime(4);
        $client->getWaterstopState();
        $client->getEventList(10, 5);
        $client->getWaterConsumption('daily');
        $client->setSaltQuantity(25000);

        $this->assertStringContainsString('command=vacation&parameter=2', $http->requests[5]->url);
        $this->assertStringContainsString('command=standby&parameter=start', $http->requests[6]->url);
        $this->assertStringContainsString('command=standby%20time&parameter=4', $http->requests[7]->url);
        $this->assertStringContainsString('command=waterstop%20state', $http->requests[8]->url);
        $this->assertStringContainsString('command=event%20list&line=10&offset=5', $http->requests[9]->url);
        $this->assertStringContainsString('command=water%20daily', $http->requests[10]->url);
        $this->assertStringContainsString('command=salt%20quantity&parameter=25000', $http->requests[11]->url);
    }

    public function testNotLoggedInThrowsAuthExpiredException(): void
    {
        $http = new FakeHttpClient();
        $http->enqueueJson(['status' => 'error', 'data' => 'not logged in']);

        $client = new MyJudoComClient($http, new TokenStore(tokenJudo: 'stale-tok'));

        $this->expectException(AuthExpiredException::class);
        $client->getCombinedData();
    }
}
