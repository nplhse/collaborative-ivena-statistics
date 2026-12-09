<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit;

use Cois\Plugin\EdVisit\EdVisitBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

/**
 * What the bundle contributes to the configuration of the application (#1300, ADR 037), without a kernel.
 */
final class EdVisitBundleTest extends TestCase
{
    public function testItPrependsMappingMigrationsAssetsAndStimulusPaths(): void
    {
        $bundle = new EdVisitBundle();
        $root = $bundle->getPath();
        $container = $this->container();

        $extension = $bundle->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $extension->prepend($container);

        self::assertSame([['orm' => ['mappings' => ['EdVisit' => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => $root.'/src/Domain/Entity',
            'prefix' => 'Cois\Plugin\EdVisit\Domain\Entity',
        ]]]]], $container->getExtensionConfig('doctrine'));
        self::assertSame([['migrations_paths' => [
            'DoctrineMigrations' => '%kernel.project_dir%/migrations',
            'Cois\Plugin\EdVisit\Migrations' => $root.'/migrations',
        ]]], $container->getExtensionConfig('doctrine_migrations'), 'The core path comes first (#1725).');
        self::assertSame([
            ['messenger' => ['routing' => [\Cois\Plugin\EdVisit\Application\Message\MatchEncountersMessage::class => 'sync']]],
            ['asset_mapper' => ['paths' => [$root.'/assets']]],
        ], $container->getExtensionConfig('framework'), 'Tests run the messages synchronously.');
        self::assertSame([['controller_paths' => [$root.'/assets/controllers']]], $container->getExtensionConfig('stimulus'));

        foreach (['/src/Domain/Entity', '/migrations', '/assets/controllers'] as $directory) {
            self::assertDirectoryExists($root.$directory);
        }
    }

    public function testOutsideTestsItRoutesNoMessage(): void
    {
        $container = $this->container('prod');
        $extension = new EdVisitBundle()->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);

        $extension->prepend($container);

        self::assertSame([['asset_mapper' => ['paths' => [new EdVisitBundle()->getPath().'/assets']]]], $container->getExtensionConfig('framework'));
    }

    private function container(string $environment = 'test'): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        foreach (['doctrine', 'doctrine_migrations', 'framework', 'stimulus'] as $name) {
            $container->registerExtension(new class($name) extends Extension {
                public function __construct(private readonly string $name)
                {
                }

                #[\Override]
                public function load(array $configs, ContainerBuilder $container): void
                {
                }

                #[\Override]
                public function getAlias(): string
                {
                    return $this->name;
                }
            });
        }

        return $container;
    }
}
