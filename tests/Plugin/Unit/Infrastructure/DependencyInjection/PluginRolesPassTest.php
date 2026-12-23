<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure\DependencyInjection;

use App\Plugin\Contract\PluginRole;
use App\Plugin\Contract\PluginRolesInterface;
use App\Plugin\Infrastructure\DependencyInjection\PluginRolesPass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The roles of the plugin bundles when the container is built (#2887).
 */
final class PluginRolesPassTest extends TestCase
{
    public function testAdministratorsInheritOnlyTheRolesThatAskForIt(): void
    {
        $container = $this->process([
            new PluginRole('ROLE_REVIEWER', new TranslatableMessage('reviewer'), inheritedByAdmin: true),
            new PluginRole('ROLE_VIEWER', new TranslatableMessage('viewer')),
        ]);

        self::assertSame(['ROLE_ADMIN' => ['ROLE_PARTICIPANT', 'ROLE_REVIEWER']], $container->getParameter('security.role_hierarchy.roles'));
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('refusedRoles')]
    public function testAnInvalidRoleStopsTheBuild(array $names, string $problem): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains($problem);

        $this->process(array_map(static fn (string $name): PluginRole => new PluginRole($name, new TranslatableMessage('role')), $names));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function refusedRoles(): iterable
    {
        yield 'without the prefix that Symfony votes on' => [['REVIEWER'], 'The role "REVIEWER" of'];
        yield 'lower case' => [['ROLE_reviewer'], 'is invalid'];
        yield 'role of the application' => [['ROLE_ADMIN'], 'is a role of the application'];
        yield 'declared twice' => [['ROLE_REVIEWER', 'ROLE_REVIEWER'], 'The role "ROLE_REVIEWER" is declared more than once'];
    }

    /**
     * @param list<PluginRole> $roles
     */
    private function process(array $roles): ContainerBuilder
    {
        $plugin = new class implements PluginRolesInterface {
            /** @var list<PluginRole> */
            public static array $roles = [];

            public static function pluginKey(): string
            {
                return 'example';
            }

            public static function dataTables(): array
            {
                return [];
            }

            public static function displayName(): TranslatableInterface
            {
                return new TranslatableMessage('plugin');
            }

            public static function roles(): array
            {
                return self::$roles;
            }
        };
        $plugin::$roles = $roles;

        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['Plugin' => $plugin::class, 'Other' => \stdClass::class]);
        $container->setParameter('security.role_hierarchy.roles', ['ROLE_ADMIN' => ['ROLE_PARTICIPANT']]);
        new PluginRolesPass(['ROLE_ADMIN', 'ROLE_PARTICIPANT'])->process($container);

        return $container;
    }
}
