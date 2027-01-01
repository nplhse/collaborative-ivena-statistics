<?php

declare(strict_types=1);

namespace App;

use App\Notification\Infrastructure\DependencyInjection\NotificationDefinitionPass;
use App\Plugin\Infrastructure\DependencyInjection\PluginRolesPass;
use App\Plugin\Infrastructure\PluginApiCheck;
use App\Plugin\Infrastructure\PluginKeyCheck;
use App\Shared\Infrastructure\DependencyInjection\AppExtension;
use App\Shared\Infrastructure\DependencyInjection\CoreMigrationsFirstPass;
use App\Statistics\Infrastructure\DependencyInjection\EncounterFactSourcePass;
use App\Statistics\Infrastructure\DependencyInjection\StatisticsWidgetPass;
use App\User\Domain\Security\UserRole;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Not final: the tests boot variants without some bundles (tests/Support/Kernel/KernelWithoutBundles, #1300).
 *
 * @psalm-suppress ClassMustBeFinal Extended by those test kernels; Psalm does not analyse tests/.
 */
class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public const string APP_VERSION = 'v0.5.2-beta';

    /** Version of the plugin API (ADR 057); `provide` in composer.json names the same version. */
    public const string PLUGIN_API_VERSION = '1.0.0';

    /**
     * The bundles of the application, then those of the installation (ADR 061).
     *
     * @psalm-suppress MoreSpecificReturnType Symfony still documents the bundle interface that it deprecated in 8.1.
     */
    #[\Override]
    public function registerBundles(): iterable
    {
        /** @var iterable<mixed, array<string, bool>> $bundles */
        $bundles = array_merge(...array_map(static fn (string $dir): array => require $dir.'/bundles.php', $this->configDirs()));

        foreach ($bundles as $class => $envs) {
            if ($envs[$this->environment] ?? $envs['all'] ?? false) {
                yield new $class();
            }
        }
    }

    /**
     * The configuration of the application, then that of the installation, which overrides it (ADR 061).
     */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        foreach ($this->configDirs() as $dir) {
            $container->import($dir.'/{packages}/*.{php,yaml}');
            $container->import($dir.'/{packages}/'.$this->environment.'/*.{php,yaml}');
            $container->import($dir.'/{services}.yaml');
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        foreach ($this->configDirs() as $dir) {
            $routes->import($dir.'/{routes}/'.$this->environment.'/*.{php,yaml}');
            $routes->import($dir.'/{routes}/*.{php,yaml}');
            $routes->import($dir.'/{routes}.yaml');
        }
    }

    /**
     * Two directories in an installation, where the application is a package; one in the repository of the application.
     *
     * @return list<string>
     */
    private function configDirs(): array
    {
        $coreDir = \dirname(__DIR__);

        return array_values(array_unique([$coreDir.'/config', $this->getProjectDir().'/config']));
    }

    #[\Override]
    public function boot(): void
    {
        parent::boot();

        date_default_timezone_set('Europe/Berlin');
    }

    /**
     * An unknown APP_ENV fails at boot instead of running without its configuration (#2578); `demo` is ADR 023.
     *
     * @return list<string>
     */
    private function getAllowedEnvs(): array
    {
        return ['dev', 'test', 'prod', 'demo'];
    }

    #[\Override]
    protected function build(ContainerBuilder $container): void
    {
        PluginApiCheck::assertCompatible($this->getProjectDir().'/vendor/composer/installed.json', self::PLUGIN_API_VERSION);
        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');
        PluginKeyCheck::assertValid($bundles);
        NotificationDefinitionPass::register($container);
        $container->addCompilerPass(new CoreMigrationsFirstPass());
        $container->addCompilerPass(new PluginRolesPass(UserRole::ALL));
        $container->addCompilerPass(new EncounterFactSourcePass());
        $container->addCompilerPass(new StatisticsWidgetPass());
    }

    #[\Override]
    protected function prepareContainer(ContainerBuilder $container): void
    {
        // The directory of the application: vendor/... in an installation, where kernel.project_dir is the installation (ADR 061).
        $container->setParameter('app.core_dir', \dirname(__DIR__));
        $container->setParameter('app.version', self::APP_VERSION);
        $container->registerExtension(new AppExtension());

        parent::prepareContainer($container);
    }
}
