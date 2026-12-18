<?php

declare(strict_types=1);

namespace JuControl\Symcon;

use JuControl\Domain\DeviceTypeRegistry;

final readonly class VariableDefinition
{
    /**
     * @param list<string> $families
     * @param list<string> $actionFamilies
     * @param list<array{value: int|bool, caption: string}>|null $enumOptions
     */
    public function __construct(
        public string $ident,
        public string $name,
        public int $type,
        public string $presentation,
        public string $group,
        public array $families,
        public array $actionFamilies = [],
        public ?string $suffix = null,
        public int $min = 0,
        public int $max = 0,
        public int $step = 1,
        public int $digits = 0,
        public ?string $requires = null,
        public ?array $enumOptions = null,
    ) {
    }
}

final class VariableCatalog
{
    public const TYPE_BOOLEAN = 0;
    public const TYPE_INTEGER = 1;
    public const TYPE_FLOAT = 2;
    public const TYPE_STRING = 3;

    public const PRESENTATION_TEXT = 'text';
    public const PRESENTATION_VALUE = 'value';
    public const PRESENTATION_SLIDER = 'slider';
    public const PRESENTATION_ENUMERATION = 'enumeration';
    public const PRESENTATION_SWITCH = 'switch';
    public const PRESENTATION_DATE_TIME = 'datetime';

    public const FAMILY_SAFE = 'safe';
    public const FAMILY_PLUS = 'plus';

    private const BOTH = [self::FAMILY_SAFE, self::FAMILY_PLUS];
    private const SAFE = [self::FAMILY_SAFE];

    private const HOLIDAY_OPTIONS = [
        ['value' => 0, 'caption' => 'no holiday mode'],
        ['value' => 1, 'caption' => 'Holiday mode 1'],
        ['value' => 2, 'caption' => 'Holiday mode 2'],
        ['value' => 3, 'caption' => 'Shut off water'],
    ];

    private const SCENE_OPTIONS = [
        ['value' => 0, 'caption' => 'Normal mode'],
        ['value' => 1, 'caption' => 'Shower'],
        ['value' => 2, 'caption' => 'Filling of heating'],
        ['value' => 3, 'caption' => 'Garden irrigation'],
        ['value' => 4, 'caption' => 'Washing'],
    ];

    private const YES_NO_OPTIONS = [
        ['value' => false, 'caption' => 'No'],
        ['value' => true, 'caption' => 'Yes'],
    ];

