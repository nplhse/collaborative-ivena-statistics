<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Display;

use App\Encounter\Application\Display\EncounterRecordCountRegistry;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The encounter list of the back office counts the ED visits of each encounter through the plugin's provider (#2698).
 */
#[ResetDatabase]
final class EdVisitRecordCountsTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use MatchingDataFixtures;

    public function testTheRegistryCountsTheEdVisitsOfEachEncounter(): void
    {
        self::bootKernel();
        $hospital = $this->encounterHospital();
        $import = $this->encounterImport($hospital, 'ED');
        $first = $this->visitAt($hospital, $import, '10:05');
        $second = $this->visitAt($hospital, $import, '11:30');

        $registry = self::getContainer()->get(EncounterRecordCountRegistry::class);
        self::assertInstanceOf(EncounterRecordCountRegistry::class, $registry);
        $counts = $registry->forEncounters([$first, $second, $second + 1000]);

        // Keyed by encounter id; the query has no order and callers read by key (#2866).
        self::assertEqualsCanonicalizing([$first, $second], array_keys($counts));
        self::assertSame('ed_visit', $counts[$first][0]->schema);
        self::assertSame(1, $counts[$first][0]->count);
        self::assertSame(1, $counts[$second][0]->count);
    }
}
