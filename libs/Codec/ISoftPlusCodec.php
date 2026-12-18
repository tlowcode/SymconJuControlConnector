<?php

declare(strict_types=1);

namespace JuControl\Codec;

use JuControl\Domain\DeviceState;
use JuControl\Domain\DeviceTypeRegistry;
use JuControl\Domain\HolidayMode;
use JuControl\Domain\TransportType;
use JuControl\Domain\WaterScene;

final class ISoftPlusCodec
{
    /**
     * Decodes a my-judo.com `combined data` response for `i-soft plus`,
     * optionally enriched with myjudo.eu water scene data.
     *
     * @param array<string, mixed> $combinedData
     * @param array<string, mixed>|null $waterSceneData
     */
    public function decode(
        array $combinedData,
        ?array $waterSceneData = null,
        ?int $now = null,
    ): DeviceState {
        $timestamp = $now ?? time();
        $serialNumber = is_string($combinedData['serial number'] ?? null)
            ? trim($combinedData['serial number'])
            : '';
        $deviceType = is_string($combinedData['wtuType'] ?? null)
            ? trim($combinedData['wtuType'])
            : 'i-soft plus';
        $typeDef = DeviceTypeRegistry::resolve($deviceType);

        $data = is_array($combinedData['data'] ?? null) ? $combinedData['data'] : [];
        $statusOk = strtolower((string) ($combinedData['status'] ?? '')) === 'ok';

        $values = [
            'deviceState' => $statusOk ? 'online' : 'offline',
            'deviceType' => $typeDef->name,
            'deviceSN' => $serialNumber,
            'swVersion' => is_string($data['software version'] ?? null) ? $data['software version'] : '',
            'hwVersion' => is_string($data['hardware version'] ?? null) ? $data['hardware version'] : '',
        ];

        if (isset($data['residual hardness']) && is_numeric($data['residual hardness'])) {
            $hardness = (int) $data['residual hardness'];
            $values['targetHardness'] = $hardness;
            $values['Hardness_Normal'] = $hardness;
        }

        if (is_string($data['water total'] ?? null)) {
            if (preg_match('/(\d+)/', $data['water total'], $matches) === 1) {
                $values['totalWater'] = (int) $matches[1];
            }
        } elseif (is_numeric($data['water total'] ?? null)) {
            $values['totalWater'] = (int) $data['water total'];
        }

        $this->decodeSaltVolume($data, $values, $typeDef->saltTankCapacityKg);
        $this->decodeDates($data, $values, $timestamp);
        $this->decodeHardnessUnit($data, $values);
        $this->decodeTableread0($data, $values);
        $this->decodeTableread1($data, $values);
        $this->decodeTableread2($data, $values);

        if ($waterSceneData !== null) {
            $this->decodeWaterScenes($waterSceneData, $values, $timestamp);
        }

        return new DeviceState(
            serialNumber: $serialNumber,
            deviceType: $deviceType,
            transport: TransportType::CloudOptisoft,
            online: $statusOk,
            timestamp: $timestamp,
            capabilities: $typeDef->capabilities,
            values: $values,
            rawRegisters: $data,
        );
    }

