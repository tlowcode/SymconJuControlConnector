<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Symcon;

use JuControl\Symcon\VariableCatalog;
use PHPUnit\Framework\TestCase;

final class LocalizationTest extends TestCase
{
    /**
     * Modellnamen in Select-Optionen sind sprachunabhängige Produktnamen.
     */
    private const UNTRANSLATED_MODEL_CAPTIONS = [
        'i-soft safe (0x33)',
        'i-soft safe (0x56)',
        'i-soft SAFE+ (0x57)',
        'i-soft K SAFE+ (0x42)',
        'i-soft K SAFE+ (0x51)',
        'i-soft K SAFE+ (0x67)',
        'i-soft plus',
    ];

    /**
     * Bestehende deutsche Variablennamen und Texte aus v1.3 müssen unverändert erhalten bleiben.
     */
    private const LEGACY_V13_GERMAN_TRANSLATIONS = [
        'Test Connection' => 'Teste Verbindung',
        'Update values' => 'Variablen updaten',
        'Wrong device type found!' => 'Falscher Geräte-Typ erkannt!',
        'Device is not online!' => 'Das Gerät ist nicht erreichbar!',
        'Device not found!' => 'Gerät nicht gefunden!',
        'Information incomplete' => 'Die Angaben sind noch unvollständig.',
        'Device Type' => 'Gerätetyp',
        'Please select device type' => 'Bitte wählen Sie den Gerätetyp aus',
        'Serial Number' => 'Gerätenummer',
        'No' => 'Nein',
        'Yes' => 'Ja',
        ' days' => ' Tage',
        ' liters' => ' Liter',
        ' minutes' => ' Minuten',
        ' hours' => ' Stunden',
        'Normal mode' => 'Normalbetrieb',
        'Shower' => 'Duschen',
        'Garden irrigation' => 'Gartenbewässerung',
        'Filling of heating' => 'Heizungsbefüllung',
        'Washing' => 'Waschen',
        'no holiday mode' => 'kein Urlaubsmodus',
        'Holiday mode 1' => 'Urlaubsmodus 1',
        'Holiday mode 2' => 'Urlaubsmodus 2',
        'Shut off water' => 'Wasser absperren',
        'Device type' => 'Geräte-Typ',
        'Device number' => 'Geräte-ID',
        'State' => 'Status',
        'Desired water hardness' => 'Ziel-Wasserhärte',
        'Input water hardness' => 'Rohwasserhärte',
        'Fill level salt' => 'Füllstand Salz',
        'Salt storage' => 'Salzvorrat',
        'Range salt storage' => 'Reichweite Salzvorrat',
        'Water flow' => 'Aktueller Durchfluss',
        'Water stop' => 'Wasserstop',
        'Regeneration' => 'Regeneration',
        'Max. Period of Use' => 'Max. Entnahmedauer',
        'Max. Quantity' => 'Max. Entnahmemenge',
        'Max. Water Flow' => 'Max. Wasserdurchfluss',
        'Holiday' => 'Urlaub',
        'Holiday mode' => 'Urlaubsmodus',
        'Sleep mode' => 'Sleepmodus',
        'Sleep mode duration' => 'Sleepmodusdauer',
        'Battery status' => 'Batteriezustand',
        'Battery runtime (H:MM:SS)' => 'Batterielaufzeit (H:MM:SS)',
        'Active water scene' => 'Aktive Wasserszene',
        'Software version' => 'Softwareversion Gerätesteuerung',
        'Hardware version' => 'Hardwareversion Gerätesteuerung',
        'Connectivity module version' => 'Connectivity-Modul Softwareversion',
        'Next service' => 'Nächste Wartung',
        'Safety-Modul' => 'Notstrommodul',
        'Total water quantity' => 'Gesamtwassermenge',
        'Total regeneration rate' => 'Gesamt-Regenerationszahl',
        'Number of services' => 'Anzahl Wartungen',
        'Installation Date' => 'Inbetriebnahmedatum',
        'Next Service Date' => 'Nächste Wartung',
        'Water scene hardness \'Normal\'' => 'Wasserszenenhärte \'Normal\'',
        'Water scene hardness \'Shower\'' => 'Wasserszenenhärte \'Duschen\'',
        'Water scene hardness \'Garden irrigation\'' => 'Wasserszenenhärte \'Gartenbewässerung\'',
        'Water scene hardness \'Filling of heating\'' => 'Wasserszenenhärte \'Heizungsbefüllung\'',
        'Water scene hardness \'Washing\'' => 'Wasserszenenhärte \'Waschen\'',
        'Water scene time \'Shower\'' => 'Wasserszenendauer \'Duschen\'',
        'Water scene time \'Garden irrigation\'' => 'Wasserszenendauer \'Gartenbewässerung\'',
        'Water scene time \'Filling of heating\'' => 'Wasserszenendauer \'Heizungsbefüllung\'',
        'Water scene time \'Washing\'' => 'Wasserszenendauer \'Waschen\'',
        'Remaining time scene' => 'Restlaufzeit Szene',
        'Error!' => 'Fehlgeschlagen!',
        'Success!' => 'Erfolgreich!',
    ];

