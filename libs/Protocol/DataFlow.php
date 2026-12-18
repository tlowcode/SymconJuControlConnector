<?php

declare(strict_types=1);

namespace JuControl\Protocol;

use JsonException;

final class DataFlow
{
    // Module GUIDs
    public const MODULE_CLOUD_GATEWAY = '{9CBCD093-6002-433B-8E05-87E2C70FA945}';
    public const MODULE_DEVICE = '{017837A8-4FBD-DA9C-8A3A-EEE53D12DA69}';
    public const MODULE_CONFIGURATOR = '{13079C5C-50D3-4377-8302-A5B371BAD72D}';
    public const MODULE_CLOUD_DISCOVERY = '{A5C1F42D-8B6E-49A1-9E3B-6D2C8A7F1E40}';
    public const MODULE_LOCAL_GATEWAY = '{C6C4CD32-0636-4F21-AE0B-3C8C0D61261B}';

    // DataFlow GUIDs
    public const GUID_CHILD_TO_GATEWAY = '{26AC4C0F-64ED-4EA2-991B-ADD19D8D579F}';
    public const GUID_GATEWAY_TO_CHILD = '{20C628B1-B64D-4E42-B73A-ADD96380DCDD}';

    // Downward Actions (Gateway -> Child)
    public const ACTION_STATE_UPDATE = 'StateUpdate';
    public const ACTION_DEVICE_STATUS = 'DeviceStatus';
    public const ACTION_GATEWAY_STATUS = 'GatewayStatus';

    // Upward Actions (Child / Configurator -> Gateway)
    public const ACTION_GET_DEVICES = 'GetDevices';
    public const ACTION_GET_DEVICE_STATE = 'GetDeviceState';
    public const ACTION_EXECUTE_COMMAND = 'ExecuteCommand';
    public const ACTION_REQUEST_REFRESH = 'RequestRefresh';
    public const ACTION_TEST_CONNECTION = 'TestConnection';

    // Normalized Command Constants
    public const CMD_SET_WATER_STOP = 'set_water_stop';
    public const CMD_START_REGENERATION = 'start_regeneration';
    public const CMD_SET_HARDNESS_NORMAL = 'set_hardness_normal';
    public const CMD_SET_SCENE_HARDNESS = 'set_scene_hardness';
    public const CMD_SET_SCENE_DURATION = 'set_scene_duration';
    public const CMD_SET_ACTIVE_SCENE = 'set_active_scene';
    public const CMD_SET_MAX_PERIOD_OF_USE = 'set_max_period_of_use';
    public const CMD_SET_MAX_QUANTITY = 'set_max_quantity';
    public const CMD_SET_MAX_WATER_FLOW = 'set_max_water_flow';
    public const CMD_SET_HOLIDAY_MODE = 'set_holiday_mode';
    public const CMD_SET_HOLIDAY_ACTIVE = 'set_holiday_active';
    public const CMD_SET_SLEEP_MODE = 'set_sleep_mode';
    public const CMD_SET_SLEEP_MODE_DURATION = 'set_sleep_mode_duration';
    public const CMD_SET_SALT_STOCK = 'set_salt_stock';
    public const CMD_START_BATTERY_TEST = 'start_battery_test';
    public const CMD_START_MICRO_LEAK_TEST = 'start_micro_leak_test';
    public const CMD_SET_MICRO_LEAK_CONFIG = 'set_micro_leak_config';
    public const CMD_CONFIRM_WARNING = 'confirm_warning';

    /**
     * @param array<string, mixed> $payload
     * @throws JsonException
     */
    public static function encodeToParent(string $action, array $payload = []): string
    {
        return json_encode(
            array_merge(
                [
                    'DataID' => self::GUID_CHILD_TO_GATEWAY,
                    'Action' => $action,
                ],
                $payload,
            ),
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @throws JsonException
     */
    public static function encodeToChildren(string $action, array $payload = []): string
    {
        return json_encode(
            array_merge(
                [
                    'DataID' => self::GUID_GATEWAY_TO_CHILD,
                    'Action' => $action,
                ],
                $payload,
            ),
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @return array<string, mixed>
     * @throws JsonException
     */
    public static function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new JsonException('Expected JSON object payload.');
        }

        return $decoded;
    }
}
