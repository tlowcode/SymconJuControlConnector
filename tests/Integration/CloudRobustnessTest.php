<?php

declare(strict_types=1);

namespace JuControl\Tests\Integration;

use JuControl\Http\HttpException;
use JuControl\Http\HttpResponse;
use JuControl\Protocol\DataFlow;
use JuControl\Tests\Stubs\SymconRuntime;
use JuControl\Tests\Stubs\TestableCloudGateway;
use JuControl\Tests\Unit\Client\Cloud\FakeClock;
use JuControl\Tests\Unit\Client\Cloud\FakeHttpClient;
use JuControlCloudGateway;
use JuControlDevice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Störungen aus dem Feldbetrieb zweier Anlagen (i-soft SAFE+ und i-soft K SAFE+):
 * - Eine K SAFE+ ist als 0x33 eingerichtet, die Cloud meldet 0x67. Mit dt=0x33 antwortet die Cloud leer.
 * - Nachts meldet die Cloud "online" und st=OK, liefert aber leere oder gekürzte Datenfelder.
 * - Einzelne Abrufe scheitern (HTTP 5xx, Timeout) und gelingen beim nächsten Mal wieder.
 */
final class CloudRobustnessTest extends TestCase
{
    private const GATEWAY_ID = 100;
    private const DEVICE_ID = 200;
    private const SERIAL = '00000000';

    private FakeHttpClient $http;
    private FakeClock $clock;
    private JuControlCloudGateway $gateway;
    private JuControlDevice $device;

    protected function setUp(): void
    {
        SymconRuntime::reset(KR_READY);
        $this->http = new FakeHttpClient();
        $this->clock = new FakeClock();

        $gateway = new TestableCloudGateway(self::GATEWAY_ID);
        SymconRuntime::registerInstance(self::GATEWAY_ID, $gateway, DataFlow::MODULE_CLOUD_GATEWAY);
        $gateway->Create();
        $gateway->injectTestDependencies($this->http, $this->clock);
        SymconRuntime::setProperty(self::GATEWAY_ID, 'Username', 'alice');
        SymconRuntime::setProperty(self::GATEWAY_ID, 'Password', 'secret');
        SymconRuntime::$attributes[self::GATEWAY_ID]['TokenKnm'] = 'knm-tok';
        $gateway->ApplyChanges();
        $this->gateway = $gateway;

        $this->device = new JuControlDevice(self::DEVICE_ID);
        SymconRuntime::registerInstance(self::DEVICE_ID, $this->device, DataFlow::MODULE_DEVICE, self::GATEWAY_ID);
        $this->device->Create();
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', self::SERIAL);
        SymconRuntime::setProperty(self::DEVICE_ID, 'DeviceType', '0x33');
        $this->device->ApplyChanges();
    }

    public function testCommandsCarryTheDeviceTypeReportedByTheCloud(): void
    {
        $this->poll($this->cloudData('0x67'));

        $this->command('Hardness_Normal', 10);

        $this->assertStringContainsString('&dt=0x67&', $this->lastUrl());
        $this->assertStringContainsString('&index=60&data=a&', $this->lastUrl());
    }

    public function testConfiguredDeviceTypeIsUsedUntilTheCloudReportedOne(): void
    {
        $this->command('Hardness_Normal', 10);

        $this->assertStringContainsString('&dt=0x33&', $this->lastUrl());
    }

    public function testDeviceTypeOfThePreviousSerialNumberIsNotUsed(): void
    {
        $this->poll($this->cloudData('0x67'));

        // Das Gateway kennt die neue Anlage noch nicht
        SymconRuntime::setProperty(self::DEVICE_ID, 'SerialNumber', '99999999');
        $this->device->ApplyChanges();
        $this->assertSame(50, $this->variable('setSaltStock')['presentation']['MAX']);

        $this->command('Hardness_Normal', 10);
        $this->assertStringContainsString('&serial_number=99999999&dt=0x33&', $this->lastUrl());
    }