    public function testAllVariableCatalogTextsHaveGermanTranslations(): void
    {
        $de = $this->loadGermanTranslations('JuControlDevice');

        foreach (VariableCatalog::all() as $definition) {
            $this->assertHasTranslation($de, $definition->name, 'JuControlDevice variable ' . $definition->ident);

            if ($definition->suffix !== null && str_starts_with($definition->suffix, '@')) {
                $suffixKey = ' ' . substr($definition->suffix, 1);
                $this->assertHasTranslation($de, $suffixKey, 'JuControlDevice suffix for ' . $definition->ident);
            }

            if ($definition->enumOptions !== null) {
                foreach ($definition->enumOptions as $option) {
                    $this->assertHasTranslation($de, $option['caption'], 'JuControlDevice enum option for ' . $definition->ident);
                }
            }
        }
    }

    public function testLegacyV13GermanTranslationsArePreserved(): void
    {
        $de = $this->loadGermanTranslations('JuControlDevice');

        foreach (self::LEGACY_V13_GERMAN_TRANSLATIONS as $english => $expectedGerman) {
            $this->assertArrayHasKey($english, $de, 'Missing v1.3 key: ' . $english);
            $this->assertSame($expectedGerman, $de[$english], 'v1.3 translation changed for: ' . $english);
        }
    }

    public function testAllModuleFormsAndTranslateCallsHaveGermanTranslations(): void
    {
        $modules = array_values(array_filter(
            ['JuControlCloudDiscovery', 'JuControlCloudGateway', 'JuControlDevice', 'JuControlConfigurator'],
            fn (string $dir): bool => is_dir($this->repoRoot() . '/' . $dir),
        ));

        $this->assertNotEmpty($modules);

        foreach ($modules as $module) {
            $de = $this->loadGermanTranslations($module);

            foreach ($this->extractFormTexts($module) as $text) {
                if (in_array($text, self::UNTRANSLATED_MODEL_CAPTIONS, true)) {
                    continue;
                }
                $this->assertHasTranslation($de, $text, $module . '/form.json');
            }

            foreach ($this->extractTranslateLiterals($module) as $text) {
                $this->assertHasTranslation($de, $text, $module . '/module.php');
            }
        }
    }

    /**
     * @param array<string, mixed> $translations
     */
    private function assertHasTranslation(array $translations, string $key, string $source): void
    {
        $this->assertArrayHasKey($key, $translations, sprintf('Missing German translation for "%s" (%s)', $key, $source));
        $this->assertIsString($translations[$key], sprintf('Non-string translation for "%s" (%s)', $key, $source));
        $this->assertNotSame('', trim($translations[$key]), sprintf('Empty German translation for "%s" (%s)', $key, $source));
    }

    /**
     * @return array<string, mixed>
     */
    private function loadGermanTranslations(string $module): array
    {
        $path = $this->repoRoot() . '/' . $module . '/locale.json';
        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded['translations']['de'] ?? null, $module . '/locale.json missing translations.de');

        return $decoded['translations']['de'];
    }

    /**
     * @return list<string>
     */
    private function extractFormTexts(string $module): array
    {
        $path = $this->repoRoot() . '/' . $module . '/form.json';
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $texts = [];
        $walk = static function (mixed $node) use (&$walk, &$texts): void {
            if (!is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if (($key === 'caption' || $key === 'label') && is_string($value) && $value !== '') {
                    $texts[] = $value;
                } elseif (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($decoded);

        return array_values(array_unique($texts));
    }

    /**
     * @return list<string>
     */
    private function extractTranslateLiterals(string $module): array
    {
        $php = (string) file_get_contents($this->repoRoot() . '/' . $module . '/module.php');
        preg_match_all('/->Translate\(([^)]+)\)/', $php, $calls);

        $literals = [];
        foreach ($calls[1] as $arg) {
            preg_match_all("/'((?:\\\\'|[^'])*)'/", $arg, $strings);
            foreach ($strings[1] as $raw) {
                $literals[] = str_replace("\\'", "'", $raw);
            }
        }

        return array_values(array_unique($literals));
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
