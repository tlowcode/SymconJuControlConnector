<?php

declare(strict_types=1);

namespace JuControl\Codec;

use InvalidArgumentException;
use JuControl\Domain\DeviceCapability;
use JuControl\Domain\DeviceState;
use JuControl\Domain\DeviceTypeRegistry;
use JuControl\Domain\HolidayMode;
use JuControl\Domain\TransportType;
use JuControl\Domain\WaterScene;

final class ISoftSafeCodec
{
    /** @var list<int> */
    private const LEAKAGE_REASON_CODES = [13, 14, 21, 22, 23, 24];

    /**
     * Minimum number of data bytes the decoder needs per register. The cloud regularly reports
     * `st=OK` with an empty or truncated data field (typically around 03:00 at night).
     *
     * @var array<int, int>
     */
    private const MIN_REGISTER_BYTES = [
        1 => 3,
        2 => 2,
        3 => 4,
        5 => 4,
        6 => 4,
        7 => 4,
        8 => 4,
        9 => 4,
        10 => 1,
        12 => 1,
        93 => 5,
        94 => 4,
        790 => 27,
        791 => 32,
        792 => 20,
    ];

    /**
     * Decodes a single device entry from myjudo.eu `get device data`.
     * Supports partial register updates by merging with $previousRegisters.
     *
     * @param array<string, mixed> $deviceObject
     * @param array<string, mixed>|null $previousRegisters
     */
    public function decode(
        array $deviceObject,
        ?array $previousRegisters = null,
        ?int $now = null,
    ): DeviceState {
        $timestamp = $now ?? time();
        $serialNumber = is_string($deviceObject['serialnumber'] ?? null)
            ? trim($deviceObject['serialnumber'])
            : '';
        $statusStr = is_string($deviceObject['status'] ?? null)
            ? strtolower(trim($deviceObject['status']))
            : 'offline';
        $online = $statusStr === 'online';

        $dataContainer = is_array($deviceObject['data'][0] ?? null) ? $deviceObject['data'][0] : [];
        $deviceType = is_string($dataContainer['dt'] ?? null) ? trim($dataContainer['dt']) : '';
        $typeDef = DeviceTypeRegistry::resolve($deviceType);

        $incomingRegisters = is_array($dataContainer['data'] ?? null) ? $dataContainer['data'] : [];
        $registers = $this->mergeRegisters($previousRegisters ?? [], $incomingRegisters);

        $values = [
            'deviceState' => $statusStr,
            'deviceType' => $typeDef->name,
            'deviceSN' => $serialNumber,
            'ccuVersion' => is_string($dataContainer['sv'] ?? null) ? $dataContainer['sv'] : '',
        ];

        $registerValues = $this->decodeRegisters($registers, $timestamp, $typeDef->saltTankCapacityKg);

        // The kept content of an unusable register may be older than the last command: do not report its values
        $unusable = array_filter(
            $incomingRegisters,
            static fn (mixed $entry, int|string $key): bool => $entry !== null && !self::isUsableRegister($key, $entry),
            ARRAY_FILTER_USE_BOTH,
        );
        $values += array_diff_key(
            $registerValues,
            $this->decodeRegisters(array_intersect_key($registers, $unusable), $timestamp, $typeDef->saltTankCapacityKg),
        );

        $this->decodeMetadata($registers, $deviceObject, $values);
        $this->decodeWaterScenes($deviceObject, $values, $timestamp);
        $this->decodeErrors($deviceObject, $values);

        $capabilities = $typeDef->capabilities;
        if (($registerValues['hasEmergencySupply'] ?? false) === true) {
            if (!in_array(DeviceCapability::EmergencySupply, $capabilities, true)) {
                $capabilities[] = DeviceCapability::EmergencySupply;
            }
            if (!in_array(DeviceCapability::BatteryTest, $capabilities, true)) {
                $capabilities[] = DeviceCapability::BatteryTest;
            }
        }
        if (($registerValues['isModel2019'] ?? false) === true && !in_array(DeviceCapability::MicroLeakTest, $capabilities, true)) {
            $capabilities[] = DeviceCapability::MicroLeakTest;
        }

        return new DeviceState(
            serialNumber: $serialNumber,
            deviceType: $deviceType,
            transport: TransportType::CloudKnm,
            online: $online,
            timestamp: $timestamp,
            capabilities: $capabilities,
            values: $values,
            rawRegisters: $registers,
        );
    }

