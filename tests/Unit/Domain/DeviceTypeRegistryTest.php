<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Domain;

use JuControl\Domain\CommandResult;
use JuControl\Domain\DeviceCapability;
use JuControl\Domain\DeviceFamily;
use JuControl\Domain\DeviceInfo;
use JuControl\Domain\DeviceState;
use JuControl\Domain\DeviceTypeRegistry;
use JuControl\Domain\HolidayMode;
use JuControl\Domain\TransportType;
use JuControl\Domain\WaterScene;
use PHPUnit\Framework\TestCase;

final class DeviceTypeRegistryTest extends TestCase
{
    public function testSafeFamilyTypeCodesAreAllSupportedWithCorrectTankCapacity(): void
    {
        // K6: 0x33, 0x56 (i-soft safe) and 0x57 (i-soft SAFE+) share the isoft_safe codec with 50 kg tank
        foreach (['0x33', '0x56', '0x57', '0X33'] as $code) {
            $def = DeviceTypeRegistry::resolve($code);
            $this->assertTrue($def->supported, "Expected $code to be supported");
            $this->assertSame(DeviceFamily::SoftenerSafe, $def->family);
            $this->assertSame(50, $def->saltTankCapacityKg);
            $this->assertSame(DeviceTypeRegistry::CODEC_ISOFT_SAFE, $def->codec);
            $this->assertTrue(DeviceTypeRegistry::isISoftSafeCompatible($code));
        }

        // K6 & K10: 0x42, 0x51, 0x67 (i-soft K SAFE+) use isoft_safe codec with 25 kg tank
        foreach (['0x42', '0x51', '0x67'] as $code) {
            $def = DeviceTypeRegistry::resolve($code);
            $this->assertTrue($def->supported, "Expected $code to be supported");
            $this->assertSame('i-soft K SAFE+', $def->name);
            $this->assertSame(DeviceFamily::SoftenerKSafe, $def->family);
            $this->assertSame(25, $def->saltTankCapacityKg);
            $this->assertSame(DeviceTypeRegistry::CODEC_ISOFT_SAFE, $def->codec);
            $this->assertTrue(DeviceTypeRegistry::isISoftSafeCompatible($code));
        }
    }

    public function testOptiSoftAndOtherDeviceFamilies(): void
    {
        $plus = DeviceTypeRegistry::resolve('i-soft plus');
        $this->assertTrue($plus->supported);
        $this->assertSame(DeviceFamily::OptiSoftPlus, $plus->family);
        $this->assertTrue(DeviceTypeRegistry::isOptiSoftCompatible('i-soft plus'));

        $pro = DeviceTypeRegistry::resolve('0x58');
        $this->assertFalse($pro->supported);
        $this->assertSame('i-soft PRO', $pro->name);
        $this->assertSame(DeviceFamily::SoftenerProCloud, $pro->family);

        $zewa = DeviceTypeRegistry::resolve('0x44');
        $this->assertFalse($zewa->supported);
        $this->assertSame('ZEWA i-SAFE', $zewa->name);
        $this->assertSame(DeviceFamily::LeakageZewa, $zewa->family);

        $unknown = DeviceTypeRegistry::resolve('0xFF');
        $this->assertFalse($unknown->supported);
        $this->assertSame(DeviceFamily::Unknown, $unknown->family);
        $this->assertNull(DeviceTypeRegistry::find('0xFF'));
    }

    public function testEnumsAndDtosSerializeCleanly(): void
    {
        $this->assertSame(WaterScene::Heater, WaterScene::fromApiSlug('heaterfilling'));
        $this->assertSame(WaterScene::Watering, WaterScene::fromApiSlug('garden'));
        $this->assertSame(201, WaterScene::Normal->writeIndex());
        $this->assertSame('shower', WaterScene::Shower->apiSlug());

        $this->assertSame(HolidayMode::Mode1, HolidayMode::fromOptiSoftCode(3));
        $this->assertSame(HolidayMode::Mode2, HolidayMode::fromOptiSoftCode(5));
        $this->assertSame(HolidayMode::ShutOff, HolidayMode::fromOptiSoftCode(9));
        $this->assertSame(HolidayMode::None, HolidayMode::fromOptiSoftCode(0));

        $info = new DeviceInfo(
            serialNumber: '12345678',
            deviceType: '0x33',
            deviceName: 'i-soft safe',
            family: DeviceFamily::SoftenerSafe,
            transport: TransportType::CloudKnm,
            online: true,
            supported: true,
        );
        $this->assertSame('12345678', $info->toArray()['serialNumber']);

        $state = new DeviceState(
            serialNumber: '12345678',
            deviceType: '0x33',
            transport: TransportType::CloudKnm,
            online: true,
            timestamp: 1766060400,
            capabilities: [DeviceCapability::LeakageProtection],
            values: ['targetHardness' => 6],
        );
        $this->assertTrue($state->hasCapability(DeviceCapability::LeakageProtection));
        $this->assertSame(6, $state->get('targetHardness'));
        $this->assertSame(['leakage_protection'], $state->toArray()['Capabilities']);

        $ok = CommandResult::success(['waterStop' => true]);
        $this->assertTrue($ok->toArray()['ok']);
        $fail = CommandResult::failure('not_supported', 'Regeneration cannot be stopped');
        $this->assertFalse($fail->toArray()['ok']);
        $this->assertSame('not_supported', $fail->toArray()['errorCode']);
    }
}
