<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Http;

use JuControl\Http\SecretSanitizer;
use PHPUnit\Framework\TestCase;

final class SecretSanitizerTest extends TestCase
{
    public function testSanitizeUrlMasksSensitiveQueryParameters(): void
    {
        $url = 'https://www.myjudo.eu/interface/?group=register&command=login&user=alice&password=md5hash123&nohash=plainSecret&token=abc987&pass=xyz';
        $sanitized = SecretSanitizer::sanitizeUrl($url);

        $this->assertStringContainsString('user=alice', $sanitized);
        $this->assertStringContainsString('password=***', $sanitized);
        $this->assertStringContainsString('nohash=***', $sanitized);
        $this->assertStringContainsString('token=***', $sanitized);
        $this->assertStringContainsString('pass=***', $sanitized);
        $this->assertStringNotContainsString('md5hash123', $sanitized);
        $this->assertStringNotContainsString('plainSecret', $sanitized);
        $this->assertStringNotContainsString('abc987', $sanitized);
        $this->assertStringNotContainsString('xyz', $sanitized);
    }

    public function testSanitizeUrlIsCaseInsensitiveAndMasksUserinfo(): void
    {
        $url = 'https://admin:superSecret@192.168.1.50/api/rest/FF00?Token=T123&PASSWORD=P456';
        $sanitized = SecretSanitizer::sanitizeUrl($url);

        $this->assertSame(
            'https://admin:***@192.168.1.50/api/rest/FF00?Token=***&PASSWORD=***',
            $sanitized,
        );
    }

    public function testSanitizeHeadersMasksAuthorizationAndCookies(): void
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Authorization' => 'Basic dXNlcjpzZWNyZXQ=',
            'Cookie' => 'session=secret-session-id',
            'Set-Cookie' => 'session=new-secret; HttpOnly',
            'X-Custom' => 'visible',
        ];

        $sanitized = SecretSanitizer::sanitizeHeaders($headers);

        $this->assertSame('application/json', $sanitized['Content-Type']);
        $this->assertSame('***', $sanitized['Authorization']);
        $this->assertSame('***', $sanitized['Cookie']);
        $this->assertSame('***', $sanitized['Set-Cookie']);
        $this->assertSame('visible', $sanitized['X-Custom']);
    }

    public function testSanitizeArrayMasksNestedSensitiveKeysAndValues(): void
    {
        $payload = [
            'user' => 'alice',
            'password' => 'topsecret',
            'nested' => [
                'token' => 'tok-123',
                'nohash' => 'raw-pw',
                'url' => 'https://example.test/?token=inline-tok&safe=1',
                'count' => 42,
            ],
        ];

        $sanitized = SecretSanitizer::sanitizeArray($payload);

        $this->assertSame('alice', $sanitized['user']);
        $this->assertSame('***', $sanitized['password']);
        $this->assertSame('***', $sanitized['nested']['token']);
        $this->assertSame('***', $sanitized['nested']['nohash']);
        $this->assertSame('https://example.test/?token=***&safe=1', $sanitized['nested']['url']);
        $this->assertSame(42, $sanitized['nested']['count']);
    }

    public function testSanitizeStringMasksHeadersQueryParamsAndJsonFields(): void
    {
        $text = "Authorization: Bearer my-jwt-token\nGET /?token=abc&nohash=def\n{\"password\":\"p123\",\"user\":\"bob\"}";
        $sanitized = SecretSanitizer::sanitizeString($text);

        $this->assertStringNotContainsString('my-jwt-token', $sanitized);
        $this->assertStringNotContainsString('abc', $sanitized);
        $this->assertStringNotContainsString('def', $sanitized);
        $this->assertStringNotContainsString('p123', $sanitized);
        $this->assertStringContainsString('Authorization: ***', $sanitized);
        $this->assertStringContainsString('"user":"bob"', $sanitized);
    }
}
