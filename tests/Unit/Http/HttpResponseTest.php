<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Http;

use JsonException;
use JuControl\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

final class HttpResponseTest extends TestCase
{
    public function testHeadersAreNormalizedCaseInsensitively(): void
    {
        $response = new HttpResponse(
            statusCode: 200,
            headers: ['Content-Type' => 'application/json', 'X-Test-Header' => ' value '],
            body: '{"status":"ok"}',
            durationMs: 12.5,
        );

        $this->assertSame('application/json', $response->getHeader('content-type'));
        $this->assertSame('application/json', $response->getHeader('CONTENT-TYPE'));
        $this->assertSame('value', $response->getHeader('x-test-header'));
        $this->assertNull($response->getHeader('x-missing'));
        $this->assertSame(12.5, $response->durationMs);
    }

    public function testStatusHelpers(): void
    {
        $ok = new HttpResponse(200, [], '');
        $this->assertTrue($ok->isSuccess());
        $this->assertFalse($ok->isAuthError());
        $this->assertFalse($ok->isRateLimited());

        $unauthorized = new HttpResponse(401, [], '');
        $this->assertFalse($unauthorized->isSuccess());
        $this->assertTrue($unauthorized->isAuthError());

        $forbidden = new HttpResponse(403, [], '');
        $this->assertTrue($forbidden->isAuthError());

        $rateLimited = new HttpResponse(429, ['Retry-After' => '5'], '');
        $this->assertTrue($rateLimited->isRateLimited());
        $this->assertSame(5, $rateLimited->getRetryAfterSeconds());
    }

    public function testRetryAfterParsesHttpDateAndHandlesInvalidValues(): void
    {
        $now = 1766060400;
        $futureDate = gmdate('D, d M Y H:i:s', $now + 30) . ' GMT';

        $response = new HttpResponse(429, ['Retry-After' => $futureDate], '');
        $this->assertSame(30, $response->getRetryAfterSeconds($now));

        $pastDate = gmdate('D, d M Y H:i:s', $now - 10) . ' GMT';
        $pastResponse = new HttpResponse(429, ['Retry-After' => $pastDate], '');
        $this->assertSame(0, $pastResponse->getRetryAfterSeconds($now));

        $invalidResponse = new HttpResponse(429, ['Retry-After' => 'not-a-date'], '');
        $this->assertNull($invalidResponse->getRetryAfterSeconds($now));

        $missingResponse = new HttpResponse(200, [], '');
        $this->assertNull($missingResponse->getRetryAfterSeconds($now));
    }

    public function testDecodeJsonReturnsArrayOrThrowsOnInvalidJson(): void
    {
        $response = new HttpResponse(200, [], '{"status":"ok","data":[1,2]}');
        $this->assertSame(['status' => 'ok', 'data' => [1, 2]], $response->decodeJson());

        $invalid = new HttpResponse(200, [], 'not json');
        $this->expectException(JsonException::class);
        $invalid->decodeJson();
    }
}