    public function testSaltStockLimitFollowsTheDeviceTypeReportedByTheCloud(): void
    {
        $this->assertSame(50, $this->variable('setSaltStock')['presentation']['MAX']);

        $this->poll($this->cloudData('0x67'));

        $this->assertSame(25, $this->variable('setSaltStock')['presentation']['MAX']);

        $sent = count($this->http->requests);
        $this->device->RequestAction('setSaltStock', 40);
        $this->assertCount($sent, $this->http->requests);

        $this->command('setSaltStock', 25);
        $this->assertStringContainsString('&index=94&data=a861&', $this->lastUrl());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableData(): array
    {
        return [
            'leer' => [''],
            'gekürzt' => ['2:0000000000'],
            'kein Hex' => ['2:' . str_repeat('zz', 32)],
        ];
    }

    #[DataProvider('unusableData')]
    public function testHolidayModeKeepsMicroLeakBitsAfterUnusableRegister792(string $unusable): void
    {
        // Byte 18 = 0x60: Mikroleckage-Automatik und Schließen aktiv
        $complete = $this->withRegister792Byte18($this->cloudData(), '60');
        $this->poll($complete);

        $broken = $complete;
        $broken['data'][0]['data'][0]['data']['792']['data'] = $unusable;
        $this->poll($broken);

        $this->command('wsHolidayMode', 1);

        $this->assertStringContainsString('&index=77&data=62&', $this->lastUrl());
    }

    #[DataProvider('readModifyWriteActions')]
    public function testReadModifyWriteIsRejectedWhileRegister792IsUnknown(string $ident, mixed $value): void
    {
        $data = $this->cloudData();
        $data['data'][0]['data'][0]['data']['792']['data'] = '';
        $this->poll($data);

        $sent = count($this->http->requests);
        $this->device->RequestAction($ident, $value);

        $this->assertCount($sent, $this->http->requests, 'Ohne bekanntes Byte 18 darf nichts geschrieben werden.');
        $this->assertCount(1, $this->log(self::DEVICE_ID, KL_ERROR));
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function readModifyWriteActions(): array
    {
        return [
            'Urlaubsmodus' => ['wsHolidayMode', 1],
            'Mikroleckage' => ['microLeakAuto', true],
        ];
    }

    /**
     * @return array<string, array{string, mixed, string, string, mixed}>
     */
    public static function commandsWithRegister(): array
    {
        return [
            'Wasserstopp' => ['waterStop', true, '792', 'waterStop', true],
            'Wunschhärte' => ['Hardness_Normal', 9, '790', 'targetHardness', 9],
            'Salzvorrat' => ['setSaltStock', 45, '94', 'saltLevel', 45],
        ];
    }

    /**
     * Der letzte brauchbare Registerinhalt ist älter als das Kommando und darf dessen Ergebnis nicht überschreiben.
     */
    #[DataProvider('commandsWithRegister')]
    public function testUnusableRegisterDoesNotRevertTheResultOfACommand(
        string $ident,
        mixed $value,
        string $register,
        string $resultIdent,
        mixed $expected,
    ): void {
        $this->poll($this->cloudData());
        $this->assertNotSame($expected, $this->variable($resultIdent)['value']);
        $this->command($ident, $value);
        $this->assertSame($expected, $this->variable($resultIdent)['value']);

        $this->clock->sleepMs(60000);
        $empty = $this->cloudData();
        $empty['data'][0]['data'][0]['data'][$register]['data'] = '';
        $this->poll($empty);

        $this->assertSame($expected, $this->variable($resultIdent)['value']);
    }

    public function testSecondReadModifyWriteStartsFromTheFirstOne(): void
    {
        $before = $this->withRegister792Byte18($this->cloudData(), '00');
        $this->poll($before);

        $this->command('wsHolidayMode', 1);
        $this->assertStringContainsString('&index=77&data=2&', $this->lastUrl());

        $this->command('microLeakAuto', true);
        $this->assertStringContainsString('&index=77&data=42&', $this->lastUrl());

        // Kurz nach einem Kommando liefert die Cloud noch den alten Registerinhalt
        $this->poll($before);
        $this->command('microLeakAction', true);
        $this->assertStringContainsString('&index=77&data=62&', $this->lastUrl());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function missingRegisters(): array
    {
        return [
            'Register fehlt' => ['missing', false],
            'Register ist null' => ['null', false],
            'Registerliste ist leer' => ['empty list', false],
            'Register fehlt, vorher Abruf in der Sperrzeit' => ['missing', true],
            'Register ist null, vorher Abruf in der Sperrzeit' => ['null', true],
            'Registerliste ist leer, vorher Abruf in der Sperrzeit' => ['empty list', true],
        ];
    }

    /**
     * Angenommener Ablauf: Mitgeschnitten sind bisher nur leere und gekürzte Datenfelder, keine fehlenden Register.
     */
    #[DataProvider('missingRegisters')]
    public function testMissingRegisterDoesNotRevertTheResultOfACommand(string $kind, bool $pollDuringCooldown): void
    {
        $data = $this->cloudData();
        $this->poll($data);
        $this->command('waterStop', true);
        $this->assertTrue($this->variable('waterStop')['value']);

        $this->clock->sleepMs(10000);
        if ($pollDuringCooldown) {
            $this->poll($data);
        }

        $this->clock->sleepMs(50000);
        $incomplete = $data;
        match ($kind) {
            'missing' => $incomplete['data'][0]['data'][0]['data'] = array_diff_key($data['data'][0]['data'][0]['data'], ['792' => true]),
            'null' => $incomplete['data'][0]['data'][0]['data']['792'] = null,
            'empty list' => $incomplete['data'][0]['data'][0]['data'] = [],
        };
        $this->poll($incomplete);

        $this->assertTrue($this->variable('waterStop')['value']);
    }

    /**
     * Angenommener Ablauf: Die Mikroleckage wird in der JUDO-App eingeschaltet, kurz darauf folgen zwei Kommandos aus Symcon.
     */
    public function testChangeMadeElsewhereSurvivesCommandsDuringTheCooldown(): void
    {
        $this->poll($this->withRegister792Byte18($this->cloudData(), '00'));
        $this->command('Hardness_Normal', 9);

        $this->clock->sleepMs(10000);
        $this->poll($this->withRegister792Byte18($this->cloudData(), '60'));
        $this->command('wsHolidayMode', 1);

        $this->assertStringContainsString('&index=77&data=62&', $this->lastUrl());
    }

    public function testRegisterReceivedFirstDuringTheCooldownIsUsed(): void
    {
        $empty = $this->cloudData();
        $empty['data'][0]['data'][0]['data']['792']['data'] = '';
        $this->poll($empty);
        $this->command('Hardness_Normal', 9);

        $this->clock->sleepMs(10000);
        $this->poll($this->withRegister792Byte18($this->cloudData(), '60'));
        $this->command('wsHolidayMode', 1);

        $this->assertStringContainsString('&index=77&data=62&', $this->lastUrl());
    }

    /**
     * Ein weiteres Kommando verlängert die Sperrzeit, aber nicht die Gültigkeit des selbst geschriebenen Bytes.
     */
    public function testWrittenByteIsReplacedByTheCloudAfterItsOwnCooldown(): void
    {
        $this->poll($this->withRegister792Byte18($this->cloudData(), '00'));
        $this->command('wsHolidayMode', 1);
        $this->clock->sleepMs(15000);
        $this->command('Hardness_Normal', 9);

        $this->clock->sleepMs(10000);
        $this->poll($this->withRegister792Byte18($this->cloudData(), '62'));
        $this->command('wsHolidayMode', 0);

        $this->assertStringContainsString('&index=77&data=60&', $this->lastUrl());
    }

    /**
     * Neu angelegte Variablen bekommen ihren Wert vom Gateway, auch wenn der letzte Abruf unvollständig war.
     */
    #[DataProvider('incompletePolls')]
    public function testVariablesCreatedAfterAnIncompletePollGetTheLastKnownValue(bool $registersMissing): void
    {
        $data = $this->cloudData();
        $data['data'][0]['data'][0]['data']['9'] = ['data' => '40420f00', 'st' => 'OK'];
        $this->poll($data);
        $this->assertSame(1000000, $this->variable('softWaterTotal')['value']);

        $incomplete = $data;
        if ($registersMissing) {
            $incomplete['data'][0]['data'][0]['data'] = [];
        } else {
            $incomplete['data'][0]['data'][0]['data']['9']['data'] = '';
        }
        $this->poll($incomplete);

        foreach ([false, true] as $visible) {
            SymconRuntime::setProperty(self::DEVICE_ID, 'ShowDiagnosticVariables', $visible);
            $this->device->ApplyChanges();
        }

        $this->assertSame(1000000, $this->variable('softWaterTotal')['value']);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function incompletePolls(): array
    {
        return [
            'Datenfeld leer' => [false],
            'Registerliste leer' => [true],
        ];
    }

    public function testEmptyRegistersKeepAllValues(): void
    {
        $complete = $this->cloudData();
        $this->poll($complete);
        $before = array_column(SymconRuntime::$variables[self::DEVICE_ID], 'value', 'name');
        $capabilities = SymconRuntime::$attributes[self::DEVICE_ID]['KnownCapabilities'];

        $empty = $complete;
        foreach ($empty['data'][0]['data'][0]['data'] as $key => $register) {
            if (is_array($register)) {
                $empty['data'][0]['data'][0]['data'][$key]['data'] = '';
            }
        }
        $this->poll($empty);

        $this->assertSame($before, array_column(SymconRuntime::$variables[self::DEVICE_ID], 'value', 'name'));
        $this->assertSame($capabilities, SymconRuntime::$attributes[self::DEVICE_ID]['KnownCapabilities']);
    }

    public function testGarbageInOneRegisterDoesNotAbortThePoll(): void
    {
        $this->poll($this->cloudData());
        $garbage = $this->cloudData();
        $garbage['data'][0]['data'][0]['data']['3']['data'] = 'zzzzzzzz';
        $garbage['data'][0]['data'][0]['data']['8']['data'] = '50420f00';

        $this->poll($garbage);

        $this->assertSame('305419896', $this->variable('deviceID')['value']);
        $this->assertSame(1000016, $this->variable('totalWater')['value']);
    }

    /**
     * Ohne leeres disable_time beendet die Anlage die Szene zwar, die Cloud meldet sie aber bis zum Ablauf weiter.
     */
    public function testEndingASceneClearsItsTimerInTheCloud(): void
    {
        $this->poll($this->cloudData());

        $this->command('activeScene', 0);
        $this->http->enqueueJson(['status' => 'ok']);
        $this->clock->sleepMs(6000);
        $this->gateway->ProcessFollowUps();

        $writes = array_slice($this->http->requests, -2);
        $this->assertCount(2, $writes);
        foreach ($writes as $request) {
            parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);
            $this->assertSame('201', $query['index'] ?? null);
            $this->assertSame('normal', $query['action'] ?? null);
            $this->assertSame('', $query['sleeptime'] ?? null);
            $this->assertSame('', $query['disable_time'] ?? null);
        }
    }

    public function testFailedCommandIsLoggedWithItsCause(): void
    {
        $this->poll($this->cloudData());

        $this->http->enqueueJson([], 503);
        $this->device->RequestAction('waterStop', true);

        $errors = $this->log(self::DEVICE_ID, KL_ERROR);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('waterStop', $errors[0]);
        $this->assertStringContainsString('HTTP 503', $errors[0]);
        $this->assertFalse($this->variable('waterStop')['value']);
    }

    public function testFailedFollowUpCommandIsLogged(): void
    {
        $this->poll($this->withRegister792Byte18($this->cloudData(), '02'));
        $this->command('holiday', true);

        $this->http->enqueueJson([], 503);
        $this->clock->sleepMs(4000);
        $this->gateway->ProcessFollowUps();

        $errors = $this->log(self::GATEWAY_ID, KL_ERROR);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('index=77', $errors[0]);
        $this->assertStringContainsString('HTTP 503', $errors[0]);
    }

    public function testEmptyCloudResponseToACommandIsLogged(): void
    {
        $this->poll($this->cloudData());

        $this->http->enqueue(new HttpResponse(statusCode: 200, headers: [], body: '', durationMs: 5.0));
        $this->device->RequestAction('Hardness_Normal', 9);

        $this->assertCount(1, $this->log(self::DEVICE_ID, KL_ERROR));
        $this->assertSame(6, $this->variable('Hardness_Normal')['value']);
    }

    public function testRejectedValueIsLogged(): void
    {
        $this->device->RequestAction('wsMaxWaterFlow', 6000);

        $this->assertCount(1, $this->log(self::DEVICE_ID, KL_WARNING));
    }

    public function testSingleDropoutsChangeNeitherStatusNorLog(): void
    {
        $this->poll($this->cloudData());

        $this->http->enqueueJson([], 503);
        $this->assertFalse($this->gateway->Poll());
        $this->http->enqueue(new HttpException('Connection timed out', 28, 10000.0, 'https://www.myjudo.eu/'));
        $this->assertFalse($this->gateway->Poll());

        $this->assertSame(102, SymconRuntime::$instanceStatus[self::GATEWAY_ID]);
        $this->assertSame(102, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
        $this->assertSame(60000, SymconRuntime::$timers[self::GATEWAY_ID]['PollTimer']['interval']);

        $this->poll($this->cloudData());
        $this->assertSame([], $this->log(self::GATEWAY_ID));
    }

    public function testPersistentOutageIsReportedOnceAndRecoveryOnce(): void
    {
        $this->poll($this->cloudData());

        for ($i = 0; $i < 5; $i++) {
            $this->http->enqueueJson([], 503);
            $this->assertFalse($this->gateway->Poll());
            $this->clock->sleepMs(60000);
        }

        $this->assertSame(JuControlCloudGateway::STATUS_CLOUD_UNREACHABLE, SymconRuntime::$instanceStatus[self::GATEWAY_ID]);
        $this->assertSame(207, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
        $this->assertGreaterThan(60000, SymconRuntime::$timers[self::GATEWAY_ID]['PollTimer']['interval']);
        $warnings = $this->log(self::GATEWAY_ID, KL_WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('HTTP 503', $warnings[0]);

        $this->poll($this->cloudData());
        $this->poll($this->cloudData());

        $this->assertSame(102, SymconRuntime::$instanceStatus[self::GATEWAY_ID]);
        $this->assertSame(102, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
        $notices = $this->log(self::GATEWAY_ID, KL_NOTIFY);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('5 minutes', $notices[0]);
    }

    public function testSavingTheGatewayDuringAnOutageDoesNotHideIt(): void
    {
        $this->poll($this->cloudData());
        for ($i = 0; $i < 3; $i++) {
            $this->http->enqueueJson([], 503);
            $this->assertFalse($this->gateway->Poll());
        }

        $this->gateway->ApplyChanges();
        $this->http->enqueueJson([], 503);
        $this->assertFalse($this->gateway->Poll());

        $this->assertSame(JuControlCloudGateway::STATUS_CLOUD_UNREACHABLE, SymconRuntime::$instanceStatus[self::GATEWAY_ID]);
        $this->assertSame(207, SymconRuntime::$instanceStatus[self::DEVICE_ID]);
        $this->assertCount(1, $this->log(self::GATEWAY_ID, KL_WARNING));
    }

    public function testRejectedLoginIsReportedImmediately(): void
    {
        $this->poll($this->cloudData());

        $this->http->enqueueJson(['status' => 'error', 'data' => 'invalid token']);
        $this->http->enqueueJson(['status' => 'error', 'data' => 'login failed']);
        $this->assertFalse($this->gateway->Poll());

        $this->assertSame(JuControlCloudGateway::STATUS_AUTH_FAILED, SymconRuntime::$instanceStatus[self::GATEWAY_ID]);
        $this->assertCount(1, $this->log(self::GATEWAY_ID, KL_WARNING));
    }

    /**
     * @param array<string, mixed> $response
     */
    private function poll(array $response): void
    {
        $this->http->enqueueJson($response);
        $this->assertTrue($this->gateway->Poll());
    }

    private function command(string $ident, mixed $value): void
    {
        $this->http->enqueueJson(['status' => 'ok']);
        $this->device->RequestAction($ident, $value);
    }

    private function lastUrl(): string
    {
        $last = end($this->http->requests);
        $this->assertNotFalse($last);

        return $last->url;
    }

    /**
     * @return array<string, mixed>
     */
    private function variable(string $ident): array
    {
        return SymconRuntime::$variables[self::DEVICE_ID][$ident];
    }

    /**
     * @return list<string>
     */
    private function log(int $instanceId, ?int $type = null): array
    {
        $messages = [];
        foreach (SymconRuntime::$moduleLog as $entry) {
            if ($entry['id'] === $instanceId && ($type === null || $entry['type'] === $type)) {
                $messages[] = $entry['message'];
            }
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private function cloudData(string $deviceType = '0x33'): array
    {
        $raw = file_get_contents(dirname(__DIR__) . '/fixtures/isoft_safe_plus_get_device_data.json');
        $this->assertNotFalse($raw);

        /** @var array<string, mixed> $data */
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $data['data'][0]['data'][0]['dt'] = $deviceType;

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withRegister792Byte18(array $data, string $hex): array
    {
        $register = $data['data'][0]['data'][0]['data']['792']['data'];
        $data['data'][0]['data'][0]['data']['792']['data'] = substr_replace($register, $hex, 2 + 18 * 2, 2);

        return $data;
    }
}
