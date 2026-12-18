<?php

declare(strict_types=1);

namespace JuControl\Domain;

final readonly class DeviceInfo
{
    public function __construct(
        public string $serialNumber,
        public string $deviceType,
        public string $deviceName,
        public DeviceFamily $family,
        public TransportType $transport,
        public bool $online,
        public bool $supported,
        public ?string $ewuid = null,
        public ?string $location = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'serialNumber' => $this->serialNumber,
            'deviceType' => $this->deviceType,
            'deviceName' => $this->deviceName,
            'family' => $this->family->value,
            'transport' => $this->transport->value,
            'online' => $this->online,
            'supported' => $this->supported,
            'ewuid' => $this->ewuid,
            'location' => $this->location,
        ];
    }
}
