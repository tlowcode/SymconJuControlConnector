<?php

declare(strict_types=1);

namespace JuControl\Domain;

final readonly class DeviceState
{
    /**
     * @param list<DeviceCapability> $capabilities
     * @param array<string, mixed> $values
     * @param array<string, mixed> $rawRegisters
     */
    public function __construct(
        public string $serialNumber,
        public string $deviceType,
        public TransportType $transport,
        public bool $online,
        public int $timestamp,
        public array $capabilities,
        public array $values,
        public array $rawRegisters = [],
    ) {
    }

    public function get(string $ident, mixed $default = null): mixed
    {
        return array_key_exists($ident, $this->values) ? $this->values[$ident] : $default;
    }

    public function hasCapability(DeviceCapability $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'SerialNumber' => $this->serialNumber,
            'DeviceType' => $this->deviceType,
            'Transport' => $this->transport->value,
            'Online' => $this->online,
            'Timestamp' => $this->timestamp,
            'Capabilities' => array_map(
                static fn (DeviceCapability $cap): string => $cap->value,
                $this->capabilities,
            ),
            'State' => $this->values,
        ];
    }
}
