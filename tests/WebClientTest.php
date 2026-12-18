<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class WebClientTest extends TestCase
{
    public function testParseStandardResponse(): void
    {
        $headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nSet-Cookie: PHPSESSID=abc123; Path=/\r\n\r\n";
        $body = '{"status":"ok","data":[]}';
        $raw = $headers . $body;

        $parsed = WebClient::parseResponse($raw, strlen($headers));

        self::assertSame($body, $parsed['Html']);
        self::assertSame('application/json', $parsed['Headers']['Content-Type']);
        self::assertSame('PHPSESSID=abc123; Path=/', $parsed['Headers']['Set-Cookie']);
    }

    public function testParseResponseWith100Continue(): void
    {
        $headers = "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";
        $body = '{"status":"ok"}';
        $raw = $headers . $body;

        $parsed = WebClient::parseResponse($raw, strlen($headers));

        self::assertSame($body, $parsed['Html']);
        self::assertSame('application/json', $parsed['Headers']['Content-Type']);
    }

    public function testParseResponseWithRedirectChain(): void
    {
        $headers = "HTTP/1.1 301 Moved Permanently\r\nLocation: https://example.invalid/new\r\n\r\n"
            . "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Final: yes\r\n\r\n";
        $body = '{"status":"ok","redirected":true}';
        $raw = $headers . $body;

        $parsed = WebClient::parseResponse($raw, strlen($headers));

        self::assertSame($body, $parsed['Html']);
        self::assertSame('application/json', $parsed['Headers']['Content-Type']);
        self::assertSame('yes', $parsed['Headers']['X-Final']);
    }

    public function testParseHeadersContainingColonsInValue(): void
    {
        $headers = "HTTP/1.1 200 OK\r\nDate: Fri, 18 Dec 2026 12:34:56 GMT\r\nSet-Cookie: sid=xyz; Expires=Fri, 18 Dec 2026 13:34:56 GMT\r\n\r\n";
        $body = '{"status":"ok"}';
        $raw = $headers . $body;

        $parsed = WebClient::parseResponse($raw, strlen($headers));

        self::assertSame($body, $parsed['Html']);
        self::assertSame('Fri, 18 Dec 2026 12:34:56 GMT', $parsed['Headers']['Date']);
        self::assertSame('sid=xyz; Expires=Fri, 18 Dec 2026 13:34:56 GMT', $parsed['Headers']['Set-Cookie']);
    }

    public function testParseResponseClampsOutOfRangeHeaderSize(): void
    {
        $raw = '{"status":"ok"}';

        $parsedZero = WebClient::parseResponse($raw, 0);
        self::assertSame([], $parsedZero['Headers']);
        self::assertSame($raw, $parsedZero['Html']);

        $parsedOverflow = WebClient::parseResponse($raw, 9999);
        self::assertSame('', $parsedOverflow['Html']);
    }
}
