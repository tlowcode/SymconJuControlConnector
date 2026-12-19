<?php

declare(strict_types=1);

namespace JuControl\Tests\Meta;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class StoreComplianceTest extends TestCase
{
    private const MODULES = [
        'JuControlCloudDiscovery',
        'JuControlCloudGateway',
        'JuControlConfigurator',
        'JuControlDevice',
    ];

    private const FORBIDDEN_PATTERNS = [
        'new IPSModule(' => 'Legacy new IPSModule($id) hack is forbidden',
        'curl_close(' => 'curl_close() is deprecated in PHP 8.5',
        'IPS_CreateCategory(' => 'Modules must not create categories in user object tree',
        'IPS_CreateLink(' => 'Modules must not create links in user object tree',
        'IPS_LogMessage(' => 'Use $this->LogMessage() so that messages are linked to the instance',
    ];

    public function testEveryModuleHasDocumentationAndLocalization(): void
    {
        $root = $this->repoRoot();
        $this->assertFileExists($root . '/README.md');
        $this->assertFileExists($root . '/MIGRATION.md');
        $this->assertFileExists($root . '/CHANGELOG.md');

        foreach (self::MODULES as $module) {
            $readme = $root . '/' . $module . '/README.md';
            $this->assertFileExists($readme);
            $content = (string) file_get_contents($readme);
            $this->assertStringContainsString('## Deutsch', $content, $module . '/README.md missing German section');
            $this->assertStringContainsString('## English', $content, $module . '/README.md missing English section');

            $this->assertFileExists($root . '/' . $module . '/locale.json');
            $this->assertFileExists($root . '/' . $module . '/form.json');
            $this->assertFileExists($root . '/' . $module . '/module.json');
        }
    }

    public function testProductionCodeContainsNoForbiddenPatterns(): void
    {
        $directories = array_merge(['libs'], self::MODULES);
        foreach ($directories as $dir) {
            $fullDir = $this->repoRoot() . '/' . $dir;
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fullDir));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'json'], true)) {
                    continue;
                }

                $content = (string) file_get_contents($file->getPathname());
                foreach (self::FORBIDDEN_PATTERNS as $pattern => $reason) {
                    $this->assertStringNotContainsString(
                        $pattern,
                        $content,
                        sprintf('%s violates Store compliance: %s', $file->getPathname(), $reason),
                    );
                }
            }
        }
    }

    public function testFormColorsAreIntegers(): void
    {
        $colors = 0;
        foreach (self::MODULES as $module) {
            $form = json_decode((string) file_get_contents($this->repoRoot() . '/' . $module . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
            array_walk_recursive($form, function (mixed $value, int|string $key) use ($module, &$colors): void {
                if ($key === 'color') {
                    $colors++;
                    $this->assertIsInt($value, $module . '/form.json');
                }
            });
        }
        $this->assertGreaterThan(0, $colors);
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
