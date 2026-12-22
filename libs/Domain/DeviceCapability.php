<?php

declare(strict_types=1);

namespace JuControl\Domain;

enum DeviceCapability: string
{
    case LeakageProtection = 'leakage_protection';
    case WaterScenes = 'water_scenes';
    case EmergencySupply = 'emergency_supply';
    case HolidayMode = 'holiday_mode';
    case SleepMode = 'sleep_mode';
    case MicroLeakTest = 'micro_leak_test';
    case SaltStockWrite = 'salt_stock_write';
    case RegenerationStart = 'regeneration_start';
    case BatteryTest = 'battery_test';
    case ConsumptionCharts = 'consumption_charts';
    case WaterTemperature = 'water_temperature';
    case LeakageReason = 'leakage_reason';
}
