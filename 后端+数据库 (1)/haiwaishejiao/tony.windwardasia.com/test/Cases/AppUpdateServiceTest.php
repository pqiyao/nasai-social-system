<?php

declare(strict_types=1);

namespace HyperfTest\Cases;

use App\Service\AppUpdateService;
use PHPUnit\Framework\TestCase;

final class AppUpdateServiceTest extends TestCase
{
    public function testExplicitForceModeForcesEveryOlderClient(): void
    {
        $service = new AppUpdateService();
        $release = ['update_mode' => 'force', 'min_supported_version_code' => 0];

        self::assertTrue($service->isForced($release, 129));
    }

    public function testMinimumSupportedVersionOnlyForcesOlderClients(): void
    {
        $service = new AppUpdateService();
        $release = ['update_mode' => 'optional', 'min_supported_version_code' => 120];

        self::assertTrue($service->isForced($release, 100));
        self::assertFalse($service->isForced($release, 120));
        self::assertFalse($service->isForced($release, 125));
    }
}
