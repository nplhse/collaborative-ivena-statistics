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
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/**
 * Not final: the tests boot variants without some bundles (tests/Support/Kernel/KernelWithoutBundles, #1300).
 *
 * @psalm-suppress ClassMustBeFinal Extended by those test kernels; Psalm does not analyse tests/.
 */
class Kernel extends BaseKernel
{
    use MicroKernelTrait;
    public const string APP_VERSION = 'v0.4.6-beta';

    /** Version of the plugin API (ADR 057); `provide` in composer.json names the same version. */
    public const string PLUGIN_API_VERSION = '1.0.0';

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
     *
     * @psalm-suppress UnusedMethod Called by Symfony's KernelTrait::getKernelParameters(), which Psalm does not
     *                 trace to this override of the trait's private method.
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
        $container->setParameter('app.version', self::APP_VERSION);
        $container->registerExtension(new AppExtension());

        parent::prepareContainer($container);
    }
}
