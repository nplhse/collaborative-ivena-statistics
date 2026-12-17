<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration;

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class KernelTest extends KernelTestCase
{
    /** Kernel::prepareContainer() is the only place that sets the parameter. */
    public function testBootedContainerExposesAppVersionParameter(): void
    {
        self::bootKernel();

        $version = self::getContainer()->getParameter('app.version');

        self::assertSame(Kernel::APP_VERSION, $version);
    }

    /** A mistyped APP_ENV fails at boot instead of running without its configuration (#2578). */
    public function testAnUnknownEnvironmentIsRejected(): void
    {
        $kernel = new Kernel('prdo', false);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The environment "prdo" is not registered as allowed');

        try {
            $kernel->boot();
        } finally {
            new Filesystem()->remove($kernel->getCacheDir());
        }
    }
}
