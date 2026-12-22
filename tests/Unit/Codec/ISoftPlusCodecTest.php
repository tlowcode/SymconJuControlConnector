<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Codec;

use JuControl\Codec\ISoftPlusCodec;
use JuControl\Domain\HolidayMode;
use JuControl\Domain\TransportType;
use JuControl\Domain\WaterScene;
use PHPUnit\Framework\TestCase;

final class ISoftPlusCodecTest extends TestCase
{
    public function testDecodeCombinedDataFixture(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/fixtures/isoft_plus_combined_data.json');
        $this->assertNotFalse($raw);

        /** @var array<string, mixed> $fixture */
        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $state = (new ISoftPlusCodec())->decode($fixture, null, 1766060400);

        $this->assertSame(TransportType::CloudOptisoft, $state->transport);
        $this->assertTrue($state->online);
        $this->assertSame('00000001', $state->serialNumber);
        $this->assertSame('i-soft plus', $state->get('deviceType'));
        $this->assertSame('1.12', $state->get('swVersion'));
        $this->assertSame('2.01', $state->get('hwVersion'));
        $this->assertSame(6, $state->get('targetHardness'));
        $this->assertSame(18.0, $state->get('inputHardness'));
        $this->assertSame(125430, $state->get('totalWater'));
        $this->assertSame(35, $state->get('saltLevel'));
        $this->assertSame(70, $state->get('rangeSaltPercent'));
        $this->assertSame(180, $state->get('rangeSaltDays'));
        $this->assertSame(1642204800, $state->get('InstallationDate'));
        $this->assertSame(0, $state->get('nextService'));
        $this->assertSame(0, $state->get('nextServiceDate'));
        $this->assertSame(0, $state->get('errorState'));
        $this->assertFalse($state->get('Regeneration'));
        $this->assertSame(261, $state->get('totalRegeneration'));
        $this->assertFalse($state->get('waterStop'));
        $this->assertSame('none', $state->get('leakageReason'));
        $this->assertSame(120, $state->get('currentFlow'));
        $this->assertSame(3000, $state->get('wsMaxWaterFlow'));
        $this->assertSame(1000, $state->get('wsMaxQuantity'));
        $this->assertSame(120, $state->get('wsMaxPeriodOfUse'));
        $this->assertSame(HolidayMode::None->value, $state->get('wsHolidayMode'));
        $this->assertFalse($state->get('holiday'));
    }

    public function testSaltPercentageIsNotRoundedToFiveKilograms(): void
    {
        $state = (new ISoftPlusCodec())->decode([
            'status' => 'ok',
            'wtuType' => 'i-soft plus',
            'serial number' => '99998888',
            'data' => ['GET_SALT_Volume' => '15500 90'],
        ], null, 1766060400);

        $this->assertSame(31, $state->get('rangeSaltPercent'));
    }

    public function testK9WaterstopByteUsesMsbForValveAndDecodesReason(): void
    {
        // MSB = 0 with lower reason bit set => valve NOT closed!
        $openWithSensorBit = ISoftPlusCodec::decodeWaterstopByte(0b00000100);
        $this->assertFalse($openWithSensorBit['closed']);
        $this->assertSame('leakage_sensor', $openWithSensorBit['reason']);

        // MSB = 1 + bit for max_quantity (index 3 in 8-bit string => 0b00010000)
        $closedMaxQty = ISoftPlusCodec::decodeWaterstopByte(0b10010000);
        $this->assertTrue($closedMaxQty['closed']);
        $this->assertSame('max_quantity', $closedMaxQty['reason']);

        // MSB = 1 + LSB (index 7 => 0b10000001)
        $closedManual = ISoftPlusCodec::decodeWaterstopByte(0b10000001);
        $this->assertTrue($closedManual['closed']);
        $this->assertSame('waterstop_closed', $closedManual['reason']);

        // MSB = 1 + index 1 (max_duration => 0b11000000)
        $closedMaxDuration = ISoftPlusCodec::decodeWaterstopByte(0b11000000);
        $this->assertTrue($closedMaxDuration['closed']);
        $this->assertSame('max_duration', $closedMaxDuration['reason']);
    }

    public function testNonZeroServiceDateEmptySaltHolidayMappingAndWaterSceneOverlay(): void
    {
        $now = 1766060400;
        $combined = [
            'status' => 'ok',
            'wtuType' => 'i-soft plus',
            'serial number' => '99998888',
            'data' => [
                'GET_SALT_Volume' => '',
                'service date' => (string) ($now + 10 * 86400),
                'unit hardness' => '0',
                'Tableread 2' => array_replace(array_fill(0, 32, 0), [18 => 5]),
            ],
        ];
        $waterScene = [
            'waterscene' => 'washing',
            'disable_time' => (string) ($now + 900),
            'hardness_washing' => '5',
            'waterscene_time_washing' => '2',
        ];

        $state = (new ISoftPlusCodec())->decode($combined, $waterScene, $now);

        $this->assertNull($state->get('saltLevel'));
        $this->assertSame(10, $state->get('nextService'));
        $this->assertSame(0, $state->get('hardnessUnit'));
        $this->assertSame(HolidayMode::Mode2->value, $state->get('wsHolidayMode'));
        $this->assertTrue($state->get('holiday'));
        $this->assertSame(WaterScene::Washing->value, $state->get('activeScene'));
        $this->assertSame(15, $state->get('remainingTime'));
        $this->assertSame(5, $state->get('Hardness_Washing'));
        $this->assertSame(2, $state->get('Time_Washing'));
    }
}
