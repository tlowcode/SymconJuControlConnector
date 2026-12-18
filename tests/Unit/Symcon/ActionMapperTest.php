<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Symcon;

use InvalidArgumentException;
use JuControl\Symcon\ActionMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActionMapperTest extends TestCase
{
    public function testWaterStopMapsToSetWaterStop(): void
    {
        $command = ActionMapper::map('waterStop', true, []);

        $this->assertSame(['command' => 'set_water_stop', 'value' => true, 'context' => []], $command);
    }

    public function testRegenerationFalseIsNoOp(): void
    {
        $this->assertNull(ActionMapper::map('Regeneration', false, []));
    }

    public function testRegenerationTrueStartsRegeneration(): void
    {
        $command = ActionMapper::map('Regeneration', true, []);

        $this->assertSame('start_regeneration', $command['command'] ?? null);
    }

    public function testSceneHardnessUsesApiSlug(): void
    {
        $command = ActionMapper::map('Hardness_Shower', 25, []);

        $this->assertSame('set_scene_hardness', $command['command']);
        $this->assertSame(['scene' => 'shower', 'hardness' => 25], $command['value']);
    }

    public function testHeaterSceneUsesHeaterFillingSlug(): void
    {
        $command = ActionMapper::map('Time_Heater', '3', []);

        $this->assertSame('set_scene_duration', $command['command']);
        $this->assertSame(['scene' => 'heaterfilling', 'hours' => 3], $command['value']);
    }

    public function testActiveSceneCarriesHardnessAndDurationFromCurrentValues(): void
    {
        $command = ActionMapper::map('activeScene', 2, [
            'Hardness_Heater' => 12,
            'Time_Heater' => 3,
        ]);

        $this->assertSame('set_active_scene', $command['command']);
        $this->assertSame(2, $command['value']);
        $this->assertSame(['hardness' => 12, 'durationHours' => 3], $command['context']);
    }

    public function testHolidayStartRequiresConfiguredMode(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ActionMapper::map('holiday', true, ['wsHolidayMode' => 0]);
    }

    public function testHolidayStartPassesConfiguredMode(): void
    {
        $command = ActionMapper::map('holiday', true, ['wsHolidayMode' => 2]);

        $this->assertSame('set_holiday_active', $command['command']);
        $this->assertTrue($command['value']);
        $this->assertSame(['holidayMode' => 2], $command['context']);
    }

    public function testHolidayStopNeedsNoMode(): void
    {
        $command = ActionMapper::map('holiday', false, ['wsHolidayMode' => 0]);

        $this->assertSame(['command' => 'set_holiday_active', 'value' => false, 'context' => []], $command);
    }

    public function testSaltStockIsConvertedToGramsWithinTankCapacity(): void
    {
        $command = ActionMapper::map('setSaltStock', 25, [], 25);

        $this->assertSame('set_salt_stock', $command['command']);
        $this->assertSame(25000, $command['value']);
    }

    public function testSaltStockAboveTankCapacityIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ActionMapper::map('setSaltStock', 30, [], 25);
    }

    public function testMicroLeakActionKeepsCurrentAutoSetting(): void
    {
        $command = ActionMapper::map('microLeakAction', true, ['microLeakAuto' => true]);

        $this->assertSame('set_micro_leak_config', $command['command']);
        $this->assertSame(['auto' => true, 'closeOnLeak' => true], $command['value']);
    }

    public function testNumericStringWithinRangeIsAccepted(): void
    {
        $command = ActionMapper::map('wsMaxWaterFlow', '2500', []);

        $this->assertSame(2500, $command['value']);
    }

    #[DataProvider('invalidValueProvider')]
    public function testInvalidValuesAreRejected(string $ident, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        ActionMapper::map($ident, $value, []);
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed}>
     */
    public static function invalidValueProvider(): iterable
    {
        yield 'max water flow above range' => ['wsMaxWaterFlow', 6000];
        yield 'hardness above range' => ['Hardness_Normal', 51];
        yield 'scene time zero' => ['Time_Shower', 0];
        yield 'boolean as int for waterStop' => ['waterStop', 1];
        yield 'string for switch' => ['sleepMode', 'true'];
        yield 'bool for numeric' => ['wsHolidayMode', true];
        yield 'fractional float' => ['Hardness_Normal', 12.5];
        yield 'unknown ident' => ['totalWater', 10];
    }
}
