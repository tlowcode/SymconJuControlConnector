<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Codec;

use InvalidArgumentException;
use JuControl\Codec\ISoftSafeCodec;
use JuControl\Domain\DeviceCapability;
use JuControl\Domain\HolidayMode;
use JuControl\Domain\TransportType;
use JuControl\Domain\WaterScene;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ISoftSafeCodecTest extends TestCase
{
    public function testDecodeWebappDemoGoldenFixture(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/fixtures/webapp-demo-isoft-safe-get-device-data.json');
        $this->assertNotFalse($raw);

        /** @var array<string, mixed> $fixture */
        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $deviceObject = $fixture['response']['data'][0];

        $codec = new ISoftSafeCodec();
        $now = 1766060400; // 2025-12-18 12:20:00 UTC
        $state = $codec->decode($deviceObject, null, $now);

        $this->assertSame(TransportType::CloudKnm, $state->transport);
        $this->assertTrue($state->online);
        $this->assertSame('0x33', $state->deviceType);
        $this->assertSame('i-soft safe', $state->get('deviceType'));

        // Exact matches against _expected_decoded_per_js
        $this->assertSame('2.09', $state->get('swVersion'));
        $this->assertSame('5.10', $state->get('hwVersion'));
        $this->assertSame('171727', $state->get('deviceID'));
        $this->assertSame('499:23:9', $state->get('operatingTime'));
        $this->assertSame(11999, $state->get('operatingHours'));
        $this->assertSame(1555684946, $state->get('initDate'));
        $this->assertSame(1555684946, $state->get('InstallationDate'));

        $this->assertSame(233, $state->get('nextService'));
        $this->assertSame(0, $state->get('totalService'));
        $this->assertSame(1, $state->get('requestedServices'));

        $this->assertSame(88725, $state->get('totalWater'));
        $this->assertSame(62098, $state->get('softWaterTotal'));
        $this->assertSame(0, $state->get('hardnessUnit'));

        // Register 93 UPS status & voltage (K13)
        $this->assertSame(100, $state->get('batteryState'));
        $this->assertSame(18.4, $state->get('batteryVoltage'));
        $this->assertTrue($state->get('upsModulePresent'));
        $this->assertTrue($state->get('ups24vOk'));
        $this->assertFalse($state->get('upsOnBattery'));
        $this->assertTrue($state->get('upsRelayActive'));
        $this->assertFalse($state->get('upsLowBattery'));
        $this->assertTrue($state->get('hasEmergencySupply'));
        $this->assertTrue($state->hasCapability(DeviceCapability::EmergencySupply));

        // Register 94 Salt (K10: 20875 g -> 42% of 50 kg tank)
        $this->assertSame(20875, $state->get('saltGrams'));
        $this->assertSame(21, $state->get('saltLevel'));
        $this->assertSame(42, $state->get('rangeSaltPercent'));
        $this->assertSame(92, $state->get('rangeSaltDays'));

        // Register 790 (K3: 790[26] = 29 -> int(29/2)+2 = 16)
        $this->assertSame(8, $state->get('targetHardness'));
        $this->assertSame(29, $state->get('rawHardness'));
        $this->assertSame(16.0, $state->get('inputHardness'));
        $this->assertSame(0, $state->get('currentFlow'));

        // Register 791
        $this->assertFalse($state->get('Regeneration'));
        $this->assertSame(517, $state->get('totalRegeneration'));

        // Register 792 (K4: holiday active from byte 0 bit 0)
        $this->assertFalse($state->get('waterStop'));
        $this->assertFalse($state->get('holiday'));
        $this->assertFalse($state->get('holidayActive'));
        $this->assertFalse($state->get('sleepMode'));
        $this->assertSame(0, $state->get('wsHolidayMode'));
        $this->assertSame(2, $state->get('wsSleepModeDuration'));
        $this->assertSame(2000, $state->get('wsMaxWaterFlow'));
        $this->assertSame(1000, $state->get('wsMaxQuantity'));
        $this->assertSame(50, $state->get('wsMaxPeriodOfUse'));

        // Water scenes (including hex "A" => 10)
        $this->assertSame(WaterScene::Normal->value, $state->get('activeScene'));
        $this->assertSame(8, $state->get('Hardness_Normal'));
        $this->assertSame(10, $state->get('Hardness_Watering'));
        $this->assertSame('none', $state->get('leakageReason'));
        $this->assertSame([], $state->get('activeWarnings'));
    }

    public function testDecodeRealHardwareDiagnosticFixture(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/fixtures/real-isoft-safe-0x33-diagnostic.json');
        $this->assertNotFalse($raw);

        /** @var array<string, mixed> $fixture */
        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $deviceObject = $fixture['data'][0];

        $codec = new ISoftSafeCodec();
        $now = 1766060400; // 2025-12-18 12:20:00 UTC
        $state = $codec->decode($deviceObject, null, $now);

        $this->assertSame(TransportType::CloudKnm, $state->transport);
        $this->assertTrue($state->online);
        $this->assertSame('0x33', $state->deviceType);
        $this->assertSame('i-soft safe', $state->get('deviceType'));

        // Identification, versions, counters
        $this->assertSame('2.09', $state->get('swVersion'));
        $this->assertSame('5.10', $state->get('hwVersion'));
        $this->assertSame('208223', $state->get('deviceID'));
        $this->assertSame('2196:4:56', $state->get('operatingTime'));
        $this->assertSame(52708, $state->get('operatingHours'));
        $this->assertSame(1607872570, $state->get('initDate'));
        $this->assertSame(1607872570, $state->get('InstallationDate'));

        $this->assertSame(0, $state->get('nextService'));
        $this->assertSame(2, $state->get('totalService'));
        $this->assertSame(3, $state->get('requestedServices'));

        $this->assertSame(884594, $state->get('totalWater'));
        $this->assertSame(473619, $state->get('softWaterTotal'));
        $this->assertSame(0, $state->get('deviceLanguage'));
        $this->assertSame(0, $state->get('hardnessUnit'));

        // Register 93: UPS / Emergency supply
        $this->assertSame(0x0B, $state->get('upsStatus'));
        $this->assertTrue($state->get('upsModulePresent'));
        $this->assertTrue($state->get('ups24vOk'));
        $this->assertFalse($state->get('upsOnBattery'));
        $this->assertTrue($state->get('upsRelayActive'));
        $this->assertSame(25, $state->get('batteryState'));
        $this->assertSame(14.9, $state->get('batteryVoltage'));
        $this->assertTrue($state->get('hasEmergencySupply'));
        $this->assertTrue($state->hasCapability(DeviceCapability::EmergencySupply));

        // Register 94: Salt (12750 g -> 13 kg, 26% of 50 kg tank, 85 days)
        $this->assertSame(12750, $state->get('saltGrams'));
        $this->assertSame(13, $state->get('saltLevel'));
        $this->assertSame(26, $state->get('rangeSaltPercent'));
        $this->assertSame(85, $state->get('rangeSaltDays'));

        // Register 790: Hardness, flow, model-2019 bit (byte 1 = 0x03 -> bit 1 = 1, bit 6 = 0)
        $this->assertFalse($state->get('isModel2019'));
        $this->assertSame(6, $state->get('targetHardness'));
        $this->assertSame(13, $state->get('rawHardness'));
        $this->assertSame(9.0, $state->get('inputHardness'));
        $this->assertSame(0, $state->get('currentFlow'));

        // Register 791: Regeneration
        $this->assertFalse($state->get('Regeneration'));
        $this->assertSame(1200, $state->get('totalRegeneration'));

        // Register 792: Waterstop, holiday, sleep, limits, micro-leakage (byte 18 = 0x40 -> bit 6 auto)
        $this->assertFalse($state->get('waterStop'));
        $this->assertFalse($state->get('holiday'));
        $this->assertFalse($state->get('holidayActive'));
        $this->assertSame(HolidayMode::None->value, $state->get('wsHolidayMode'));
        $this->assertFalse($state->get('sleepMode'));
        $this->assertSame(0, $state->get('sleepRemainingHours'));
        $this->assertSame(3, $state->get('wsSleepModeDuration'));
        $this->assertSame(4000, $state->get('wsMaxWaterFlow'));
        $this->assertSame(800, $state->get('wsMaxQuantity'));
        $this->assertSame(60, $state->get('wsMaxPeriodOfUse'));
        $this->assertTrue($state->get('microLeakAuto'));
        $this->assertFalse($state->get('microLeakAction'));
        $this->assertFalse($state->get('leakageProtectionDisabled'));
        $this->assertFalse($state->get('microLeakTestActive'));
        $this->assertFalse($state->get('microLeakDetected'));
    }

    public function testK4HolidayConfiguredDoesNotSetHolidayActiveWhenBit0IsZero(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/fixtures/isoft_safe_plus_get_device_data.json');
        $this->assertNotFalse($raw);

        /** @var array<string, mixed> $fixture */
        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $deviceObject = $fixture['data'][0];

        $codec = new ISoftSafeCodec();
        $state = $codec->decode($deviceObject, null, 1766060400);

        // In fixture: 792 byte 18 = 0x02 (Mode1 configured), byte 0 = 0x00 (not active)
        $this->assertSame(HolidayMode::Mode1->value, $state->get('wsHolidayMode'));
        $this->assertFalse($state->get('holiday'));
        $this->assertFalse($state->get('holidayActive'));
    }

    public function testK10SaltPercentageUses25KgTankForKSafePlus(): void
    {
        $deviceObject = [
            'serialnumber' => '11112222',
            'status' => 'online',
            'data' => [[
                'dt' => '0x42',
                'data' => [
                    '94' => ['data' => '8B515C00'], // 20875 g -> 84% of 25 kg
                ],
            ]],
        ];

        $state = (new ISoftSafeCodec())->decode($deviceObject);
        $this->assertSame('i-soft K SAFE+', $state->get('deviceType'));
        $this->assertSame(84, $state->get('rangeSaltPercent'));
    }

    /**
     * Die Web-App rundet auf volle 5 kg auf. Bis zum leeren Behälter bliebe der Füllstand damit bei 10 bzw. 20 %.
     *
     * @return array<string, array{string, int, int}>
     */
    public static function saltPercentages(): array
    {
        return [
            'SAFE+ leer' => ['0x33', 0, 0],
            'SAFE+ 1 kg' => ['0x33', 1000, 2],
            'SAFE+ 5 kg' => ['0x33', 5000, 10],
            'SAFE+ 15,5 kg' => ['0x33', 15500, 31],
            'K SAFE+ 1 kg' => ['0x67', 1000, 4],
            'K SAFE+ 21,5 kg' => ['0x67', 21500, 86],
            'K SAFE+ Rest plus voller Sack' => ['0x67', 30000, 100],
        ];
    }

    #[DataProvider('saltPercentages')]
    public function testSaltPercentageIsNotRoundedToFiveKilograms(string $deviceType, int $grams, int $expected): void
    {
        $state = (new ISoftSafeCodec())->decode([
            'serialnumber' => '11112222',
            'status' => 'online',
            'data' => [[
                'dt' => $deviceType,
                'data' => ['94' => ['data' => strtoupper(bin2hex(pack('vv', $grams, 92)))]],
            ]],
        ]);

        $this->assertSame($expected, $state->get('rangeSaltPercent'));
    }

    public function testErrorsDecodeLeakageReasonPickingSmallestCode(): void
    {
        $deviceObject = [
            'serialnumber' => '11112222',
            'status' => 'online',
            'errors' => [
                ['id' => 'e1', 'type' => 28, 'ts' => 1766060000, 'param' => ''],
                ['id' => 'e2', 'type' => 24, 'ts' => 1766060100, 'param' => ''],
                ['id' => 'e3', 'type' => 21, 'ts' => 1766060200, 'param' => '1'],
            ],
            'data' => [[
                'dt' => '0x33',
                'data' => ['df' => 15],
            ]],
        ];

        $state = (new ISoftSafeCodec())->decode($deviceObject);
        $this->assertSame(21, $state->get('leakageReasonCode'));
        $this->assertSame('max_quantity', $state->get('leakageReason'));
        $this->assertCount(3, $state->get('activeWarnings'));
        $this->assertTrue($state->get('dataStale'));
    }

    public function testActiveWaterSceneOverridesTargetHardnessAndMergePreservesMissingRegisters(): void
    {
        $now = 1766060400;
        $codec = new ISoftSafeCodec();

        $first = $codec->decode([
            'serialnumber' => '11112222',
            'status' => 'online',
            'waterscene' => 'shower',
            'disable_time' => (string) ($now + 1800),
            'hardness_shower' => '4',
            'data' => [[
                'dt' => '0x33',
                'data' => [
                    '8' => ['data' => '955A0100'],
                    '790' => ['data' => '0:00000000000000000800000000000000000000000000000000001C0000000000'],
                ],
            ]],
        ], null, $now);

        $this->assertSame(4, $first->get('targetHardness'));
        $this->assertSame(30, $first->get('remainingTime'));
        $this->assertSame(88725, $first->get('totalWater'));

        // Partial update without register 8 keeps the raw register, but does not report its old value as current
        $second = $codec->decode([
            'serialnumber' => '11112222',
            'status' => 'online',
            'data' => [[
                'dt' => '0x33',
                'data' => [
                    '8' => null,
                ],
            ]],
        ], $first->rawRegisters, $now + 60);

        $this->assertNull($second->get('totalWater'));
        $this->assertSame(['data' => '955A0100'], $second->rawRegisters['8'] ?? null);
    }

    public function testDefensiveParsingHandlesMissingAndMalformedRegisters(): void
    {
        $state = (new ISoftSafeCodec())->decode([
            'serialnumber' => 'bad',
            'status' => 'offline',
            'data' => [[
                'dt' => '0x33',
                'data' => [
                    '1' => ['data' => 'ZZ'],
                    '790' => ['data' => '0:12'],
                    '791' => null,
                    '792' => ['data' => ''],
                ],
            ]],
        ]);

        $this->assertFalse($state->online);
        $this->assertNull($state->get('swVersion'));
        $this->assertNull($state->get('targetHardness'));
    }

    public function testWriteEncodersApplyK1K2K5K7AndPreserveBits(): void
    {
        // K1 / K2: hex encoding for hardness
        $this->assertSame('6', ISoftSafeCodec::encodeHardnessHex(6));
        $this->assertSame('c', ISoftSafeCodec::encodeHardnessHex(12));
        $this->assertSame('12', ISoftSafeCodec::encodeHardnessHex(18));

        // K7: hex encoding for sleep hours (10 => 'a')
        $this->assertSame('2', ISoftSafeCodec::encodeSleepHoursHex(2));
        $this->assertSame('a', ISoftSafeCodec::encodeSleepHoursHex(10));

        // K5: two-step holiday start sequence
        $this->assertSame(['3', ''], ISoftSafeCodec::encodeHolidayStartSequence(HolidayMode::Mode1));
        $this->assertSame(['5', ''], ISoftSafeCodec::encodeHolidayStartSequence(HolidayMode::Mode2));
        $this->assertSame(['9', ''], ISoftSafeCodec::encodeHolidayStartSequence(HolidayMode::ShutOff));

        // RMW on 792/18: preserve bits 5, 6, 7 while switching holiday mode bits 1..3
        $byte18WithMicroLeakAndDisable = 0b11100010; // bits 7,6,5 + Mode1 (bit 1)
        $this->assertSame('e4', ISoftSafeCodec::encodeHolidayModeRmw($byte18WithMicroLeakAndDisable, HolidayMode::Mode2));
        $this->assertSame('e8', ISoftSafeCodec::encodeHolidayModeRmw($byte18WithMicroLeakAndDisable, HolidayMode::ShutOff));
        $this->assertSame('e0', ISoftSafeCodec::encodeHolidayModeRmw($byte18WithMicroLeakAndDisable, HolidayMode::None));

        // RMW micro-leakage preserves holiday bits 1..3
        $this->assertSame('62', ISoftSafeCodec::encodeMicroLeakConfigRmw(0b00000010, true, true));

        // Salt grams uint16 LE (25000 g = 0x61A8 -> 'a861')
        $this->assertSame('a861', ISoftSafeCodec::encodeSaltGramsLe(25000));
        $this->assertSame('d007', ISoftSafeCodec::encodeUint16Le(2000));
    }

    public function testEncodeHardnessThrowsOutOfRange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ISoftSafeCodec::encodeHardnessHex(51);
    }
}
