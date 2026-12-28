<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerDimensionGlossary;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Tests\Statistics\Support\ExplorerDimensionLabelTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Translation\TranslatableMessage;

final class ExplorerDimensionGlossaryTest extends TestCase
{
    use ExplorerDimensionLabelTestSupport;

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function dimensions(): iterable
    {
        yield 'page of its own' => ['urgency', '/glossary/urgency'];
        yield 'transport type' => ['transport_type', '/glossary/transport-type'];
        yield 'care tier: section of a shared page' => ['hospital_tier', '/glossary/hospital-classifications#tier'];
        yield 'size: section of a shared page' => ['hospital_size', '/glossary/hospital-classifications#size'];
        yield 'location: section of a shared page' => ['hospital_location', '/glossary/hospital-classifications#location'];
        yield 'cohort of location and tier: whole page' => ['hospital_cohort', '/glossary/hospital-classifications'];
        yield 'group of clinical indicators' => ['clinical_features', '/glossary/clinical-indicators'];
        yield 'single clinical indicator' => ['resus', '/glossary/clinical-indicators'];
        yield 'core dimension without a page' => ['department', null];
        yield 'plugin dimension with a page' => ['stay.class', '/glossary/stay#classes'];
        yield 'plugin dimension without a page' => ['stay.ward', null];
        yield 'dimension of a removed plugin' => ['removed.class', null];
        yield 'no column chosen' => ['', null];
    }

    #[DataProvider('dimensions')]
    public function testLinksOnlyDimensionsTheGlossaryExplains(string $dimension, ?string $url): void
    {
        self::assertSame($url, $this->glossary()->url($dimension));
    }

    private function glossary(): ExplorerDimensionGlossary
    {
        $provider = new class implements EncounterFactSourceProviderInterface {
            #[\Override]
            public static function factSources(): array
            {
                $buckets = [new FactBucket('short', new TranslatableMessage('short'))];

                return [new EncounterFactSource(
                    pluginKey: 'stay',
                    key: 'stay.stay',
                    table: 'stay_facts',
                    label: new TranslatableMessage('Stay record'),
                    dimensions: [
                        new FactDimension('stay.class', 'class', new TranslatableMessage('Length of stay'), $buckets, 'stay_glossary', 'classes'),
                        new FactDimension('stay.ward', 'ward', new TranslatableMessage('Ward'), $buckets),
                    ],
                )];
            }
        };
        $routes = new RouteCollection();
        $routes->add('app_help_glossary_show', new Route('/glossary/{slug}'));
        $routes->add('stay_glossary', new Route('/glossary/stay'));

        return new ExplorerDimensionGlossary(
            new UrlGenerator($routes, new RequestContext()),
            $this->explorerPluginDimensions(new EncounterFactSourceRegistry([$provider])),
        );
    }
}