    /**
     * K9: Decodes Tableread 2[0] for i-soft plus.
     * MSB (bit 7) indicates valve closed; first set bit in 8-bit MSB-first string gives the reason.
     *
     * @return array{closed: bool, reason: string}
     */
    public static function decodeWaterstopByte(int $byte0): array
    {
        $closed = BinaryHelper::isBitSet($byte0, 7);
        $bits = str_pad(decbin($byte0 & 0xFF), 8, '0', STR_PAD_LEFT);

        // First '1' index in 8-bit string (0=MSB .. 7=LSB):
        // Check reason bits (indices 1..7)
        $reason = 'none';
        for ($i = 1; $i <= 7; $i++) {
            if ($bits[$i] === '1') {
                $reason = match ($i) {
                    1 => 'max_duration',
                    2 => 'max_flow',
                    3 => 'max_quantity',
                    5, 6 => 'leakage_sensor',
                    7 => 'waterstop_closed',
                    default => 'unknown',
                };
                break;
            }
        }

        if ($reason === 'none' && $closed) {
            $reason = 'waterstop_closed';
        }

        return [
            'closed' => $closed,
            'reason' => $reason,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $values
     */
    private function decodeSaltVolume(array $data, array &$values, int $saltTankCapacityKg): void
    {
        $rawSalt = is_string($data['GET_SALT_Volume'] ?? null) ? trim($data['GET_SALT_Volume']) : '';
        if ($rawSalt === '') {
            return;
        }

        $parts = preg_split('/\s+/', $rawSalt);
        if ($parts === false || count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return;
        }

        $grams = (int) $parts[0];
        $rangeDays = (int) $parts[1];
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
     * @param array<string, mixed> $data
     * @param array<string, mixed> $values
     */
    private function decodeDates(array $data, array &$values, int $timestamp): void
    {
        if (isset($data['init date']) && is_numeric($data['init date'])) {
            $initTs = (int) $data['init date'];
            if ($initTs > 0) {
                $values['InstallationDate'] = $initTs;
            }
        }

        if (isset($data['service date']) && is_numeric($data['service date'])) {
            $serviceTs = (int) $data['service date'];
            if ($serviceTs > 0) {
                $values['nextServiceDate'] = $serviceTs;
                $values['nextService'] = max(0, (int) floor(($serviceTs - $timestamp) / 86400));
            } else {
                $values['nextServiceDate'] = 0;
                $values['nextService'] = 0;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $values
     */
    private function decodeHardnessUnit(array $data, array &$values): void
    {
        if (isset($data['unit hardness']) && is_numeric($data['unit hardness'])) {
            $values['hardnessUnit'] = (int) $data['unit hardness'];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $values
     */
    private function decodeTableread0(array $data, array &$values): void
    {
        $t0 = is_array($data['Tableread 0'] ?? null) ? $data['Tableread 0'] : [];
        if (isset($t0[0]) && is_numeric($t0[0])) {
            $values['errorState'] = (int) $t0[0];
        }
        if (isset($t0[10]) && is_numeric($t0[10])) {
            $values['inputHardness'] = (float) $t0[10];
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $values
     */
    private function decodeTableread1(array $data, array &$values): void
    {
        $t1 = is_array($data['Tableread 1'] ?? null) ? $data['Tableread 1'] : [];
        if (isset($t1[0]) && is_numeric($t1[0])) {
            $values['Regeneration'] = ((int) $t1[0]) === 1;
        }
        if (isset($t1[30], $t1[31]) && is_numeric($t1[30]) && is_numeric($t1[31])) {
            $values['totalRegeneration'] = BinaryHelper::uint16LeFromBytes((int) $t1[30], (int) $t1[31]);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $values
     */
    private function decodeTableread2(array $data, array &$values): void
    {
        $t2 = is_array($data['Tableread 2'] ?? null) ? $data['Tableread 2'] : [];

        if (isset($t2[0]) && is_numeric($t2[0])) {
            $ws = self::decodeWaterstopByte((int) $t2[0]);
            $values['waterStop'] = $ws['closed'];
            $values['leakageReason'] = $ws['reason'];
        }

        if (isset($t2[10], $t2[11]) && is_numeric($t2[10]) && is_numeric($t2[11])) {
            $values['currentFlow'] = BinaryHelper::uint16LeFromBytes((int) $t2[10], (int) $t2[11]);
        }

        if (isset($t2[12], $t2[13]) && is_numeric($t2[12]) && is_numeric($t2[13])) {
            $maxFlow = BinaryHelper::uint16LeFromBytes((int) $t2[12], (int) $t2[13]);
            $values['wsMaxWaterFlow'] = $maxFlow > 5000 ? 0 : $maxFlow;
        }

        if (isset($t2[14], $t2[15]) && is_numeric($t2[14]) && is_numeric($t2[15])) {
            $maxQty = BinaryHelper::uint16LeFromBytes((int) $t2[14], (int) $t2[15]);
            $values['wsMaxQuantity'] = $maxQty > 3000 ? 0 : $maxQty;
        }

        if (isset($t2[16], $t2[17]) && is_numeric($t2[16]) && is_numeric($t2[17])) {
            $maxDuration = BinaryHelper::uint16LeFromBytes((int) $t2[16], (int) $t2[17]);
            $values['wsMaxPeriodOfUse'] = $maxDuration > 600 ? 0 : $maxDuration;
        }

        if (isset($t2[18]) && is_numeric($t2[18])) {
            $holidayMode = HolidayMode::fromOptiSoftCode((int) $t2[18]);
            $values['wsHolidayMode'] = $holidayMode->value;
            $values['holiday'] = $holidayMode !== HolidayMode::None;
        }
    }

    /**
     * @param array<string, mixed> $waterSceneData
     * @param array<string, mixed> $values
     */
    private function decodeWaterScenes(array $waterSceneData, array &$values, int $timestamp): void
    {
        $sceneSlug = is_string($waterSceneData['waterscene'] ?? null) ? $waterSceneData['waterscene'] : 'normal';
        $scene = WaterScene::fromApiSlug($sceneSlug);
        $values['activeScene'] = $scene->value;

        $remainingMinutes = 0;
        if (isset($waterSceneData['disable_time']) && is_numeric($waterSceneData['disable_time'])) {
            $disableTs = (int) $waterSceneData['disable_time'];
            if ($disableTs > $timestamp) {
                $remainingMinutes = (int) ceil(($disableTs - $timestamp) / 60.0);
            }
        }
        $values['remainingTime'] = $remainingMinutes;

        $sceneHardnessFields = [
            'waterscene_normal' => 'Hardness_Normal',
            'hardness_shower' => 'Hardness_Shower',
            'hardness_heater' => 'Hardness_Heater',
            'hardness_watering' => 'Hardness_Watering',
            'hardness_washing' => 'Hardness_Washing',
        ];
        foreach ($sceneHardnessFields as $sourceKey => $targetIdent) {
            if (isset($waterSceneData[$sourceKey]) && is_numeric($waterSceneData[$sourceKey])) {
                $values[$targetIdent] = (int) $waterSceneData[$sourceKey];
            }
        }

        $sceneTimeFields = [
            'waterscene_time' => 'Time_Shower',
            'waterscene_time_heater' => 'Time_Heater',
            'waterscene_time_garden' => 'Time_Watering',
            'waterscene_time_washing' => 'Time_Washing',
        ];
        foreach ($sceneTimeFields as $sourceKey => $targetIdent) {
            if (isset($waterSceneData[$sourceKey]) && is_numeric($waterSceneData[$sourceKey])) {
                $values[$targetIdent] = (int) $waterSceneData[$sourceKey];
            }
        }
    }
}
