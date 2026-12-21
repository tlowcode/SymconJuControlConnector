<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Http;

use JuControl\Http\CurlHttpClient;
use JuControl\Http\HttpClientInterface;
use JuControl\Http\HttpException;
use JuControl\Http\HttpRequest;
use JuControl\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

final class CurlHttpClientTest extends TestCase
{
    public function testParseRawResponseHandlesRedirectChain(): void
    {
        $rawHeaders = "HTTP/1.1 302 Found\r\n"
            . "Location: https://www.myjudo.eu/interface/\r\n"
            . "X-Redirect-Header: old\r\n"
            . "\r\n"
            . "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/json\r\n"
            . "X-Final-Header: ok\r\n"
            . "\r\n";
        $body = '{"status":"ok"}';
        $raw = $rawHeaders . $body;

        [$headers, $parsedBody] = CurlHttpClient::parseRawResponse($raw, strlen($rawHeaders));

        $this->assertSame('application/json', $headers['content-type'] ?? null);
        $this->assertSame('ok', $headers['x-final-header'] ?? null);
        $this->assertArrayNotHasKey('x-redirect-header', $headers);
        $this->assertSame($body, $parsedBody);
    }

    public function testParseRawResponseHandles100Continue(): void
    {
        $rawHeaders = "HTTP/1.1 100 Continue\r\n"
            . "\r\n"
            . "HTTP/1.1 200 OK\r\n"
            . "Content-Type: text/plain\r\n"
            . "Retry-After: 2\r\n"
            . "\r\n";
        $body = 'accepted';
        $raw = $rawHeaders . $body;

        [$headers, $parsedBody] = CurlHttpClient::parseRawResponse($raw, strlen($rawHeaders));

        $this->assertSame('text/plain', $headers['content-type'] ?? null);
        $this->assertSame('2', $headers['retry-after'] ?? null);
        $this->assertSame($body, $parsedBody);
    }

    /**
     * Die Meldung landet im Meldungsprotokoll, deshalb darf sie weder Konto noch Seriennummer enthalten.
     */
    public function testNetworkErrorMessageContainsNoAccountData(): void
    {
        $client = new CurlHttpClient(defaultTimeout: 2, defaultConnectTimeout: 1);

        try {
            $client->send(HttpRequest::get('http://127.0.0.1:9/interface/?user=alice%40example.com&serial_number=12345678&nohash=secret123'));
            $this->fail('Expected HttpException was not thrown.');
        } catch (HttpException $e) {
            $this->assertGreaterThan(0, $e->curlErrno);
            $this->assertStringStartsWith(sprintf('HTTP request failed (http://127.0.0.1:9/interface/): [%d] ', $e->curlErrno), $e->getMessage());
            $this->assertStringNotContainsString('alice', $e->getMessage());
            $this->assertStringNotContainsString('12345678', $e->getMessage());
            $this->assertStringNotContainsString('secret123', $e->getMessage());
        }
    }

    public function testSendThrowsSanitizedHttpExceptionOnInvalidUrl(): void
    {
        $client = new CurlHttpClient(defaultTimeout: 2, defaultConnectTimeout: 1);
        $request = HttpRequest::get('invalid://host/path?password=secret123&token=tok456');

        try {
            $client->send($request);
            $this->fail('Expected HttpException to be thrown.');
        } catch (HttpException $e) {
            $this->assertGreaterThan(0, $e->curlErrno);
            $this->assertGreaterThanOrEqual(0.0, $e->durationMs);
            $this->assertStringNotContainsString('secret123', $e->getMessage());
            $this->assertStringNotContainsString('tok456', $e->getMessage());
            $this->assertStringNotContainsString('secret123', $e->sanitizedUrl);
            $this->assertStringContainsString('password=***', $e->sanitizedUrl);
        }
    }

    public function testMockedHttpClientInterfaceContract(): void
    {
        $expectedRequest = HttpRequest::post(
            url: 'https://www.myjudo.eu/interface/',
            body: '{"command":"status"}',
            headers: ['Content-Type' => 'application/json'],
        );
        $expectedResponse = new HttpResponse(
            statusCode: 200,
            headers: ['Content-Type' => 'application/json'],
            body: '{"status":"ok"}',
            durationMs: 4.2,
        );

        $mockClient = $this->createMock(HttpClientInterface::class);
        $mockClient->expects($this->once())
            ->method('send')
            ->with($this->callback(static function (HttpRequest $req): bool {
                return $req->method === 'POST'
                    && $req->url === 'https://www.myjudo.eu/interface/'
                    && $req->body === '{"command":"status"}';
            }))
            ->willReturn($expectedResponse);

        $response = $mockClient->send($expectedRequest);

        $this->assertTrue($response->isSuccess());
        $this->assertSame(['status' => 'ok'], $response->decodeJson());
    }
}
