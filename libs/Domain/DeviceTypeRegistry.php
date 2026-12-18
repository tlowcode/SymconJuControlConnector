<?php

declare(strict_types=1);

namespace JuControl\Domain;

final class DeviceTypeRegistry
{
    public const CODEC_ISOFT_SAFE = 'isoft_safe';
    public const CODEC_ISOFT_PLUS = 'isoft_plus';

    /** @var array<string, DeviceTypeDefinition>|null */
    private static ?array $definitions = null;

    public static function find(string $typeCode): ?DeviceTypeDefinition
    {
        $normalized = strtolower(trim($typeCode));
        $all = self::all();

        return $all[$normalized] ?? null;
    }

    public static function resolve(string $typeCode): DeviceTypeDefinition
    {
        $found = self::find($typeCode);
        if ($found !== null) {
            return $found;
        }

        $trimmed = trim($typeCode);

        return new DeviceTypeDefinition(
            code: $trimmed,
            name: $trimmed !== '' ? $trimmed : 'Unknown',
            family: DeviceFamily::Unknown,
            saltTankCapacityKg: 50,
            codec: null,
            capabilities: [],
            supported: false,
        );
    }

    public static function isISoftSafeCompatible(string $typeCode): bool
    {
        $definition = self::find($typeCode);

        return $definition !== null && $definition->codec === self::CODEC_ISOFT_SAFE;
    }

    public static function isOptiSoftCompatible(string $typeCode): bool
    {
        $definition = self::find($typeCode);

        return $definition !== null && $definition->codec === self::CODEC_ISOFT_PLUS;
    }

