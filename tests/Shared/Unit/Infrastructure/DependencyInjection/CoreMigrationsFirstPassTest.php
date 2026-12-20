<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\DependencyInjection;

use App\Shared\Infrastructure\DependencyInjection\CoreMigrationsFirstPass;
use Doctrine\Migrations\Configuration\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class CoreMigrationsFirstPassTest extends TestCase
{
    /** A plugin path prepended before the core path is moved behind it (#2895, #1725). */
    public function testTheCorePathComesFirst(): void
    {
        $container = new ContainerBuilder();
        $container->register('doctrine.migrations.configuration', Configuration::class)
            ->addMethodCall('setCustomTemplate', ['template.tpl'])
            ->addMethodCall('addMigrationsDirectory', ['Cois\Plugin\Example\Migrations', '/plugin/migrations'])
            ->addMethodCall('addMigrationsDirectory', ['DoctrineMigrations', '/app/migrations']);

        new CoreMigrationsFirstPass()->process($container);

        $calls = $container->getDefinition('doctrine.migrations.configuration')->getMethodCalls();
        self::assertSame([
            ['addMigrationsDirectory', ['DoctrineMigrations', '/app/migrations']],
            ['setCustomTemplate', ['template.tpl']],
            ['addMigrationsDirectory', ['Cois\Plugin\Example\Migrations', '/plugin/migrations']],
        ], $calls);
    }

    public function testAContainerWithoutMigrationsIsLeftAlone(): void
    {
        $container = new ContainerBuilder();

        new CoreMigrationsFirstPass()->process($container);

        self::assertFalse($container->hasDefinition('doctrine.migrations.configuration'));
    }
}
