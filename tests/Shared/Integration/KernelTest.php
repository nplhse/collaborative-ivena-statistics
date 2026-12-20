<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration;

use App\Kernel;
use Doctrine\Migrations\DependencyFactory;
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

    /** Plugins add only their own migrations path; a diff without --namespace still writes into migrations/ (#2895). */
    public function testTheCoreMigrationsPathComesFirst(): void
    {
        self::bootKernel();

        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $factory);

        self::assertSame('DoctrineMigrations', array_key_first($factory->getConfiguration()->getMigrationDirectories()));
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
