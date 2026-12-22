<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Symcon;

use JuControl\Symcon\StateMapper;
use JuControl\Symcon\VariableCatalog;
use PHPUnit\Framework\TestCase;

final class StateMapperTest extends TestCase
{
    public function testMapsTypedValuesForSafeFamily(): void
    {
        $values = StateMapper::map([
            'targetHardness' => '12',
            'inputHardness' => 7,
            'waterStop' => 1,
            'holiday' => false,
            'deviceState' => 'Normal',
            'batteryVoltage' => '12.5',
        ], VariableCatalog::FAMILY_SAFE);

        $this->assertSame(12, $values['targetHardness']);
        $this->assertSame(7.0, $values['inputHardness']);
        $this->assertTrue($values['waterStop']);
        $this->assertFalse($values['holiday']);
        $this->assertSame('Normal', $values['deviceState']);
        $this->assertSame(12.5, $values['batteryVoltage']);
    }

    public function testSkipsNullAndNonNumericValuesInsteadOfFailing(): void
    {
        $values = StateMapper::map([
            'targetHardness' => 'abc',
            'saltLevel' => null,
            'totalWater' => ['not', 'scalar'],
        ], VariableCatalog::FAMILY_SAFE);

        $this->assertArrayNotHasKey('targetHardness', $values);
        $this->assertArrayNotHasKey('saltLevel', $values);
        $this->assertArrayNotHasKey('totalWater', $values);
    }

    public function testPlusFamilyIgnoresSafeOnlyValues(): void
    {
        $values = StateMapper::map([
            'holiday' => true,
            'wsHolidayMode' => 2,
            'targetHardness' => 9,
        ], VariableCatalog::FAMILY_PLUS);

        $this->assertArrayNotHasKey('holiday', $values);
        $this->assertArrayNotHasKey('wsHolidayMode', $values);
        $this->assertSame(9, $values['targetHardness']);
    }

    public function testActiveWarningIsJoinedFromWarningKeys(): void
    {
        $values = StateMapper::map([
            'activeWarnings' => [
                ['key' => 'leakage_reason_13'],
                ['key' => 'leakage_reason_21'],
                ['key' => 'leakage_reason_13'],
            ],
        ], VariableCatalog::FAMILY_SAFE);

        $this->assertSame('leakage_reason_13, leakage_reason_21', $values['activeWarning']);
    }

    public function testEmptyWarningListYieldsEmptyString(): void
    {
        $values = StateMapper::map(['activeWarnings' => []], VariableCatalog::FAMILY_SAFE);

        $this->assertSame('', $values['activeWarning']);
    }
}