    /**
     * Bekannte historische deutsche Standardnamen (v1.3 und frühere testing-v2-Stände),
     * damit die Migration sie sicher von benutzerdefinierten Namen unterscheiden kann.
     *
     * @var array<string, list<string>>
     */
    private const KNOWN_GERMAN_STANDARD_NAMES = [
        'deviceState' => ['Status'],
        'inputHardness' => ['Rohwasserhärte', 'Eingangs-Wasserhärte'],
        'targetHardness' => ['Ziel-Wasserhärte', 'Gewünschte Wasserhärte'],
        'saltLevel' => ['Salzvorrat'],
        'rangeSaltPercent' => ['Füllstand Salz'],
        'rangeSaltDays' => ['Reichweite Salzvorrat'],
        'currentFlow' => ['Aktueller Durchfluss', 'Wasserdurchfluss'],
        'wsMaxPeriodOfUse' => ['Max. Entnahmedauer', 'Max. Nutzungsdauer'],
        'wsMaxQuantity' => ['Max. Entnahmemenge', 'Max. Menge'],
        'wsMaxWaterFlow' => ['Max. Wasserdurchfluss', 'Max. Durchfluss'],
        'waterStop' => ['Wasserstop', 'Wasserstopp'],
        'Regeneration' => ['Regeneration'],
        'Hardness_Normal' => ["Wasserszenenhärte 'Normal'", "Wasserszene Härte 'Normal'"],
        'Hardness_Washing' => ["Wasserszenenhärte 'Waschen'", "Wasserszene Härte 'Waschen'"],
        'Hardness_Heater' => ["Wasserszenenhärte 'Heizungsbefüllung'", "Wasserszene Härte 'Heizung füllen'"],
        'Hardness_Watering' => ["Wasserszenenhärte 'Gartenbewässerung'", "Wasserszene Härte 'Bewässerung'"],
        'Hardness_Shower' => ["Wasserszenenhärte 'Duschen'", "Wasserszene Härte 'Duschen'"],
        'Time_Washing' => ["Wasserszenendauer 'Waschen'", "Wasserszene Zeit 'Waschen'"],
        'Time_Heater' => ["Wasserszenendauer 'Heizungsbefüllung'", "Wasserszene Zeit 'Heizung füllen'"],
        'Time_Watering' => ["Wasserszenendauer 'Gartenbewässerung'", "Wasserszene Zeit 'Bewässerung'"],
        'Time_Shower' => ["Wasserszenendauer 'Duschen'", "Wasserszene Zeit 'Duschen'"],
        'InstallationDate' => ['Inbetriebnahmedatum', 'Installationsdatum'],
        'nextServiceDate' => ['Nächste Wartung', 'Nächstes Wartungsdatum'],
        'totalWater' => ['Gesamtwassermenge', 'Gesamte Wassermenge'],
        'totalRegeneration' => ['Gesamt-Regenerationszahl', 'Gesamtzahl Regenerationen'],
        'deviceType' => ['Geräte-Typ', 'Gerätetyp'],
        'deviceSN' => ['Gerätenummer'],
        'swVersion' => ['Softwareversion Gerätesteuerung', 'Softwareversion'],
        'hwVersion' => ['Hardwareversion Gerätesteuerung', 'Hardwareversion'],
        'activeScene' => ['Aktive Wasserszene'],
        'deviceID' => ['Geräte-ID', 'Gerätenummer (intern)'],
        'wsHolidayMode' => ['Urlaubsmodus'],
        'holiday' => ['Urlaub'],
        'sleepMode' => ['Sleepmodus', 'Schlafmodus'],
        'wsSleepModeDuration' => ['Sleepmodusdauer', 'Dauer Schlafmodus'],
        'batteryState' => ['Batteriezustand', 'Batteriestatus'],
        'batteryRuntime' => ['Batterielaufzeit (H:MM:SS)'],
        'ccuVersion' => ['Connectivity-Modul Softwareversion', 'Version Kommunikationsmodul'],
        'nextService' => ['Nächste Wartung'],
        'hasEmergencySupply' => ['Notstrommodul', 'Sicherheitsmodul'],
        'totalService' => ['Anzahl Wartungen'],
        'remainingTime' => ['Restlaufzeit Szene', 'Restzeit Szene'],
        'setSaltStock' => ['Salzvorrat setzen'],
        'leakageReason' => ['Leckage-Grund'],
        'activeWarning' => ['Aktive Warnung'],
        'waterToday' => ['Wasserverbrauch heute'],
        'waterYesterday' => ['Wasserverbrauch gestern'],
        'upsOnBattery' => ['Notstrom: Batteriebetrieb'],
        'upsLowBattery' => ['Batterie schwach'],
        'batteryVoltage' => ['Batteriespannung'],
        'startBatteryTest' => ['Batterietest starten'],
        'softWaterTotal' => ['Weichwassermenge gesamt'],
        'operatingHours' => ['Betriebsstunden'],
        'requestedServices' => ['Angeforderte Wartungen'],
        'dataStale' => ['Daten veraltet'],
        'firmwareUpdateAvailable' => ['Firmware-Update verfügbar'],
        'hardnessUnit' => ['Härte-Einheit'],
        'leakageProtectionDisabled' => ['Leckageschutz deaktiviert'],
        'microLeakAuto' => ['Mikroleckage automatisch'],
        'microLeakAction' => ['Mikroleckage-Reaktion (schließen)'],
        'microLeakDetected' => ['Mikroleckage erkannt'],
        'startMicroLeakTest' => ['Mikroleckage-Test starten'],
    ];

