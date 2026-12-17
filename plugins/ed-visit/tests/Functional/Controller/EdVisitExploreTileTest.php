<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Functional\Controller;

use App\Tests\Support\Encounter\EncounterTestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The ED visit list comes first among the case tiles on the Explore overview, before the tiles of schema bundles
 * such as the test bundle's `inpatient_stay`. Moved from the core SchemaContributionsControllerTest (#2714).
 */
#[ResetDatabase]
final class EdVisitExploreTileTest extends WebTestCase
{
    use EncounterTestFixtures;
    use Factories;

    public function testTheVisitListTileComesBeforeTheTilesOfSchemaBundles(): void
    {
        $client = self::createClient();
        $client->loginUser($this->admin());

        $crawler = $client->request(Request::METHOD_GET, '/explore', server: ['HTTP_Accept-Language' => 'en']);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['explore-tile-ed-visits', 'explore-tile-inpatient-stays'],
            $crawler->filter('[data-testid="explore-group-cases"] [data-testid^="explore-tile-"]')->each(static fn ($tile): string => (string) $tile->attr('data-testid')),
        );
    }
}
