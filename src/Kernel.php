<?php

declare(strict_types=1);

namespace App;

use App\Notification\Infrastructure\DependencyInjection\NotificationDefinitionPass;
use App\Shared\Infrastructure\DependencyInjection\AppExtension;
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
    public const string APP_VERSION = 'v0.4.3-beta';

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
        NotificationDefinitionPass::register($container);
    }

    #[\Override]
    protected function prepareContainer(ContainerBuilder $container): void
    {
        $container->setParameter('app.version', self::APP_VERSION);
        $container->registerExtension(new AppExtension());

        parent::prepareContainer($container);
    }
}