    /**
     * Reihenfolge entspricht der v1.3-Registrierung. Die ersten 42 Einträge sind die v1.3-Idents
     * (Common 30 + i-soft SAFE+ 12) und behalten Typ und Ident unverändert.
     *
     * @return list<VariableDefinition>
     */
    public static function all(): array
    {
        return [
            new VariableDefinition(ident: 'deviceState', name: 'State', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'core', families: self::BOTH),
            new VariableDefinition(ident: 'inputHardness', name: 'Input water hardness', type: self::TYPE_FLOAT, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::BOTH, suffix: ' °dH', digits: 1),
            new VariableDefinition(ident: 'targetHardness', name: 'Desired water hardness', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'core', families: self::BOTH, suffix: ' °dH', min: 0, max: 50, step: 1),
            new VariableDefinition(ident: 'saltLevel', name: 'Salt storage', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::BOTH, suffix: ' kg'),
            new VariableDefinition(ident: 'rangeSaltPercent', name: 'Fill level salt', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::BOTH, suffix: '%'),
            new VariableDefinition(ident: 'rangeSaltDays', name: 'Range salt storage', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::BOTH, suffix: '@days'),
            new VariableDefinition(ident: 'currentFlow', name: 'Water flow', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::BOTH, suffix: ' l/h'),
            new VariableDefinition(ident: 'wsMaxPeriodOfUse', name: 'Max. Period of Use', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'core', families: self::BOTH, actionFamilies: self::BOTH, suffix: '@minutes', min: 0, max: 600, step: 10),
            new VariableDefinition(ident: 'wsMaxQuantity', name: 'Max. Quantity', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'core', families: self::BOTH, actionFamilies: self::BOTH, suffix: ' l', min: 0, max: 3000, step: 100),
            new VariableDefinition(ident: 'wsMaxWaterFlow', name: 'Max. Water Flow', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'core', families: self::BOTH, actionFamilies: self::BOTH, suffix: ' l/h', min: 0, max: 5000, step: 100),
            new VariableDefinition(ident: 'waterStop', name: 'Water stop', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'core', families: self::BOTH, actionFamilies: self::BOTH),
            new VariableDefinition(ident: 'Regeneration', name: 'Regeneration', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'core', families: self::BOTH, actionFamilies: self::SAFE),
            new VariableDefinition(ident: 'Hardness_Normal', name: 'Water scene hardness \'Normal\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: ' °dH', min: 0, max: 50, step: 1),
            new VariableDefinition(ident: 'Hardness_Washing', name: 'Water scene hardness \'Washing\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: ' °dH', min: 0, max: 50, step: 1),
            new VariableDefinition(ident: 'Hardness_Heater', name: 'Water scene hardness \'Filling of heating\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: ' °dH', min: 0, max: 50, step: 1),
            new VariableDefinition(ident: 'Hardness_Watering', name: 'Water scene hardness \'Garden irrigation\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: ' °dH', min: 0, max: 50, step: 1),
            new VariableDefinition(ident: 'Hardness_Shower', name: 'Water scene hardness \'Shower\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: ' °dH', min: 0, max: 50, step: 1),
            new VariableDefinition(ident: 'Time_Washing', name: 'Water scene time \'Washing\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: '@hours', min: 0, max: 10, step: 1),
            new VariableDefinition(ident: 'Time_Heater', name: 'Water scene time \'Filling of heating\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: '@hours', min: 0, max: 10, step: 1),
            new VariableDefinition(ident: 'Time_Watering', name: 'Water scene time \'Garden irrigation\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: '@hours', min: 0, max: 10, step: 1),
            new VariableDefinition(ident: 'Time_Shower', name: 'Water scene time \'Shower\'', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'water_scenes', families: self::BOTH, actionFamilies: self::BOTH, suffix: '@hours', min: 0, max: 10, step: 1),
            new VariableDefinition(ident: 'InstallationDate', name: 'Installation Date', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_DATE_TIME, group: 'core', families: self::BOTH),
            new VariableDefinition(ident: 'nextServiceDate', name: 'Next Service Date', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_DATE_TIME, group: 'core', families: self::BOTH),
            new VariableDefinition(ident: 'totalWater', name: 'Total water quantity', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::BOTH, suffix: '@liters'),
            new VariableDefinition(ident: 'totalRegeneration', name: 'Total regeneration rate', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::BOTH),
            new VariableDefinition(ident: 'deviceType', name: 'Device type', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'core', families: self::BOTH),
            new VariableDefinition(ident: 'deviceSN', name: 'Serial Number', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'core', families: self::BOTH),
            new VariableDefinition(ident: 'swVersion', name: 'Software version', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'core', families: self::BOTH),
            new VariableDefinition(ident: 'hwVersion', name: 'Hardware version', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'core', families: self::BOTH),
            new VariableDefinition(ident: 'activeScene', name: 'Active water scene', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_ENUMERATION, group: 'water_scenes', families: self::BOTH, actionFamilies: self::SAFE, enumOptions: self::SCENE_OPTIONS),
            new VariableDefinition(ident: 'deviceID', name: 'Device number', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'core', families: self::SAFE),
            new VariableDefinition(ident: 'wsHolidayMode', name: 'Holiday mode', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_ENUMERATION, group: 'core', families: self::SAFE, actionFamilies: self::SAFE, enumOptions: self::HOLIDAY_OPTIONS),
            new VariableDefinition(ident: 'holiday', name: 'Holiday', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'core', families: self::SAFE, actionFamilies: self::SAFE),
            new VariableDefinition(ident: 'sleepMode', name: 'Sleep mode', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'core', families: self::SAFE, actionFamilies: self::SAFE),
            new VariableDefinition(ident: 'wsSleepModeDuration', name: 'Sleep mode duration', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'core', families: self::SAFE, actionFamilies: self::SAFE, suffix: '@hours', min: 1, max: 10, step: 1),
            new VariableDefinition(ident: 'batteryState', name: 'Battery status', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::SAFE, suffix: '%'),
            new VariableDefinition(ident: 'batteryRuntime', name: 'Battery runtime (H:MM:SS)', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'core', families: self::SAFE),
            new VariableDefinition(ident: 'ccuVersion', name: 'Connectivity module version', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'core', families: self::SAFE),
            new VariableDefinition(ident: 'nextService', name: 'Next service', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::SAFE, suffix: '@days'),
            new VariableDefinition(ident: 'hasEmergencySupply', name: 'Safety-Modul', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_ENUMERATION, group: 'core', families: self::SAFE, enumOptions: self::YES_NO_OPTIONS),
            new VariableDefinition(ident: 'totalService', name: 'Number of services', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::SAFE),
            new VariableDefinition(ident: 'remainingTime', name: 'Remaining time scene', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'core', families: self::SAFE, suffix: '@minutes'),

            // v2.0-Erweiterungen (F1, F3, F4, F5, F6, F7, F8, F10, F11)
            new VariableDefinition(ident: 'setSaltStock', name: 'Set salt stock', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_SLIDER, group: 'core', families: self::SAFE, actionFamilies: self::SAFE, suffix: ' kg', min: 0, max: 50, step: 1),
            new VariableDefinition(ident: 'leakageReason', name: 'Leakage reason', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'leakage_details', families: self::SAFE),
            new VariableDefinition(ident: 'activeWarning', name: 'Active warning', type: self::TYPE_STRING, presentation: self::PRESENTATION_TEXT, group: 'leakage_details', families: self::SAFE),
            new VariableDefinition(ident: 'waterToday', name: 'Water today', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'statistics', families: self::SAFE, suffix: '@liters'),
            new VariableDefinition(ident: 'waterYesterday', name: 'Water yesterday', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'statistics', families: self::SAFE, suffix: '@liters'),
            new VariableDefinition(ident: 'upsOnBattery', name: 'Supply on battery', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'emergency_supply', families: self::SAFE, requires: 'emergency_supply'),
            new VariableDefinition(ident: 'upsLowBattery', name: 'Battery low', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'emergency_supply', families: self::SAFE, requires: 'emergency_supply'),
            new VariableDefinition(ident: 'batteryVoltage', name: 'Battery voltage', type: self::TYPE_FLOAT, presentation: self::PRESENTATION_VALUE, group: 'emergency_supply', families: self::SAFE, requires: 'emergency_supply', suffix: ' V', digits: 1),
            new VariableDefinition(ident: 'startBatteryTest', name: 'Start battery test', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'emergency_supply', families: self::SAFE, actionFamilies: self::SAFE, requires: 'emergency_supply'),
            new VariableDefinition(ident: 'softWaterTotal', name: 'Soft water total', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'diagnostics', families: self::SAFE, suffix: '@liters'),
            new VariableDefinition(ident: 'operatingHours', name: 'Operating hours', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'diagnostics', families: self::SAFE, suffix: '@hours'),
            new VariableDefinition(ident: 'requestedServices', name: 'Requested services', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'diagnostics', families: self::SAFE),
            new VariableDefinition(ident: 'dataStale', name: 'Data outdated', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'diagnostics', families: self::SAFE),
            new VariableDefinition(ident: 'firmwareUpdateAvailable', name: 'Firmware update available', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'diagnostics', families: self::SAFE),
            new VariableDefinition(ident: 'hardnessUnit', name: 'Hardness unit', type: self::TYPE_INTEGER, presentation: self::PRESENTATION_VALUE, group: 'diagnostics', families: self::SAFE),
            new VariableDefinition(ident: 'leakageProtectionDisabled', name: 'Leakage protection disabled', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'diagnostics', families: self::SAFE),
            new VariableDefinition(ident: 'microLeakAuto', name: 'Micro leakage automatic', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'micro_leak', families: self::SAFE, actionFamilies: self::SAFE, requires: 'leakage_protection'),
            new VariableDefinition(ident: 'microLeakAction', name: 'Micro leakage reaction (close)', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'micro_leak', families: self::SAFE, actionFamilies: self::SAFE, requires: 'leakage_protection'),
            new VariableDefinition(ident: 'microLeakDetected', name: 'Micro leakage detected', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'micro_leak', families: self::SAFE, requires: 'leakage_protection'),
            new VariableDefinition(ident: 'startMicroLeakTest', name: 'Start micro leakage test', type: self::TYPE_BOOLEAN, presentation: self::PRESENTATION_SWITCH, group: 'micro_leak', families: self::SAFE, actionFamilies: self::SAFE, requires: 'leakage_protection'),
        ];
    }

    /**
     * @return list<VariableDefinition>
     */
    public static function forFamily(string $family): array
    {
        return array_values(array_filter(
            self::all(),
            static fn (VariableDefinition $definition): bool => in_array($family, $definition->families, true),
        ));
    }

    public static function byIdent(string $ident): ?VariableDefinition
    {
        foreach (self::all() as $definition) {
            if ($definition->ident === $ident) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * K6/F16: i-soft safe, SAFE+ und K SAFE+ teilen sich eine Variablenfamilie.
     */
    public static function familyKey(string $typeCode): ?string
    {
        $trimmed = trim($typeCode);
        if ($trimmed === '') {
            return null;
        }
        if (DeviceTypeRegistry::isISoftSafeCompatible($trimmed)) {
            return self::FAMILY_SAFE;
        }
        if (DeviceTypeRegistry::isOptiSoftCompatible($trimmed)) {
            return self::FAMILY_PLUS;
        }

        return null;
    }

    public static function isKnownDefaultName(VariableDefinition $definition, string $currentName, string $translatedName): bool
    {
        $trimmed = trim($currentName);
        if ($trimmed === '' || $trimmed === $definition->name || $trimmed === $translatedName || $trimmed === $definition->ident) {
            return true;
        }

        return in_array($trimmed, self::KNOWN_GERMAN_STANDARD_NAMES[$definition->ident] ?? [], true);
    }
}
