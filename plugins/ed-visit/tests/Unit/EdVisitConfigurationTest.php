<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit;

use Cois\Plugin\EdVisit\EdVisitBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;

/**
 * Configuration `ed_visit:` of the plugin (#2464): the defaults are the values the application configured before the
 * configuration moved into the bundle, so the matcher, the validation and the plausibility table work as before.
 */
final class EdVisitConfigurationTest extends TestCase
{
    public function testWithoutConfigurationTheFormerValuesApply(): void
    {
        $processed = $this->process([]);

        self::assertSame([
            'matching' => [
                'auto_accept_threshold' => 0.90,
                'proposal_threshold' => 0.50,
                'pass1' => ['minutes_before' => 20, 'minutes_after' => 45, 'max_age_difference' => 2],
                'pass2' => ['minutes_before' => 30, 'minutes_after' => 90, 'max_age_difference' => 5],
                'carry_over_retention_days' => 90,
            ],
            'validation' => ['score_bands' => [0.50, 0.70, 0.90, 0.99], 'sample_size' => 20],
            'plausibility' => ['min_observations' => 10, 'learning' => ['smoothing' => 1.0, 'shrinkage' => 10.0, 'fold' => 'alternating_days']],
        ], $processed);
    }

    public function testTheValuesBecomeParametersOfThePlugin(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        $extension = new EdVisitBundle()->getContainerExtension();
        self::assertNotNull($extension);

        $extension->load([['matching' => ['proposal_threshold' => 0.6], 'validation' => ['sample_size' => 30]]], $container);

        self::assertSame(0.90, $container->getParameter('ed_visit.matching.auto_accept_threshold'));
        self::assertSame(0.6, $container->getParameter('ed_visit.matching.proposal_threshold'));
        self::assertSame(['minutes_before' => 20, 'minutes_after' => 45, 'max_age_difference' => 2], $container->getParameter('ed_visit.matching.pass1'));
        self::assertSame(['minutes_before' => 30, 'minutes_after' => 90, 'max_age_difference' => 5], $container->getParameter('ed_visit.matching.pass2'));
        self::assertSame(90, $container->getParameter('ed_visit.matching.carry_over_retention_days'));
        self::assertSame([0.50, 0.70, 0.90, 0.99], $container->getParameter('ed_visit.validation.score_bands'));
        self::assertSame(30, $container->getParameter('ed_visit.validation.sample_size'));
        self::assertSame(10, $container->getParameter('ed_visit.plausibility.min_observations'));
        self::assertSame(1.0, $container->getParameter('ed_visit.plausibility.learning.smoothing'));
        self::assertSame(10.0, $container->getParameter('ed_visit.plausibility.learning.shrinkage'));
        self::assertSame('alternating_days', $container->getParameter('ed_visit.plausibility.learning.fold'));
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalidConfigurations')]
    public function testInvalidValuesAreRejected(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process($config);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidConfigurations(): iterable
    {
        yield 'proposal above automatic acceptance' => [['matching' => ['auto_accept_threshold' => 0.5, 'proposal_threshold' => 0.6]]];
        yield 'threshold above one' => [['matching' => ['auto_accept_threshold' => 1.1]]];
        yield 'carry-over retention of zero days' => [['matching' => ['carry_over_retention_days' => 0]]];
        yield 'score bands not ascending' => [['validation' => ['score_bands' => [0.90, 0.50]]]];
        yield 'score bands twice the same' => [['validation' => ['score_bands' => [0.50, 0.50]]]];
        yield 'sample size above 200' => [['validation' => ['sample_size' => 201]]];
        yield 'no minimum observations' => [['plausibility' => ['min_observations' => 0]]];
        yield 'unknown fold' => [['plausibility' => ['learning' => ['fold' => 'random']]]];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function process(array $config): array
    {
        $extension = new EdVisitBundle()->getContainerExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertInstanceOf(ConfigurationInterface::class, $configuration);

        return new Processor()->processConfiguration($configuration, [$config]);
    }
}
