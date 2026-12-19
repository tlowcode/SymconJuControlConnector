<?php

declare(strict_types=1);

namespace JuControl\Tests\Meta;

use JuControl\Protocol\DataFlow;
use PHPUnit\Framework\TestCase;

final class LibraryMetadataTest extends TestCase
{
    private const MODULES = [
        'JuControlCloudDiscovery',
        'JuControlCloudGateway',
        'JuControlConfigurator',
        'JuControlDevice',
    ];

    public function testLibraryJsonMeetsModuleStoreRequirements(): void
    {
        $path = $this->repoRoot() . '/library.json';
        $this->assertFileExists($path);

        /** @var array<string, mixed> $library */
        $library = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('{33990A95-A7B4-2E3D-3436-FEE9AF323594}', $library['id'] ?? null);
        $this->assertSame('JuControlConnector', $library['name'] ?? null);
        $this->assertNotSame('', trim((string) ($library['author'] ?? '')));
        $this->assertStringStartsWith('https://github.com/', (string) ($library['url'] ?? ''));
        $this->assertSame('9.0', $library['compatibility']['version'] ?? null);
        $this->assertSame('2.0', $library['version'] ?? null);
        $this->assertIsInt($library['build'] ?? null);
        $this->assertGreaterThanOrEqual(10, $library['build']);
        $this->assertIsInt($library['date'] ?? null);
        $this->assertGreaterThan(1_700_000_000, $library['date']);
    }

    public function testModuleJsonFilesHaveUniqueGuidsValidUrlsAndConsistentDataFlow(): void
    {
        $seenGuids = [];
        $seenPrefixes = [];

        foreach (self::MODULES as $module) {
            $path = $this->repoRoot() . '/' . $module . '/module.json';
            $this->assertFileExists($path);

            /** @var array<string, mixed> $meta */
            $meta = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            $guid = (string) ($meta['id'] ?? '');
            $prefix = (string) ($meta['prefix'] ?? '');
            $url = (string) ($meta['url'] ?? '');

            $this->assertMatchesRegularExpression('/^\{[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}\}$/', $guid, $module);
            $this->assertArrayNotHasKey($guid, $seenGuids, 'Duplicate module GUID: ' . $guid);
            $seenGuids[$guid] = $module;

            $this->assertNotSame('', $prefix, $module . ' missing prefix');
            $this->assertArrayNotHasKey($prefix, $seenPrefixes, 'Duplicate module prefix: ' . $prefix);
            $seenPrefixes[$prefix] = $module;

            $this->assertSame($module, $meta['name'] ?? null);
            $this->assertSame('JUDO', $meta['vendor'] ?? null);
            $this->assertStringStartsWith('https://github.com/', $url, $module . ' missing valid url');
        }

        // Verify DataFlow GUID consistency between Gateway, Device, and Configurator
        $gateway = $this->readModuleJson('JuControlCloudGateway');
        $device = $this->readModuleJson('JuControlDevice');
        $configurator = $this->readModuleJson('JuControlConfigurator');
        $discovery = $this->readModuleJson('JuControlCloudDiscovery');

        $this->assertSame(DataFlow::MODULE_CLOUD_GATEWAY, $gateway['id']);
        $this->assertSame(DataFlow::MODULE_DEVICE, $device['id']);
        $this->assertSame(DataFlow::MODULE_CONFIGURATOR, $configurator['id']);
        $this->assertSame(DataFlow::MODULE_CLOUD_DISCOVERY, $discovery['id']);

        $this->assertSame([DataFlow::GUID_GATEWAY_TO_CHILD], $gateway['childRequirements']);
        $this->assertSame([DataFlow::GUID_CHILD_TO_GATEWAY], $gateway['implemented']);

        $this->assertSame([DataFlow::GUID_CHILD_TO_GATEWAY], $device['parentRequirements']);
        $this->assertSame([DataFlow::GUID_GATEWAY_TO_CHILD], $device['implemented']);

        $this->assertSame([DataFlow::GUID_CHILD_TO_GATEWAY], $configurator['parentRequirements']);
        $this->assertSame([DataFlow::GUID_GATEWAY_TO_CHILD], $configurator['implemented']);
        $this->assertSame([], $discovery['parentRequirements']);
        $this->assertSame([], $discovery['childRequirements']);
        $this->assertSame([], $discovery['implemented']);
    }

    public function testEveryModuleHasSingleLocalizedAliasToAvoidDuplicateAddInstanceEntries(): void
    {
        foreach (self::MODULES as $module) {
            $meta = $this->readModuleJson($module);
            $aliases = $meta['aliases'] ?? [];
            $this->assertIsArray($aliases);
            $this->assertCount(
                1,
                $aliases,
                sprintf('%s/module.json must define exactly one alias so IP-Symcon does not list duplicates in Add Instance', $module),
            );

            $alias = (string) $aliases[0];
            $this->assertNotSame('', trim($alias), $module . ' alias must not be empty');

            /** @var array<string, mixed> $locale */
            $locale = json_decode(
                (string) file_get_contents($this->repoRoot() . '/' . $module . '/locale.json'),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
            $deTranslations = is_array($locale['translations']['de'] ?? null) ? $locale['translations']['de'] : [];
            $this->assertArrayHasKey(
                $alias,
                $deTranslations,
                sprintf('%s/locale.json must provide a German translation for alias "%s"', $module, $alias),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readModuleJson(string $module): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(
            (string) file_get_contents($this->repoRoot() . '/' . $module . '/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return $decoded;
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