    /**
     * @param array<string, mixed> $registers
     * @return array<string, mixed>
     */
    private function decodeRegisters(array $registers, int $timestamp, int $saltTankCapacityKg): array
    {
        $values = [];
        $this->decodeRegister1($registers, $values);
        $this->decodeRegister2($registers, $values);
        $this->decodeRegister3($registers, $values);
        $this->decodeRegister5($registers, $values);
        $this->decodeRegister6($registers, $values);
        $this->decodeRegister7($registers, $values, $timestamp);
        $this->decodeRegister8($registers, $values);
        $this->decodeRegister9($registers, $values);
        $this->decodeRegister10($registers, $values);
        $this->decodeRegister12($registers, $values);
        $this->decodeRegister93($registers, $values);
        $this->decodeRegister94($registers, $values, $saltTankCapacityKg);
        $this->decodeRegister790($registers, $values);
        $this->decodeRegister791($registers, $values);
        $this->decodeRegister792($registers, $values);

        return $values;
    }

    /**
     * K1 / K2: Encodes target/raw hardness (0..50 °dH) as lowercase hex for Index 60, 201, 64.
     */
    public static function encodeHardnessHex(int $hardnessDh): string
    {
        if ($hardnessDh < 0 || $hardnessDh > 50) {
            throw new InvalidArgumentException(sprintf('Hardness out of range (0..50): %d', $hardnessDh));
        }

        return strtolower(dechex($hardnessDh));
    }

    /**
     * K7: Encodes sleep mode duration (1..10 h) as lowercase hex for Index 171.
     */
    public static function encodeSleepHoursHex(int $hours): string
    {
        if ($hours < 1 || $hours > 10) {
            throw new InvalidArgumentException(sprintf('Sleep duration out of range (1..10): %d', $hours));
        }

        return strtolower(dechex($hours));
    }

    /**
     * Encodes uint16 LE hex for Index 74 (max duration), 75 (max flow), 76 (max quantity).
     */
    public static function encodeUint16Le(int $value): string
    {
        return BinaryHelper::encodeUint16LeHex($value);
    }

    /**
     * Encodes salt stock in grams (0..50000 g) as uint16 LE hex for Index 94.
     */
    public static function encodeSaltGramsLe(int $grams): string
    {
        if ($grams < 0 || $grams > 50000) {
            throw new InvalidArgumentException(sprintf('Salt grams out of range (0..50000): %d', $grams));
        }

        return BinaryHelper::encodeUint16LeHex($grams);
    }

    /**
     * Read-Modify-Write encoder for Register 792 Byte 18 (Holiday mode bits 1..3),
     * preserving bits 0, 4, 5, 6, 7 (micro-leakage and global disable flags).
     */
    public static function encodeHolidayModeRmw(int $currentByte18, HolidayMode $mode): string
    {
        // Clear bits 1, 2, 3
        $next = $currentByte18 & ~0b00001110;
        $bit = $mode->toConfigBit();
        if ($bit !== null) {
            $next = BinaryHelper::setBit($next, $bit, true);
        }

        return strtolower(dechex($next & 0xFF));
    }

    /**
     * Read-Modify-Write encoder for Register 792 Byte 18 (Micro-leakage bits 5 and 6),
     * preserving all other bits (including holiday mode bits 1..3 and global disable bit 7).
     */
    public static function encodeMicroLeakConfigRmw(int $currentByte18, bool $auto, bool $closeOnLeak): string
    {
        $next = BinaryHelper::setBit($currentByte18, 6, $auto);
        $next = BinaryHelper::setBit($next, 5, $closeOnLeak);

        return strtolower(dechex($next & 0xFF));
    }

