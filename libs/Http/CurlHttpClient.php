<?php

declare(strict_types=1);

namespace JuControl\Http;

final class CurlHttpClient implements HttpClientInterface
{
    public function __construct(
        private readonly int $defaultTimeout = 10,
        private readonly int $defaultConnectTimeout = 5,
        private readonly bool $defaultVerifySsl = true,
        private readonly bool $followRedirects = true,
    ) {
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $sanitizedUrl = SecretSanitizer::sanitizeUrl($request->url);
        $ch = curl_init();

        if ($ch === false) {
            throw new HttpException(
                message: 'Failed to initialize cURL handle.',
                curlErrno: 0,
                durationMs: 0.0,
                sanitizedUrl: $sanitizedUrl,
            );
        }

        $method = strtoupper($request->method);
        $timeout = $request->timeout ?? $this->defaultTimeout;
        $connectTimeout = $request->connectTimeout ?? $this->defaultConnectTimeout;
        $verifySsl = $request->verifySsl ?? $this->defaultVerifySsl;

        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => $this->followRedirects,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $request->body ?? '';
        } elseif ($method === 'GET') {
            $options[CURLOPT_HTTPGET] = true;
        } else {
            $options[CURLOPT_CUSTOMREQUEST] = $method;
            if ($request->body !== null) {
                $options[CURLOPT_POSTFIELDS] = $request->body;
            }
        }

        if ($headerLines !== []) {
            $options[CURLOPT_HTTPHEADER] = $headerLines;
        }

        if ($request->basicAuthUser !== null) {
            $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $options[CURLOPT_USERPWD] = $request->basicAuthUser . ':' . ($request->basicAuthPassword ?? '');
        }

        curl_setopt_array($ch, $options);

        $startTime = hrtime(true);
        $rawResponse = curl_exec($ch);
        $durationMs = (hrtime(true) - $startTime) / 1_000_000.0;

        if (!is_string($rawResponse)) {
            $errno = curl_errno($ch);
            $error = SecretSanitizer::sanitizeString(curl_error($ch));

            // The message ends up in the message log: no query, it contains the account name and serial number
            throw new HttpException(
                message: sprintf('HTTP request failed (%s): [%d] %s', explode('?', $sanitizedUrl, 2)[0], $errno, $error),
                curlErrno: $errno,
                durationMs: $durationMs,
                sanitizedUrl: $sanitizedUrl,
            );
        }

        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        [$headers, $body] = self::parseRawResponse($rawResponse, $headerSize);

        return new HttpResponse(
            statusCode: $statusCode,
            headers: $headers,
            body: $body,
            durationMs: $durationMs,
        );
    }

    /**
     * Splits a raw cURL response (with CURLOPT_HEADER enabled) into the final
     * response headers and body, properly handling redirect chains and 100 Continue.
     *
     * @return array{0: array<string, string>, 1: string}
     */
    public static function parseRawResponse(string $rawResponse, int $headerSize): array
    {
        $clampedHeaderSize = max(0, min($headerSize, strlen($rawResponse)));
        $rawHeaders = substr($rawResponse, 0, $clampedHeaderSize);
        $body = substr($rawResponse, $clampedHeaderSize);

        return [self::parseHeaders($rawHeaders), $body];
    }

    /**
     * Parses raw HTTP header blocks and returns normalized headers from the final block.
     *
     * @return array<string, string>
     */
    public static function parseHeaders(string $rawHeaders): array
    {
        $trimmed = trim($rawHeaders);
        if ($trimmed === '') {
            return [];
        }

        $blocks = preg_split("/\r?\n\r?\n/", $trimmed);
        if ($blocks === false || $blocks === []) {
            return [];
        }

        $finalBlock = end($blocks);
        if (!is_string($finalBlock)) {
            return [];
        }

        $headers = [];
        $lines = preg_split("/\r?\n/", $finalBlock);
        if ($lines === false) {
            return [];
        }

        foreach ($lines as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) {
                continue;
            }

            $name = strtolower(trim(substr($line, 0, $colonPos)));
            $value = trim(substr($line, $colonPos + 1));

            if ($name === '') {
                continue;
            }

            if (isset($headers[$name])) {
                $headers[$name] .= ', ' . $value;
            } else {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }
}
