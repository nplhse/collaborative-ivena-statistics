<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Infrastructure\DependencyInjection;

use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use App\Statistics\Infrastructure\DependencyInjection\StatisticsWidgetPass;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * An invalid statistics widget stops the container build (ADR 059, "Lifecycle, performance and validation").
 */
final class StatisticsWidgetPassTest extends TestCase
{
    public function testAnInvalidWidgetStopsTheBuildAndNamesTheProblem(): void
    {
        $provider = new class implements StatisticsWidgetProviderInterface {
            #[\Override]
            public static function pluginKey(): string
            {
                return 'inpatient_stay';
            }

            #[\Override]
            public static function widgets(): array
            {
                return [new StatisticsWidget('stays', new TranslatableMessage('label'), WidgetForm::Figure, StatisticsPolicy::OwnHospitals)];
            }

            #[\Override]
            public function result(string $widgetKey, WidgetQuery $query): ?WidgetResultInterface
            {
                return null;
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/^Statistics widget "stays" of plugin "inpatient_stay" \(.+\): the key must be "inpatient_stay\.<name>" with a lowercase name\.$/s');

        $this->process($provider::class);
    }

    public function testATaggedServiceThatIsNoProviderStopsTheBuild(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The statistics widget provider "provider" has no class that implements '.StatisticsWidgetProviderInterface::class.'.');

        $this->process(\stdClass::class);
    }

    /**
     * @param class-string $provider
     */
    private function process(string $provider): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['InpatientStayTestBundle' => InpatientStayTestBundle::class]);
        $container->register('provider', $provider)->addTag(StatisticsWidgetProviderInterface::TAG);

        new StatisticsWidgetPass()->process($container);
    }
}
