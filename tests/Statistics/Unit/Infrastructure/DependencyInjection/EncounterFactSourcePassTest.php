<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Infrastructure\DependencyInjection;

use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Infrastructure\DependencyInjection\EncounterFactSourcePass;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayFactSources;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * An invalid encounter fact source stops the container build (ADR 059, "Lifecycle, performance and validation").
 */
final class EncounterFactSourcePassTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function testTheFactSourcesOfTheTestPluginAreValid(): void
    {
        $this->process(InpatientStayFactSources::class);
    }

    public function testAnInvalidFactSourceStopsTheBuildAndNamesTheProblem(): void
    {
        $provider = new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                return [new EncounterFactSource('inpatient_stay', 'inpatient_stay.facts', 'facts view', new TranslatableMessage('label'), [])];
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/^Encounter fact source "inpatient_stay\.facts" of plugin "inpatient_stay" \(.+\): the table "facts view" is not a plain identifier\.$/');

        $this->process($provider::class);
    }

    public function testATaggedServiceThatIsNoProviderStopsTheBuild(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The encounter fact source provider "provider" has no class that implements '.EncounterFactSourceProviderInterface::class.'.');

        $this->process(\stdClass::class);
    }

    /**
     * @param class-string $provider
     */
    private function process(string $provider): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['InpatientStayTestBundle' => InpatientStayTestBundle::class]);
        $container->register('provider', $provider)->addTag(EncounterFactSourceProviderInterface::TAG);

        new EncounterFactSourcePass()->process($container);
    }
}