    /**
     * K5: Two-step holiday start sequence for Index 77:
     * step 1 sends 3/5/9 (bit 0 + mode bit), step 2 (after ~3.5s) sends empty string.
     *
     * @return list<string>
     */
    public static function encodeHolidayStartSequence(HolidayMode $mode): array
    {
        $startValue = $mode->toStartValue();
        if ($startValue === 0) {
            return [''];
        }

        return [(string) $startValue, ''];
    }

    /**
     * Registers with unusable data keep their previous content, so that a read-modify-write
     * on register 792 never starts from a lost value.
     *
     * @param array<string, mixed> $previous
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    private function mergeRegisters(array $previous, array $incoming): array
    {
        $merged = $previous;
        foreach ($incoming as $key => $entry) {
            if ($entry === null || !self::isUsableRegister($key, $entry)) {
                continue;
            }
            $merged[(string) $key] = $entry;
        }

        return $merged;
    }

    private static function isUsableRegister(int|string $key, mixed $entry): bool
    {
        $minBytes = self::MIN_REGISTER_BYTES[$key] ?? null;
        if ($minBytes === null) {
            return true;
        }

        return is_array($entry)
            && is_string($entry['data'] ?? null)
            && count(BinaryHelper::hexToBytes($entry['data'])) >= $minBytes;
    }

    /**
     * @param array<string, mixed> $registers
     * @return list<int>
     */
    private function getRegisterBytes(array $registers, string $index): array
    {
        $entry = $registers[$index] ?? null;
        if (!is_array($entry) || !is_string($entry['data'] ?? null)) {
            return [];
        }

        return BinaryHelper::hexToBytes($entry['data']);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister1(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '1');
        if (count($b) < 3) {
            return;
        }
        $values['swVersion'] = sprintf('%d.%02d', $b[2], $b[1]);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister2(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '2');
        if (count($b) < 2) {
            return;
        }
        $values['hwVersion'] = sprintf('%d.%02d', $b[1], $b[0]);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister3(array $registers, array &$values): void
    {
        $entry = $registers['3']['data'] ?? null;
        if (!is_string($entry) || strlen(trim($entry)) < 8) {
            return;
        }
        $values['deviceID'] = (string) BinaryHelper::uint32LeFromHex($entry);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister5(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '5');
        if (count($b) < 4) {
            return;
        }
        $minutes = $b[0];
        $hours = $b[1];
        $days = BinaryHelper::uint16LeFromBytes($b[2], $b[3]);
        $values['operatingTime'] = sprintf('%d:%d:%d', $days, $hours, $minutes);
        $values['operatingHours'] = ($days * 24) + $hours;
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister6(array $registers, array &$values): void
    {
        $entry = $registers['6']['data'] ?? null;
        if (!is_string($entry) || strlen(trim($entry)) < 8) {
            return;
        }
        $values['initDate'] = BinaryHelper::uint32BeFromHex($entry);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister7(array $registers, array &$values, int $timestamp): void
    {
        $b = $this->getRegisterBytes($registers, '7');
        if (count($b) < 4) {
            return;
        }

        $hoursToService = BinaryHelper::uint16LeFromBytes($b[0], $b[1]);
        $daysToService = intdiv($hoursToService, 24);
        $startOfDayUtc = $timestamp - ($timestamp % 86400);

        $values['nextService'] = $daysToService;
        $values['nextServiceDate'] = $startOfDayUtc + ($daysToService * 86400);
        $values['totalService'] = BinaryHelper::uint16LeFromBytes($b[2], $b[3]);

        if (count($b) >= 6) {
            $values['requestedServices'] = BinaryHelper::uint16LeFromBytes($b[4], $b[5]);
        }
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister8(array $registers, array &$values): void
    {
        $entry = $registers['8']['data'] ?? null;
        if (!is_string($entry) || strlen(trim($entry)) < 8) {
            return;
        }
        $values['totalWater'] = BinaryHelper::uint32LeFromHex($entry);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister9(array $registers, array &$values): void
    {
        $entry = $registers['9']['data'] ?? null;
        if (!is_string($entry) || strlen(trim($entry)) < 8) {
            return;
        }
        $values['softWaterTotal'] = BinaryHelper::uint32LeFromHex($entry);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister10(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '10');
        if (count($b) < 1) {
            return;
        }
        $values['deviceLanguage'] = $b[0];
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister12(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '12');
        if (count($b) < 1) {
            return;
        }
        $values['hardnessUnit'] = $b[0];
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister93(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '93');
        if (count($b) < 5) {
            return;
        }

        $statusByte = $b[2];
        $values['upsStatus'] = $statusByte;
        $values['upsModulePresent'] = BinaryHelper::isBitSet($statusByte, 0);
        $values['ups24vOk'] = BinaryHelper::isBitSet($statusByte, 1);
        $values['upsOnBattery'] = BinaryHelper::isBitSet($statusByte, 2);
        $values['upsRelayActive'] = BinaryHelper::isBitSet($statusByte, 3);
        $values['upsRepeatTest'] = BinaryHelper::isBitSet($statusByte, 4);
        $values['upsTestRunning'] = BinaryHelper::isBitSet($statusByte, 6);
        $values['upsLowBattery'] = BinaryHelper::isBitSet($statusByte, 7);

        $values['batteryState'] = $b[3];
        $values['batteryVoltage'] = round($b[4] * 0.1, 1);

        if (count($b) >= 8) {
            $values['batteryRuntime'] = sprintf('%d:%02d:%02d', $b[7], $b[6], $b[5]);
        }
        if (count($b) >= 9) {
            $values['batteryReplacements'] = $b[8];
        }
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister94(array $registers, array &$values, int $saltTankCapacityKg): void
    {
        $b = $this->getRegisterBytes($registers, '94');
        if (count($b) < 4) {
            return;
        }

        $grams = BinaryHelper::uint16LeFromBytes($b[0], $b[1]);
        $rangeDays = BinaryHelper::uint16LeFromBytes($b[2], $b[3]);

        $kg = (int) round($grams / 1000.0);
        $roundedKg5 = $grams > 0 ? (int) (ceil(($grams / 1000.0) / 5.0) * 5) : 0;
        $percent = $saltTankCapacityKg > 0
            ? min(100, max(0, (int) round(($roundedKg5 / $saltTankCapacityKg) * 100)))
            : 0;

        $values['saltGrams'] = $grams;
        $values['saltLevel'] = $kg;
        $values['rangeSaltPercent'] = $percent;
        $values['rangeSaltDays'] = $rangeDays;
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister790(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '790');
        if (count($b) < 27) {
            return;
        }

        $hasUpsBit = BinaryHelper::isBitSet($b[1], 1);
        $values['hasEmergencySupply'] = $hasUpsBit || (($values['upsModulePresent'] ?? false) === true);
        $values['isModel2019'] = BinaryHelper::isBitSet($b[1], 6);

        $values['targetHardness'] = $b[8];
        $values['rawHardness'] = $b[10];
        // K3: inputHardness = int(790[26] / 2) + 2
        $values['inputHardness'] = (float) (intdiv($b[26], 2) + 2);
        $values['currentFlow'] = BinaryHelper::uint16LeFromBytes($b[16], $b[17]);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister791(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '791');
        if (count($b) < 32) {
            return;
        }

        $values['Regeneration'] = BinaryHelper::isBitSet($b[0], 0);
        $values['totalRegeneration'] = BinaryHelper::uint16LeFromBytes($b[30], $b[31]);
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $values
     */
    private function decodeRegister792(array $registers, array &$values): void
    {
        $b = $this->getRegisterBytes($registers, '792');
        if (count($b) < 20) {
            return;
        }

        // Byte 0: Bit 7 = waterstop closed, Bit 0 = holiday active (K4)
        $values['waterStop'] = BinaryHelper::isBitSet($b[0], 7);
        $holidayActive = BinaryHelper::isBitSet($b[0], 0);
        $values['holiday'] = $holidayActive;
        $values['holidayActive'] = $holidayActive;

        // Byte 9: sleep remaining hours (>0 => active)
        $sleepRemaining = $b[9];
        $values['sleepRemainingHours'] = $sleepRemaining;
        $values['sleepMode'] = $sleepRemaining > 0;

        // Limits with webapp unlimited cap (>5000 / >3000 / >600 => 0)
        $maxFlow = BinaryHelper::uint16LeFromBytes($b[12], $b[13]);
        $maxQuantity = BinaryHelper::uint16LeFromBytes($b[14], $b[15]);
        $maxDuration = BinaryHelper::uint16LeFromBytes($b[16], $b[17]);

        $values['wsMaxWaterFlow'] = $maxFlow > 5000 ? 0 : $maxFlow;
        $values['wsMaxQuantity'] = $maxQuantity > 3000 ? 0 : $maxQuantity;
        $values['wsMaxPeriodOfUse'] = $maxDuration > 600 ? 0 : $maxDuration;

        // Byte 18: holiday config (bits 1..3), micro-leakage (bits 5..6), global disable (bit 7)
        $byte18 = $b[18];
        $values['wsHolidayMode'] = match (true) {
            BinaryHelper::isBitSet($byte18, 3) => HolidayMode::ShutOff->value,
            BinaryHelper::isBitSet($byte18, 2) => HolidayMode::Mode2->value,
            BinaryHelper::isBitSet($byte18, 1) => HolidayMode::Mode1->value,
            default => HolidayMode::None->value,
        };
        $values['microLeakAction'] = BinaryHelper::isBitSet($byte18, 5);
        $values['microLeakAuto'] = BinaryHelper::isBitSet($byte18, 6);
        $values['leakageProtectionDisabled'] = BinaryHelper::isBitSet($byte18, 7);

        // Byte 19: configured sleep duration (1..10 h)
        $values['wsSleepModeDuration'] = $b[19];

        // Byte 30: micro-leakage test status (8-bit MSB string: idx 1 & 3 = bits 6 & 4 active, idx 2 = bit 5 detected)
        if (count($b) >= 31) {
            $byte30 = $b[30];
            $values['microLeakTestActive'] = BinaryHelper::isBitSet($byte30, 6) || BinaryHelper::isBitSet($byte30, 4);
            $values['microLeakDetected'] = BinaryHelper::isBitSet($byte30, 5);
        }
    }

    /**
     * @param array<string, mixed> $registers
     * @param array<string, mixed> $deviceObject
     * @param array<string, mixed> $values
     */
    private function decodeMetadata(array $registers, array $deviceObject, array &$values): void
    {
        if (is_string($deviceObject['installation_date'] ?? null) && $deviceObject['installation_date'] !== '') {
            $parsed = strtotime($deviceObject['installation_date']);
            if ($parsed !== false) {
                $values['InstallationDate'] = $parsed;
            }
        } elseif (is_int($values['initDate'] ?? null)) {
            $values['InstallationDate'] = $values['initDate'];
        }

        if (is_string($registers['lu'] ?? null)) {
            $values['lastUpdate'] = $registers['lu'];
        }

        if (isset($registers['df']) && is_numeric($registers['df'])) {
            $dataAge = (int) $registers['df'];
            $values['dataAge'] = $dataAge;
            $values['dataStale'] = $dataAge > 10;
        }
    }

    /**
     * @param array<string, mixed> $deviceObject
     * @param array<string, mixed> $values
     */
    private function decodeWaterScenes(array $deviceObject, array &$values, int $timestamp): void
    {
        $sceneSlug = is_string($deviceObject['waterscene'] ?? null) ? $deviceObject['waterscene'] : 'normal';
        $scene = WaterScene::fromApiSlug($sceneSlug);

        $remainingMinutes = 0;
        if (isset($deviceObject['disable_time']) && is_numeric($deviceObject['disable_time'])) {
            $disableTs = (int) $deviceObject['disable_time'];
            if ($disableTs > $timestamp) {
                $remainingMinutes = (int) ceil(($disableTs - $timestamp) / 60.0);
            }
        }

        $values['activeScene'] = $scene->value;
        $values['remainingTime'] = $remainingMinutes;

        $sceneHardnessFields = [
            'waterscene_normal' => 'Hardness_Normal',
            'hardness_shower' => 'Hardness_Shower',
            'hardness_heater' => 'Hardness_Heater',
            'hardness_watering' => 'Hardness_Watering',
            'hardness_washing' => 'Hardness_Washing',
        ];
        foreach ($sceneHardnessFields as $sourceKey => $targetIdent) {
            if (isset($deviceObject[$sourceKey]) && is_scalar($deviceObject[$sourceKey])) {
                $values[$targetIdent] = $this->parseHardnessValue((string) $deviceObject[$sourceKey]);
            }
        }

        $sceneTimeFields = [
            'waterscene_time' => 'Time_Shower',
            'waterscene_time_heater' => 'Time_Heater',
            'waterscene_time_garden' => 'Time_Watering',
            'waterscene_time_washing' => 'Time_Washing',
        ];
        foreach ($sceneTimeFields as $sourceKey => $targetIdent) {
            if (isset($deviceObject[$sourceKey]) && is_numeric($deviceObject[$sourceKey])) {
                $values[$targetIdent] = (int) $deviceObject[$sourceKey];
            }
        }

        // Active non-normal scene overrides targetHardness while disable_time is in the future
        if ($scene !== WaterScene::Normal && $remainingMinutes > 0) {
            $overrideIdent = match ($scene) {
                WaterScene::Shower => 'Hardness_Shower',
                WaterScene::Heater => 'Hardness_Heater',
                WaterScene::Watering => 'Hardness_Watering',
                WaterScene::Washing => 'Hardness_Washing',
                default => null,
            };
            if ($overrideIdent !== null && is_int($values[$overrideIdent] ?? null)) {
                $values['targetHardness'] = $values[$overrideIdent];
            }
        }
    }

    /**
     * @param array<string, mixed> $deviceObject
     * @param array<string, mixed> $values
     */
    private function decodeErrors(array $deviceObject, array &$values): void
    {
        $rawErrors = is_array($deviceObject['errors'] ?? null) ? $deviceObject['errors'] : [];
        $warnings = [];
        $leakageCodes = [];

        foreach ($rawErrors as $entry) {
            if (!is_array($entry) || !isset($entry['type']) || !is_numeric($entry['type'])) {
                continue;
            }
            $type = (int) $entry['type'];
            $warnings[] = [
                'id' => isset($entry['id']) && is_scalar($entry['id']) ? (string) $entry['id'] : '',
                'type' => $type,
                'ts' => isset($entry['ts']) && is_numeric($entry['ts']) ? (int) $entry['ts'] : 0,
                'param' => isset($entry['param']) && is_scalar($entry['param']) ? (string) $entry['param'] : '',
                'key' => self::mapErrorCodeToKey($type),
            ];

            if (in_array($type, self::LEAKAGE_REASON_CODES, true)) {
                $leakageCodes[] = $type;
            }
        }

        $values['activeWarnings'] = $warnings;

        if ($leakageCodes === []) {
            $values['leakageReasonCode'] = null;
            $values['leakageReason'] = 'none';
        } else {
            $minCode = min($leakageCodes);
            $values['leakageReasonCode'] = $minCode;
            $values['leakageReason'] = self::mapErrorCodeToKey($minCode);
        }
    }

    private function parseHardnessValue(string $raw): int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return 0;
        }
        if (ctype_digit($trimmed)) {
            return (int) $trimmed;
        }
        if (ctype_xdigit($trimmed)) {
            return (int) hexdec($trimmed);
        }

        return 0;
    }

    public static function mapErrorCodeToKey(int $code): string
    {
        return match ($code) {
            13, 14 => 'micro_leakage',
            20 => 'waterstop_closed_manual',
            21 => 'max_quantity',
            22 => 'max_duration',
            23 => 'max_flow',
            24 => 'leakage_sensor',
            25 => 'holiday_mode',
            26, 69 => 'sleep_mode',
            27 => 'service_due',
            28 => 'salt_check',
            29 => 'salt_low',
            30 => 'regeneration_active',
            31 => 'battery_capacity',
            32 => 'battery_empty',
            default => 'error_' . $code,
        };
    }
}