    /**
     * @return array<string, DeviceTypeDefinition>
     */
    public static function all(): array
    {
        if (self::$definitions !== null) {
            return self::$definitions;
        }

        $safeCapabilities = [
            DeviceCapability::LeakageProtection,
            DeviceCapability::WaterScenes,
            DeviceCapability::HolidayMode,
            DeviceCapability::SleepMode,
            DeviceCapability::SaltStockWrite,
            DeviceCapability::RegenerationStart,
            DeviceCapability::ConsumptionCharts,
            DeviceCapability::LeakageReason,
        ];

        $optiSoftCapabilities = [
            DeviceCapability::LeakageProtection,
            DeviceCapability::WaterScenes,
            DeviceCapability::HolidayMode,
            DeviceCapability::SleepMode,
            DeviceCapability::LeakageReason,
        ];

        $proCapabilities = [
            DeviceCapability::LeakageProtection,
            DeviceCapability::WaterScenes,
            DeviceCapability::HolidayMode,
            DeviceCapability::SleepMode,
            DeviceCapability::RegenerationStart,
            DeviceCapability::WaterTemperature,
            DeviceCapability::LeakageReason,
        ];

        $defs = [];

        // i-soft safe / SAFE+ (50 kg salt tank, isoft_safe codec)
        foreach (['0x33' => 'i-soft safe', '0x56' => 'i-soft safe', '0x57' => 'i-soft SAFE+'] as $code => $name) {
            $defs[$code] = new DeviceTypeDefinition(
                code: $code,
                name: $name,
                family: DeviceFamily::SoftenerSafe,
                saltTankCapacityKg: 50,
                codec: self::CODEC_ISOFT_SAFE,
                capabilities: $safeCapabilities,
                supported: true,
            );
        }

        // i-soft K SAFE+ (25 kg salt tank, isoft_safe codec)
        foreach (['0x42', '0x51', '0x67'] as $code) {
            $defs[$code] = new DeviceTypeDefinition(
                code: $code,
                name: 'i-soft K SAFE+',
                family: DeviceFamily::SoftenerKSafe,
                saltTankCapacityKg: 25,
                codec: self::CODEC_ISOFT_SAFE,
                capabilities: $safeCapabilities,
                supported: true,
            );
        }

        // OptiSoft i-soft plus (my-judo.com:8124)
        $defs['i-soft plus'] = new DeviceTypeDefinition(
            code: 'i-soft plus',
            name: 'i-soft plus',
            family: DeviceFamily::OptiSoftPlus,
            saltTankCapacityKg: 50,
            codec: self::CODEC_ISOFT_PLUS,
            capabilities: $optiSoftCapabilities,
            supported: true,
        );

        // Basic i-soft models (without leakage protection)
        $basicSofteners = [
            '0x32' => ['i-soft', 50],
            '0x53' => ['i-soft', 50],
            '0x37' => ['i-soft TGA', 50],
            '0x55' => ['i-soft TGA', 50],
            '0x6c' => ['i-soft@home', 50],
            '0x43' => ['i-soft K', 25],
            '0x50' => ['i-soft K', 25],
            '0x54' => ['i-soft K', 25],
            '0x4f' => ['i-soft C', 50],
            '0x4e' => ['i-soft C SAFE', 50],
        ];
        foreach ($basicSofteners as $code => [$name, $tankKg]) {
            $defs[$code] = new DeviceTypeDefinition(
                code: $code,
                name: $name,
                family: DeviceFamily::SoftenerBasic,
                saltTankCapacityKg: $tankKg,
                codec: null,
                capabilities: [DeviceCapability::WaterScenes, DeviceCapability::RegenerationStart],
                supported: false,
            );
        }

        // i-soft PRO family (Cloud ispro-data / Local REST in Phase 3)
        $proSofteners = [
            '0x4b' => 'i-soft PRO-S',
            '0x58' => 'i-soft PRO',
            '0x4c' => 'i-soft PRO L',
            '0x69' => 'i-soft PRO XL 140',
            '0x6e' => 'i-soft PRO XL 70',
        ];
        foreach ($proSofteners as $code => $name) {
            $defs[$code] = new DeviceTypeDefinition(
                code: $code,
                name: $name,
                family: DeviceFamily::SoftenerProCloud,
                saltTankCapacityKg: 50,
                codec: null,
                capabilities: $proCapabilities,
                supported: false,
            );
        }

        // SOFTwell, QUICKSOFT, optiline, Aqua Tenera
        $softwellCodes = [
            '0x34' => 'SOFTwell P',
            '0x35' => 'SOFTwell S',
            '0x36' => 'SOFTwell K',
            '0x59' => 'SOFTwell P',
            '0x5a' => 'SOFTwell S',
            '0x62' => 'SOFTwell K',
            '0x63' => 'SOFTwell KP',
            '0x64' => 'SOFTwell KS',
            '0x47' => 'SOFTwell KP',
            '0x52' => 'SOFTwell KP',
            '0x48' => 'SOFTwell KS',
            '0x38' => 'QUICKSOFT',
            '0x39' => 'QUICKSOFT',
            '0x46' => 'QUICKSOFT',
            '0x4d' => 'QUICKSOFT MP',
            '0x49' => 'optiline Z',
            '0x65' => 'optiline Z',
            '0x4a' => 'optiline E',
            '0x66' => 'optiline E',
            '0x6a' => 'Aqua Tenera E',
            '0x6b' => 'Aqua Tenera D',
            '0x6d' => 'HydroSoftConnect',
        ];
        foreach ($softwellCodes as $code => $name) {
            $defs[$code] = new DeviceTypeDefinition(
                code: $code,
                name: $name,
                family: DeviceFamily::Softwell,
                saltTankCapacityKg: 50,
                codec: null,
                capabilities: [],
                supported: false,
            );
        }

        // ZEWA leakage guards
        foreach (['0x44' => 'ZEWA i-SAFE', '0x68' => 'ZEWA i-SAFE', 'zewa plus' => 'ZEWA plus'] as $code => $name) {
            $defs[$code] = new DeviceTypeDefinition(
                code: $code,
                name: $name,
                family: DeviceFamily::LeakageZewa,
                saltTankCapacityKg: 0,
                codec: null,
                capabilities: [DeviceCapability::LeakageProtection, DeviceCapability::LeakageReason],
                supported: false,
            );
        }

        // Dosing pumps (i-dos)
        foreach (['0x3d' => 'i-dos eco', '0x41' => 'i-dos eco', 'i-dos' => 'i-dos'] as $code => $name) {
            $defs[$code] = new DeviceTypeDefinition(
                code: $code,
                name: $name,
                family: DeviceFamily::DosingPump,
                saltTankCapacityKg: 0,
                codec: null,
                capabilities: [],
                supported: false,
            );
        }

        // i-fill
        $defs['0x3c'] = new DeviceTypeDefinition(
            code: '0x3c',
            name: 'i-fill',
            family: DeviceFamily::Specialty,
            saltTankCapacityKg: 0,
            codec: null,
            capabilities: [],
            supported: false,
        );

        self::$definitions = $defs;

        return self::$definitions;
    }
}
