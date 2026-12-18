<?php

declare(strict_types=1);

class WebClient
{
    private ?CurlHandle $ch = null;
    private string $cookie = '';

    public function Navigate(string $url, array $post = []): string|false
    {
        if ($this->ch === null) {
            $this->init();
        }

        curl_setopt($this->ch, CURLOPT_URL, $url);
        curl_setopt($this->ch, CURLOPT_COOKIE, $this->cookie);
        if (!empty($post)) {
            curl_setopt($this->ch, CURLOPT_POST, true);
            curl_setopt($this->ch, CURLOPT_POSTFIELDS, $post);
        } else {
            curl_setopt($this->ch, CURLOPT_HTTPGET, true);
        }
        $response = $this->exec();
        if ($response['Code'] !== 200) {
            return false;
        }
        return $response['Html'];
    }

    public function __construct()
    {
        $this->init();
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Separates raw cURL response into headers and body using CURLINFO_HEADER_SIZE.
     *
     * @return array{Headers: array<string, string>, Html: string}
     */
    public static function parseResponse(string $rawResponse, int $headerSize): array
    {
        $length = strlen($rawResponse);
        $clampedHeaderSize = max(0, min($headerSize, $length));

        $rawHeaders = substr($rawResponse, 0, $clampedHeaderSize);
        $html = substr($rawResponse, $clampedHeaderSize);

        $headers = [];
        $lines = preg_split('/\r\n|\r|\n/', trim($rawHeaders));
        if ($lines !== false) {
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, 'HTTP/')) {
                    continue;
                }
                $kv = explode(':', $line, 2);
                if (count($kv) === 2) {
                    $k = trim($kv[0]);
                    $v = trim($kv[1]);
                    if ($k !== '') {
                        $headers[$k] = $v;
                    }
                }
            }
        }

        return ['Headers' => $headers, 'Html' => $html];
    }

    private function init(): void
    {
        $this->ch = curl_init();
        curl_setopt($this->ch, CURLOPT_USERAGENT, 'Mozilla/6.0 (Windows NT 6.2; WOW64; rv:16.0.1) Gecko/20121011 Firefox/16.0.1');
        curl_setopt($this->ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($this->ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($this->ch, CURLINFO_HEADER_OUT, true);
        curl_setopt($this->ch, CURLOPT_HEADER, true);
        curl_setopt($this->ch, CURLOPT_AUTOREFERER, true);
        curl_setopt($this->ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($this->ch, CURLOPT_CONNECTTIMEOUT, 20);
        curl_setopt($this->ch, CURLOPT_TIMEOUT, 30);
    }

    /**
     * @return array{Code: int, Headers: array<string, string>, Html: string}
     */
    private function exec(): array
    {
        $headers = [];
        $html = '';

        $output = curl_exec($this->ch);
        $httpcode = (int) curl_getinfo($this->ch, CURLINFO_HTTP_CODE);

        if ($output !== false && $httpcode === 200) {
            $headerSize = (int) curl_getinfo($this->ch, CURLINFO_HEADER_SIZE);
            $parsed = self::parseResponse((string) $output, $headerSize);
            $headers = $parsed['Headers'];
            $html = $parsed['Html'];
        }

        if (!empty($headers['Set-Cookie'])) {
            $this->cookie = $headers['Set-Cookie'];
        }

        return ['Code' => $httpcode, 'Headers' => $headers, 'Html' => $html];
    }

    private function close(): void
    {
        $this->ch = null;
    }
}
