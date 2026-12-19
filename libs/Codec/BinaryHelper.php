<?php

declare(strict_types=1);

namespace JuControl\Codec;

use InvalidArgumentException;

final class BinaryHelper
{
    public static function uint16LeFromBytes(int $low, int $high): int
    {
        return (($high & 0xFF) << 8) | ($low & 0xFF);
    }

    public static function uint16LeFromHex(string $hex): int
    {
        $clean = self::cleanHex($hex);
        if (strlen($clean) < 4) {
            throw new InvalidArgumentException('Expected at least 4 hex characters for uint16 LE.');
        }

        $bin = hex2bin(substr($clean, 0, 4));
        if ($bin === false) {
            throw new InvalidArgumentException('Invalid hex string for uint16 LE.');
        }

        /** @var array{1: int}|false $unpacked */
        $unpacked = unpack('v', $bin);
        if ($unpacked === false) {
            throw new InvalidArgumentException('Failed to unpack uint16 LE.');
        }

        return $unpacked[1];
    }

    public static function uint32LeFromHex(string $hex): int
    {
        $clean = self::cleanHex($hex);
        if (strlen($clean) < 8) {
            throw new InvalidArgumentException('Expected at least 8 hex characters for uint32 LE.');
        }

        $bin = hex2bin(substr($clean, 0, 8));
        if ($bin === false) {
            throw new InvalidArgumentException('Invalid hex string for uint32 LE.');
        }

        /** @var array{1: int}|false $unpacked */
        $unpacked = unpack('V', $bin);
        if ($unpacked === false) {
            throw new InvalidArgumentException('Failed to unpack uint32 LE.');
        }

        return $unpacked[1];
    }

    public static function uint32BeFromHex(string $hex): int
    {
        $clean = self::cleanHex($hex);
        if (strlen($clean) < 8) {
            throw new InvalidArgumentException('Expected at least 8 hex characters for uint32 BE.');
        }

        $bin = hex2bin(substr($clean, 0, 8));
        if ($bin === false) {
            throw new InvalidArgumentException('Invalid hex string for uint32 BE.');
        }

        /** @var array{1: int}|false $unpacked */
        $unpacked = unpack('N', $bin);
        if ($unpacked === false) {
            throw new InvalidArgumentException('Failed to unpack uint32 BE.');
        }

        return $unpacked[1];
    }

    public static function encodeUint16LeHex(int $value): string
    {
        if ($value < 0 || $value > 0xFFFF) {
            throw new InvalidArgumentException(sprintf('uint16 value out of range (0..65535): %d', $value));
        }

        return bin2hex(pack('v', $value));
    }

    /**
     * Converts a hex string (optionally with a register prefix like "0:" / "1:" / "2:")
     * into a 0-indexed list of byte integers (0..255). Returns an empty list on invalid input.
     *
     * @return list<int>
     */
    public static function hexToBytes(string $hex): array
    {
        $clean = self::cleanHex(self::stripRegisterPrefix($hex));
        if ($clean === '' || (strlen($clean) % 2) !== 0 || !ctype_xdigit($clean)) {
            return [];
        }

        $bin = hex2bin($clean);
        if ($bin === false) {
            return [];
        }

        /** @var array<int, int>|false $unpacked */
        $unpacked = unpack('C*', $bin);
        if ($unpacked === false) {
            return [];
        }

        return array_values($unpacked);
    }

    public static function stripRegisterPrefix(string $raw): string
    {
        $trimmed = trim($raw);
        $colonPos = strpos($trimmed, ':');
        if ($colonPos !== false && $colonPos <= 2) {
            return substr($trimmed, $colonPos + 1);
        }

        return $trimmed;
    }

    /**
     * Replaces one byte in a hex string and keeps an optional register prefix like "2:".
     */
    public static function replaceByte(string $hex, int $index, int $byte): string
    {
        $bytes = self::hexToBytes($hex);
        if (!isset($bytes[$index])) {
            throw new InvalidArgumentException(sprintf('Byte %d is not part of the hex string.', $index));
        }
        $bytes[$index] = $byte & 0xFF;

        $trimmed = trim($hex);
        $prefix = substr($trimmed, 0, strlen($trimmed) - strlen(self::stripRegisterPrefix($trimmed)));

        return $prefix . bin2hex(pack('C*', ...$bytes));
    }

    public static function isBitSet(int $byte, int $bit): bool
    {
        return (($byte >> $bit) & 1) === 1;
    }

    public static function setBit(int $byte, int $bit, bool $enabled): int
    {
        if ($enabled) {
            return ($byte | (1 << $bit)) & 0xFF;
        }

        return ($byte & ~(1 << $bit)) & 0xFF;
    }

    /**
     * Decodes myjudo.eu get_chart_data hex payload (sequence of uint32 BE values in liters).
     * When $filterDayOutliers is true, applies the webapp's day outlier filter (4913, 8962, >10000 -> 0).
     *
     * @return list<int>
     */
    public static function decodeChartData(string $hex, bool $filterDayOutliers = false): array
    {
        $clean = self::cleanHex($hex);
        if ($clean === '' || (strlen($clean) % 8) !== 0 || !ctype_xdigit($clean)) {
            return [];
        }

        $values = [];
        $length = strlen($clean);
        for ($offset = 0; $offset < $length; $offset += 8) {
            $value = self::uint32BeFromHex(substr($clean, $offset, 8));
            if ($filterDayOutliers && ($value === 4913 || $value === 8962 || $value > 10000)) {
                $value = 0;
            }
            $values[] = $value;
        }

        return $values;
    }

    private static function cleanHex(string $hex): string
    {
        return preg_replace('/\s+/', '', trim($hex)) ?? '';
    }
}
