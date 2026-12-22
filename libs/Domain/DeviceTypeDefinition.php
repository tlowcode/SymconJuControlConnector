<?php

declare(strict_types=1);

namespace JuControl\Domain;

final readonly class DeviceTypeDefinition
{
    /**
     * @param list<DeviceCapability> $capabilities
     */
    public function __construct(
        public string $code,
        public string $name,
        public DeviceFamily $family,
        public int $saltTankCapacityKg,
        public ?string $codec,
        public array $capabilities,
        public bool $supported,
    ) {
    }
}
