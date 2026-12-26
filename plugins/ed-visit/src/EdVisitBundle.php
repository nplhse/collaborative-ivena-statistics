<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit;

use App\Encounter\Contract\Plugin\EncounterPluginBundleInterface;
use App\Plugin\Contract\PersonalDataKind;
use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Contract\PluginRole;
use App\Plugin\Contract\PluginRolesInterface;
use Cois\Plugin\EdVisit\Application\Message\MatchEncountersMessage;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterMatch;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationItem;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationSample;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Encounter schema plugin `ed_visit`: ED visits with MTS (ADR 037, #1300). It contributes everything through
 * the bundle: services (`config/services.php`), Doctrine mapping (`src/Domain/Entity`), migrations (`migrations/`),
 * assets and Stimulus controllers (`assets/`), routes (`config/routes.php`), templates (`@EdVisit`) and its configuration
 * `ed_visit:` (matching, validation, plausibility). From the application it uses the plugin API in
 * `docs/02-architecture/plugin-api.md`.
 */
final class EdVisitBundle extends AbstractBundle implements EncounterPluginBundleInterface, PluginRolesInterface
{
    /** Environments with the fixtures bundle, where the synthetic ED data is loaded (config/bundles.php). */
    private const array FIXTURE_ENVIRONMENTS = ['dev', 'test', 'demo'];

    #[\Override]
    public static function pluginKey(): string
    {
        return 'ed_visit';
    }

    #[\Override]
    public static function dataTables(): array
    {
        $decisions = ['decided_by_id' => PersonalDataKind::DataPreparationDecision];

        return [
            PluginDataTable::onParent('encounter_validation_item', 'encounter_validation_sample', 'sample_id', $decisions, MatchValidationItem::class),
            PluginDataTable::withHospital('encounter_validation_sample', personColumns: ['created_by_id' => PersonalDataKind::DataPreparationDecision], auditedEntity: MatchValidationSample::class),
            PluginDataTable::onParent('encounter_match_carry_over_item', 'encounter_match_carry_over', 'carry_over_id', $decisions),
            PluginDataTable::onParent('encounter_match_carry_over_validation_item', 'encounter_match_carry_over', 'carry_over_id', $decisions),
            PluginDataTable::withHospital('encounter_match_carry_over'),
            PluginDataTable::withHospital('encounter_match', personColumns: $decisions, auditedEntity: EncounterMatch::class),
            PluginDataTable::onParent('encounter_suspected_duplicate', 'import', 'import_id'),
            PluginDataTable::withHospital('ed_visit'),
        ];
    }

    #[\Override]
    public static function displayName(): TranslatableInterface
    {
        return new TranslatableMessage('ed_visit.plugin.name', domain: 'EdVisit');
    }

    #[\Override]
    public static function roles(): array
    {
        return [
            // Review of the matcher's plausibility table (ADR 033): edit the curated problem areas, read snapshot
            // reviews, activate and retire snapshots. Works only with ROLE_ENCOUNTER_BETA; grants no case access.
            new PluginRole('ROLE_ENCOUNTER_CATALOG_REVIEWER', new TranslatableMessage('ed_visit.role.catalog_reviewer', domain: 'EdVisit'), inheritedByAdmin: true),
        ];
    }

    #[\Override]
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    #[\Override]
    public function configure(DefinitionConfigurator $definition): void
    {
        // The bundle configuration always has an array root (BundleConfiguration builds `new TreeBuilder($alias)`);
        // the signature of AbstractBundle::configure() does not carry the template, so Psalm cannot infer it.
        /** @var DefinitionConfigurator<'array'> $arrayDefinition */
        $arrayDefinition = $definition;
        $arrayDefinition->rootNode()
            ->children()
                ->arrayNode('matching')
                    ->info('Thresholds and candidate windows of the matcher that links ED visits with IVENA allocations (ADR 030, #1053).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->floatNode('auto_accept_threshold')
                            ->info('Score from which a pair becomes an effective automatic link (no conflict).')
                            ->defaultValue(0.90)
                            ->min(0.01)->max(1.0)
                        ->end()
                        ->floatNode('proposal_threshold')
                            ->info('Score from which a pair is proposed for review.')
                            ->defaultValue(0.50)
                            ->min(0.01)->max(1.0)
                        ->end()
                        ->append($this->matchingPass('pass1', 'Pass 1: EMS arrivals only.', 20, 45, 2))
                        ->append($this->matchingPass('pass2', 'Pass 2: remaining allocations, all arrival routes.', 30, 90, 5))
                        ->integerNode('carry_over_retention_days')
                            ->info('Days the match decisions kept before a reprocess of an allocation import wait for a successful run; older ones are dropped (ADR 050, #2108).')
                            ->defaultValue(90)
                            ->min(1)
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $c): bool => $c['proposal_threshold'] > $c['auto_accept_threshold'])
                        ->thenInvalid('proposal_threshold must not be higher than auto_accept_threshold. Got %s.')
                    ->end()
                ->end()
                ->arrayNode('validation')
                    ->info('Match validation (#1057): score bands of the report and the default sample size.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('score_bands')
                            ->info('Lower bounds of the score bands, ascending; the last band reaches 1.0.')
                            ->floatPrototype()->min(0.0)->max(1.0)->end()
                            ->defaultValue([0.50, 0.70, 0.90, 0.99])
                            ->validate()
                                ->ifTrue(static function (array $bands): bool {
                                    $sorted = $bands;
                                    sort($sorted);

                                    return [] === $bands || $sorted !== array_values($bands) || \count(array_unique($bands, \SORT_REGULAR)) !== \count($bands);
                                })
                                ->thenInvalid('Expected strictly ascending score bands, got %s.')
                            ->end()
                        ->end()
                        ->integerNode('sample_size')
                            ->info('Default number of items drawn per stratum and score band.')
                            ->defaultValue(20)
                            ->min(1)->max(200)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('plausibility')
                    ->info('Plausibility table of PZC and MTS diagram (ADR 033, #1153).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('min_observations')
                            ->info('Observations a cell needs before it gets learned points, and an exact cell (PZC × diagram) before its points are used instead of the problem-area cell.')
                            ->defaultValue(10)
                            ->min(1)
                        ->end()
                        ->arrayNode('learning')
                            ->info('Learning job of the plausibility table (ADR 033, #1155).')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->floatNode('smoothing')
                                    ->info('Laplace pseudo count added to every cell count of a row (> 0).')
                                    ->defaultValue(1.0)
                                    ->min(0.01)
                                ->end()
                                ->floatNode('shrinkage')
                                    ->info('Pseudo observations of the seed points: a cell with n observations gets (n · estimate + k · seed) / (n + k).')
                                    ->defaultValue(10.0)
                                    ->min(0.0)
                                ->end()
                                ->enumNode('fold')
                                    ->info('How the cross-fitted replay of the report splits the data.')
                                    ->values(['alternating_days'])
                                    ->defaultValue('alternating_days');
    }

    #[\Override]
    public function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('doctrine', ['orm' => ['mappings' => ['EdVisit' => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => $this->getPath().'/src/Domain/Entity',
            'prefix' => __NAMESPACE__.'\Domain\Entity',
        ]]]]);
        $container->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => [
            __NAMESPACE__.'\Migrations' => $this->getPath().'/migrations',
        ]]);
        $container->prependExtensionConfig('framework', ['asset_mapper' => ['paths' => [
            $this->getPath().'/assets',
        ]]]);
        $container->prependExtensionConfig('stimulus', ['controller_paths' => [
            $this->getPath().'/assets/controllers',
        ]]);

        // Tests run the bundle's messages synchronously, as the application's own (config/packages/messenger.yaml).
        if ('test' === $container->getParameter('kernel.environment')) {
            $container->prependExtensionConfig('framework', ['messenger' => ['routing' => [
                MatchEncountersMessage::class => 'sync',
            ]]]);
        }
    }

    /**
     * @param array<array-key, mixed> $config
     */
    #[\Override]
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        /** @var array{matching: array<string, mixed>, validation: array<string, mixed>, plausibility: array{min_observations: int, learning: array<string, mixed>}} $config */
        $parameters = $configurator->parameters();
        foreach (['auto_accept_threshold', 'proposal_threshold', 'pass1', 'pass2', 'carry_over_retention_days'] as $key) {
            $parameters->set('ed_visit.matching.'.$key, $config['matching'][$key]);
        }
        $parameters->set('ed_visit.validation.score_bands', $config['validation']['score_bands']);
        $parameters->set('ed_visit.validation.sample_size', $config['validation']['sample_size']);
        $parameters->set('ed_visit.plausibility.min_observations', $config['plausibility']['min_observations']);
        foreach (['smoothing', 'shrinkage', 'fold'] as $key) {
            $parameters->set('ed_visit.plausibility.learning.'.$key, $config['plausibility']['learning'][$key]);
        }

        $configurator->import('../config/services.php');
        if (\in_array($container->getParameter('kernel.environment'), self::FIXTURE_ENVIRONMENTS, true)) {
            $configurator->import('../config/services_fixtures.php');
        }
    }

    private function matchingPass(string $name, string $info, int $minutesBefore, int $minutesAfter, int $maxAgeDifference): ArrayNodeDefinition
    {
        $node = new TreeBuilder($name, 'array')->getRootNode();
        $node
            ->info($info.' Candidate window around the IVENA arrival and largest age difference.')
            ->addDefaultsIfNotSet()
            ->children()
                ->integerNode('minutes_before')->defaultValue($minutesBefore)->min(0)->end()
                ->integerNode('minutes_after')->defaultValue($minutesAfter)->min(0)->end()
                ->integerNode('max_age_difference')->defaultValue($maxAgeDifference)->min(0);

        return $node;
    }
}
