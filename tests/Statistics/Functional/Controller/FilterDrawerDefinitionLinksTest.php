<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use Symfony\Component\HttpFoundation\Request;

/**
 * #1531: the statistics filter drawer links to the definitions in the help. Every signed-in user may open the
 * glossary; only participants may open the data catalog (security.yaml, ADR 042).
 */
final class FilterDrawerDefinitionLinksTest extends DashboardControllerTestCase
{
    private const string PAGE = '/statistics/closed-department-assignments?scope=public&period=month&year=2025&month=6';

    public function testAUserSeesTheGlossaryLinksButNotTheDataCatalog(): void
    {
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame('/help/glossary/urgency', $crawler->filter('[data-testid="statistics-filter-urgency-definition"]')->attr('href'));
        self::assertSame('/help/glossary/clinical-indicators', $crawler->filter('[data-testid="statistics-filter-clinical-definition"]')->attr('href'));
        self::assertSelectorNotExists('[data-testid="statistics-filter-data-catalog"]');
    }

    public function testAParticipantAlsoSeesTheDataCatalogLink(): void
    {
        $client = $this->createClientAsParticipant();

        $crawler = $client->request(Request::METHOD_GET, self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame('/help/data-catalog/allocation', $crawler->filter('[data-testid="statistics-filter-data-catalog"]')->attr('href'));
        $client->request(Request::METHOD_GET, '/help/data-catalog/allocation');
        self::assertResponseIsSuccessful();
    }
}
