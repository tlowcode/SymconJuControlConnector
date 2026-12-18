<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CodecTest extends TestCase
{
    private JuControlDevice $module;
    private ReflectionMethod $dezimal2x8bitTo16bitDez;
    private ReflectionMethod $getInValue;

    protected function setUp(): void
    {
        $this->module = new JuControlDevice(1);

        $this->dezimal2x8bitTo16bitDez = new ReflectionMethod(JuControlDevice::class, 'dezimal2x8bitTo16bitDez');
        $this->getInValue = new ReflectionMethod(JuControlDevice::class, 'getInValue');
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function twoByteProvider(): array
    {
        return [
            'both zero' => [0, 0, 0],
            'low byte only' => [0, 1, 1],
            'max low byte' => [0, 255, 255],
            'high byte one, low byte zero' => [1, 0, 256],
            'low byte requires 8-bit padding (1, 5)' => [1, 5, 261],
            'low byte 127 boundary' => [1, 127, 383],
            'low byte 128 boundary' => [1, 128, 384],
            'max water flow 3000 l/h (11, 184)' => [11, 184, 3000],
            'max quantity 1000 l (3, 232)' => [3, 232, 1000],
            'max uint16 (255, 255)' => [255, 255, 65535],
        ];
    }

    #[DataProvider('twoByteProvider')]
    public function testDezimal2x8bitTo16bitDez(int $highByte, int $lowByte, int $expected): void
    {
        $result = $this->dezimal2x8bitTo16bitDez->invoke($this->module, $highByte, $lowByte);

        self::assertSame($expected, $result);
    }

    public function testIsoftPlusFixtureTwoByteValues(): void
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/isoft_plus_combined_data.json');
        self::assertNotFalse($raw);

        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $table1 = $fixture['data']['Tableread 1'];
        $table2 = $fixture['data']['Tableread 2'];

        self::assertSame(261, $this->dezimal2x8bitTo16bitDez->invoke($this->module, (int) $table1[31], (int) $table1[30]));
        self::assertSame(120, $this->dezimal2x8bitTo16bitDez->invoke($this->module, (int) $table2[11], (int) $table2[10]));
        self::assertSame(3000, $this->dezimal2x8bitTo16bitDez->invoke($this->module, (int) $table2[13], (int) $table2[12]));
        self::assertSame(1000, $this->dezimal2x8bitTo16bitDez->invoke($this->module, (int) $table2[15], (int) $table2[14]));
        self::assertSame(120, $this->dezimal2x8bitTo16bitDez->invoke($this->module, (int) $table2[17], (int) $table2[16]));
    }

    public function testIsoftSafePlusFixtureHexRegisters(): void
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/isoft_safe_plus_get_device_data.json');
        self::assertNotFalse($raw);

        $fixture = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $deviceData = $fixture['data'][0]['data'][0]['data'];

        self::assertSame('2.15', $this->getInValue->invoke($this->module, $deviceData, 1));
        self::assertSame('4.01', $this->getInValue->invoke($this->module, $deviceData, 2));
        self::assertSame(1000000, $this->getInValue->invoke($this->module, $deviceData, 8));
        self::assertSame('100:30:10:2', $this->getInValue->invoke($this->module, $deviceData, 93));
        self::assertSame('34464:180', $this->getInValue->invoke($this->module, $deviceData, 94));
        self::assertSame(6, $this->getInValue->invoke($this->module, $deviceData, 790, 8));
        self::assertSame(18, $this->getInValue->invoke($this->module, $deviceData, 790, 26));
        self::assertSame(120, $this->getInValue->invoke($this->module, $deviceData, 790, 1617));
        self::assertSame(298, $this->getInValue->invoke($this->module, $deviceData, 791, 3031));
        self::assertSame(3000, $this->getInValue->invoke($this->module, $deviceData, 792, 1213));
        self::assertSame(1000, $this->getInValue->invoke($this->module, $deviceData, 792, 1415));
        self::assertSame(120, $this->getInValue->invoke($this->module, $deviceData, 792, 1617));
        self::assertSame(2, $this->getInValue->invoke($this->module, $deviceData, 792, 18));
        self::assertSame(5, $this->getInValue->invoke($this->module, $deviceData, 792, 19));
    }
}
