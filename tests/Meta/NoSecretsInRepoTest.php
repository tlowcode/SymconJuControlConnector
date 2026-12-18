<?php

declare(strict_types=1);

namespace JuControl\Tests\Meta;

use PHPUnit\Framework\TestCase;

final class NoSecretsInRepoTest extends TestCase
{
    public function testFixturesContainNoRealTokensOrCredentials(): void
    {
        $fixtures = glob($this->repoRoot() . '/tests/fixtures/*.json');
        $this->assertIsArray($fixtures);
        $this->assertNotEmpty($fixtures);

        foreach ($fixtures as $fixturePath) {
            $content = (string) file_get_contents($fixturePath);

            // Real myjudo.eu session tokens are 32-char lowercase hex strings in a "token" field
            $this->assertDoesNotMatchRegularExpression(
                '/"token"\s*:\s*"[0-9a-f]{32}"/i',
                $content,
                'Possible real session token found in ' . basename($fixturePath),
            );

            $this->assertDoesNotMatchRegularExpression(
                '/\b(password|nohash)\s*=\s*(?!\*{3})[^&\s"\']+/i',
                $content,
                'Possible plaintext credential found in ' . basename($fixturePath),
            );
        }
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
