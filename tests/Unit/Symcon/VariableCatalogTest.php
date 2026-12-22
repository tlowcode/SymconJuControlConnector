<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Symcon;

use JuControl\Symcon\VariableCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VariableCatalogTest extends TestCase
{
    /**
     * Ident => VARIABLETYPE aus JuControlDevice v1.3 (master). Diese Liste ist die Referenz
     * für die Abwärtskompatibilität: Ident und Typ dürfen sich nicht ändern.
     */
    private const LEGACY_V13_COMMON = [
        'deviceState' => VariableCatalog::TYPE_STRING,
        'inputHardness' => VariableCatalog::TYPE_FLOAT,
        'targetHardness' => VariableCatalog::TYPE_INTEGER,
        'saltLevel' => VariableCatalog::TYPE_INTEGER,
        'rangeSaltPercent' => VariableCatalog::TYPE_INTEGER,
        'rangeSaltDays' => VariableCatalog::TYPE_INTEGER,
        'currentFlow' => VariableCatalog::TYPE_INTEGER,
        'wsMaxPeriodOfUse' => VariableCatalog::TYPE_INTEGER,
        'wsMaxQuantity' => VariableCatalog::TYPE_INTEGER,
        'wsMaxWaterFlow' => VariableCatalog::TYPE_INTEGER,
        'waterStop' => VariableCatalog::TYPE_BOOLEAN,
        'Regeneration' => VariableCatalog::TYPE_BOOLEAN,
        'Hardness_Normal' => VariableCatalog::TYPE_INTEGER,
        'Hardness_Washing' => VariableCatalog::TYPE_INTEGER,
        'Hardness_Heater' => VariableCatalog::TYPE_INTEGER,
        'Hardness_Watering' => VariableCatalog::TYPE_INTEGER,
        'Hardness_Shower' => VariableCatalog::TYPE_INTEGER,
        'Time_Washing' => VariableCatalog::TYPE_INTEGER,
        'Time_Heater' => VariableCatalog::TYPE_INTEGER,
        'Time_Watering' => VariableCatalog::TYPE_INTEGER,
        'Time_Shower' => VariableCatalog::TYPE_INTEGER,
        'InstallationDate' => VariableCatalog::TYPE_INTEGER,
        'nextServiceDate' => VariableCatalog::TYPE_INTEGER,
        'totalWater' => VariableCatalog::TYPE_INTEGER,
        'totalRegeneration' => VariableCatalog::TYPE_INTEGER,
        'deviceType' => VariableCatalog::TYPE_STRING,
        'deviceSN' => VariableCatalog::TYPE_STRING,
        'swVersion' => VariableCatalog::TYPE_STRING,
        'hwVersion' => VariableCatalog::TYPE_STRING,
        'activeScene' => VariableCatalog::TYPE_INTEGER,
    ];

    private const LEGACY_V13_SAFE = [
        'deviceID' => VariableCatalog::TYPE_STRING,
        'wsHolidayMode' => VariableCatalog::TYPE_INTEGER,
        'holiday' => VariableCatalog::TYPE_BOOLEAN,
        'sleepMode' => VariableCatalog::TYPE_BOOLEAN,
        'wsSleepModeDuration' => VariableCatalog::TYPE_INTEGER,
        'batteryState' => VariableCatalog::TYPE_INTEGER,
        'batteryRuntime' => VariableCatalog::TYPE_STRING,
        'ccuVersion' => VariableCatalog::TYPE_STRING,
        'nextService' => VariableCatalog::TYPE_INTEGER,
        'hasEmergencySupply' => VariableCatalog::TYPE_BOOLEAN,
        'totalService' => VariableCatalog::TYPE_INTEGER,
        'remainingTime' => VariableCatalog::TYPE_INTEGER,
    ];

    public function testAllV13IdentsKeepTheirTypeAndCountFortyTwo(): void
    {
        $legacy = self::LEGACY_V13_COMMON + self::LEGACY_V13_SAFE;
        $this->assertCount(42, $legacy);

        foreach ($legacy as $ident => $type) {
            $definition = VariableCatalog::byIdent($ident);
            $this->assertNotNull($definition, 'Missing v1.3 ident ' . $ident);
            $this->assertSame($type, $definition->type, 'Type changed for ' . $ident);
        }
    }

    public function testCommonLegacyIdentsAreAvailableForBothFamilies(): void
    {
        foreach (array_keys(self::LEGACY_V13_COMMON) as $ident) {
            $definition = VariableCatalog::byIdent($ident);
            $this->assertNotNull($definition);
            $this->assertContains(VariableCatalog::FAMILY_SAFE, $definition->families, $ident);
            $this->assertContains(VariableCatalog::FAMILY_PLUS, $definition->families, $ident);
        }
    }

    public function testSafeOnlyLegacyIdentsAreNotCreatedForPlus(): void
    {
        $plusIdents = array_map(
            static fn ($definition): string => $definition->ident,
            VariableCatalog::forFamily(VariableCatalog::FAMILY_PLUS),
        );

        foreach (array_keys(self::LEGACY_V13_SAFE) as $ident) {
            $this->assertNotContains($ident, $plusIdents, $ident);
        }
    }

    public function testSaltLevelIsTheOnlySaltStockVariableAndSwitchableForSafeDevices(): void
    {
        $this->assertSame([VariableCatalog::FAMILY_SAFE], VariableCatalog::byIdent('saltLevel')?->actionFamilies);
        $this->assertNull(VariableCatalog::byIdent('setSaltStock'));
    }

    public function testIdentsAreUnique(): void
    {
        $idents = array_map(static fn ($definition): string => $definition->ident, VariableCatalog::all());

        $this->assertSame(count($idents), count(array_unique($idents)));
    }

    #[DataProvider('familyProvider')]
    public function testFamilyKeyGroupsCompatibleDeviceTypes(string $typeCode, ?string $expected): void
    {
        $this->assertSame($expected, VariableCatalog::familyKey($typeCode));
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function familyProvider(): iterable
    {
        yield 'i-soft safe 0x33' => ['0x33', VariableCatalog::FAMILY_SAFE];
        yield 'i-soft SAFE+ 0x57 shares safe family (K6)' => ['0x57', VariableCatalog::FAMILY_SAFE];
        yield 'K SAFE+ 0x67 shares safe family' => ['0x67', VariableCatalog::FAMILY_SAFE];
        yield 'i-soft plus' => ['i-soft plus', VariableCatalog::FAMILY_PLUS];
        yield 'unsupported PRO 0x58' => ['0x58', null];
        yield 'empty' => ['', null];
    }
}
