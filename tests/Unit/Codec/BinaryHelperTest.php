<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Codec;

use InvalidArgumentException;
use JuControl\Codec\BinaryHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BinaryHelperTest extends TestCase
{
    /**
     * @return array<string, array{int, int, int}>
     */
    public static function uint16LeBytesProvider(): array
    {
        return [
            'zero' => [0, 0, 0],
            'low only' => [255, 0, 255],
            'high only' => [0, 1, 256],
            'regression high=1 low=5 => 261' => [5, 1, 261],
            '3000 l/h' => [184, 11, 3000],
            'max uint16' => [255, 255, 65535],
        ];
    }

    #[DataProvider('uint16LeBytesProvider')]
    public function testUint16LeFromBytes(int $low, int $high, int $expected): void
    {
        $this->assertSame($expected, BinaryHelper::uint16LeFromBytes($low, $high));
    }

    public function testHexDecodingAndEncoding(): void
    {
        $this->assertSame(2000, BinaryHelper::uint16LeFromHex('D007'));
        $this->assertSame('d007', BinaryHelper::encodeUint16LeHex(2000));
        $this->assertSame(88725, BinaryHelper::uint32LeFromHex('955A0100'));
        $this->assertSame(1555684946, BinaryHelper::uint32BeFromHex('5CB9DE52'));
        $this->assertSame([0x00, 0xFF], BinaryHelper::hexToBytes('2:00FF'));
        $this->assertSame([], BinaryHelper::hexToBytes('not-hex'));
    }

    public function testEncodeUint16LeThrowsOutOfRange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BinaryHelper::encodeUint16LeHex(70000);
    }

    public function testBitHelpers(): void
    {
        $this->assertTrue(BinaryHelper::isBitSet(0b10000001, 7));
        $this->assertTrue(BinaryHelper::isBitSet(0b10000001, 0));
        $this->assertFalse(BinaryHelper::isBitSet(0b10000001, 1));
        $this->assertSame(0b00000100, BinaryHelper::setBit(0, 2, true));
        $this->assertSame(0b00000001, BinaryHelper::setBit(0b00000101, 2, false));
    }

    public function testDecodeChartDataMatchesCapturedDayFixtureAndFiltersOutliers(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/fixtures/myjudo-eu-get-chart-data-day.json');
        $this->assertNotFalse($raw);

        /** @var array<string, mixed> $fixture */
        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $hex = $fixture['response']['data'];
        $expected = $fixture['_expected_decoded']['values'];

        $decoded = BinaryHelper::decodeChartData($hex, true);
        $this->assertSame($expected, $decoded);
        $this->assertSame(391, array_sum($decoded));

        // Outlier values 4913 (0x1331), 8962 (0x2302), and >10000 (0x2711 = 10001) are zeroed when filtering
        $outlierHex = '00001331000023020000271100000064';
        $this->assertSame([4913, 8962, 10001, 100], BinaryHelper::decodeChartData($outlierHex, false));
        $this->assertSame([0, 0, 0, 100], BinaryHelper::decodeChartData($outlierHex, true));
    }
}
