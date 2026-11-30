<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration;

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class KernelTest extends KernelTestCase
{
    /** Kernel::prepareContainer() is the only place that sets the parameter. */
    public function testBootedContainerExposesAppVersionParameter(): void
    {
        self::bootKernel();

        $version = self::getContainer()->getParameter('app.version');

        self::assertSame(Kernel::APP_VERSION, $version);
    }
}
