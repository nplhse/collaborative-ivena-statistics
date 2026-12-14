<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration;

use Cois\Plugin\EdVisit\EdVisitBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

/**
 * The services the bundle loads per environment (#1300, ADR 037), without a kernel.
 *
 * Loading services.php loads every service class of the plugin. In the unit suite that made the coverage of
 * those classes depend on whether the classes were loaded in the run: loaded, the lines come from PCOV; not
 * loaded, from the static analysis, which also counts heredoc and arrow function lines. The merged Codecov
 * report then changed by about 19 lines between runs (#2230). The integration suite runs these classes anyway.
 */
final class EdVisitBundleServicesTest extends TestCase
{
    #[DataProvider('environments')]
    public function testItLoadsItsServicesAndTheSyntheticDataOnlyWithTheFixturesBundle(string $environment, bool $fixtures): void
    {
        $container = $this->container($environment);
        $extension = new EdVisitBundle()->getContainerExtension();
        self::assertNotNull($extension);

        $extension->load([], $container);

        $files = array_map(
            static fn (FileResource $resource): string => $resource->getResource(),
            array_filter($container->getResources(), static fn (object $resource): bool => $resource instanceof FileResource),
        );
        $root = new EdVisitBundle()->getPath();
        self::assertContains(realpath($root.'/config/services.php'), $files);
        self::assertSame($fixtures, \in_array(realpath($root.'/config/services_fixtures.php'), $files, true));
        self::assertSame($fixtures, $container->hasDefinition(\Cois\Plugin\EdVisit\DataFixtures\EncounterFixture::class));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function environments(): iterable
    {
        yield 'test' => ['test', true];
        yield 'dev' => ['dev', true];
        yield 'demo' => ['demo', true];
        yield 'prod' => ['prod', false];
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
