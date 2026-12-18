<?php

declare(strict_types=1);

namespace JuControl\Tests\Stubs;

use JuControl\Client\Cloud\ClockInterface;
use JuControl\Http\HttpClientInterface;
use JuControlCloudDiscovery;

final class TestableCloudDiscovery extends JuControlCloudDiscovery
{
    public function injectTestDependencies(HttpClientInterface $httpClient, ?ClockInterface $clock = null): void
    {
        $this->setTestDependencies($httpClient, $clock);
    }
}
