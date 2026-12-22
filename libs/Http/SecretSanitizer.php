<?php

declare(strict_types=1);

namespace JuControl\Http;

final class SecretSanitizer
{
    public const REDACTED = '***';

    /** @var list<string> */
    private const SENSITIVE_KEYS = [
        'password',
        'nohash',
        'token',
        'pass',
        'authorization',
        'cookie',
        'set-cookie',
    ];

    public static function sanitizeUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }

        $sanitized = preg_replace_callback(
            '/([?&])(password|nohash|token|pass)=([^&#]*)/i',
            static fn (array $matches): string => $matches[1] . $matches[2] . '=' . self::REDACTED,
            $url,
        );

        if ($sanitized === null) {
            return self::REDACTED;
        }

        // Mask userinfo in URLs like https://user:secret@host/path
        $sanitized = preg_replace(
            '#^(https?://)([^/@\s]+):([^/@\s]*)@#i',
            '$1$2:' . self::REDACTED . '@',
            $sanitized,
        );

        return $sanitized ?? self::REDACTED;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function sanitizeHeaders(array $headers): array
    {
        $sanitized = [];
        foreach ($headers as $name => $value) {
            if (self::isSensitiveKey($name)) {
                $sanitized[$name] = self::REDACTED;
            } else {
                $sanitized[$name] = $value;
            }
        }

        return $sanitized;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function sanitizeArray(array $data): array
    {
        $sanitized = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $sanitized[$key] = self::REDACTED;
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = self::sanitizeArray($value);
            } elseif (is_string($value)) {
                $sanitized[$key] = self::sanitizeString($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    public static function sanitizeString(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $result = preg_replace_callback(
            '/([?&])(password|nohash|token|pass)=([^&\s#"\']*)/i',
            static fn (array $matches): string => $matches[1] . $matches[2] . '=' . self::REDACTED,
            $text,
        );

        if ($result === null) {
            return self::REDACTED;
        }

        $result = preg_replace(
            '/\b(Authorization|Cookie|Set-Cookie)\s*:\s*[^\r\n]+/i',
            '$1: ' . self::REDACTED,
            $result,
        );

        if ($result === null) {
            return self::REDACTED;
        }

        $result = preg_replace(
            '/(["\']?(?:password|nohash|token|pass)["\']?\s*[:=]\s*)(["\'])([^"\']*)\2/i',
            '$1$2' . self::REDACTED . '$2',
            $result,
        );

        return $result ?? self::REDACTED;
    }

    public static function isSensitiveKey(string $key): bool
    {
        return in_array(strtolower(trim($key)), self::SENSITIVE_KEYS, true);
    }
}
