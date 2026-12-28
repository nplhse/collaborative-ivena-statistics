<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\Navigation;

use App\Allocation\Application\Explore\Overview\ExploreGroup;
use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Application\Plugin\EncounterPluginResolver;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Contract\Display\ExploreEntry;
use App\Encounter\Contract\Display\ExploreEntryProviderInterface;
use App\Encounter\UI\Navigation\SchemaExploreEntryForwarder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Explore tiles of the schema plugins go to the case group of the Explore overview, for users who may view the cases
 * of the tile's plugin (#2900). The providers here lie outside every plugin bundle, so the check has no plugin key.
 */
final class SchemaExploreEntryForwarderTest extends TestCase
{
    public function testWithoutSchemaTilesNothingIsForwarded(): void
    {
        $forwarder = $this->forwarder([], granted: true);

        $entries = $forwarder->exploreEntries();

        self::assertSame([], $entries);
    }

    public function testSchemaTilesGoToTheCaseGroupAfterTheVisitListForCaseViewers(): void
    {
        $title = new TranslatableMessage('stays.title');
        $description = new TranslatableMessage('stays.description');
        $entries = $this->forwarder([$this->provider($title, $description)], granted: true)->exploreEntries();

        self::assertCount(1, $entries);
        $entry = $entries[0];
        self::assertSame(
            ['stays', ExploreGroup::Cases, $title, $description, 'tabler:bed', 'app_stays', ['a' => 1], EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL, false, 13],
            [$entry->key, $entry->group, $entry->title, $entry->description, $entry->icon, $entry->route, $entry->routeParameters, $entry->grantedAttribute, $entry->beta, $entry->weight],
        );
    }

    public function testTheTilesOfAProviderAreLeftOutWithoutViewCasesForItsPlugin(): void
    {
        $provider = $this->provider(new TranslatableMessage('stays.title'), new TranslatableMessage('stays.description'));

        $entries = $this->forwarder([$provider], granted: false)->exploreEntries();

        self::assertSame([], $entries);
    }

    /**
     * @param list<ExploreEntryProviderInterface> $providers
     */
    private function forwarder(array $providers, bool $granted): SchemaExploreEntryForwarder
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute, mixed $subject = null): bool => $granted && EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL === $attribute && null === $subject,
        );

        return new SchemaExploreEntryForwarder($providers, $checker, new EncounterPluginResolver(new EncounterDimensionRegistry([]), [], []));
    }

    private function provider(TranslatableMessage $title, TranslatableMessage $description): ExploreEntryProviderInterface
    {
        return new readonly class($title, $description) implements ExploreEntryProviderInterface {
            public function __construct(
                private TranslatableMessage $title,
                private TranslatableMessage $description,
            ) {
            }

            #[\Override]
            public function exploreEntries(): array
            {
                return [new ExploreEntry('stays', $this->title, $this->description, 'tabler:bed', 'app_stays', ['a' => 1], false, 3)];
            }
        };
    }
}
