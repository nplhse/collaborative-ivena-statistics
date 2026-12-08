<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Glossary;

use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ShowCatalogGlossaryControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;
    use Factories;

    public function testGlossaryIndexListsEntriesAndRelatedCatalogs(): void
    {
        $client = $this->createClientAsAreaUser();
        $client->request(Request::METHOD_GET, '/help/glossary');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="glossary-index"]');
        self::assertSelectorExists('[data-testid="glossary-entry"]');
        self::assertSelectorNotExists('[data-testid="glossary-related-infection"]');
        self::assertSelectorNotExists('[data-testid="glossary-related-secondary-transport"]');
    }

    public function testUrgencyGlossaryShowsTermsWithAllocationFilters(): void
    {
        $client = $this->createClientAsAreaUser();
        $crawler = $client->request(Request::METHOD_GET, '/help/glossary/urgency');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="glossary-detail"]');
        self::assertSelectorTextContains('[data-testid="glossary-title"]', 'Urgency');

        $href = $crawler->filter('[data-testid="glossary-term-filter"]')->first()->attr('href');
        self::assertNotNull($href);
        self::assertStringContainsString('urgency=1', $href);
        self::assertSelectorTextContains('[data-testid="glossary-catalog-usages"]', 'Stored as');
    }

    /**
     * #1541: a registered user without the participant role reads the definitions, but gets neither the "Stored as"
     * links into the data catalog nor the filters into the Explore allocation list, which both need the role.
     */
    public function testARegisteredUserSeesTheDefinitionsWithoutLinksToParticipantPages(): void
    {
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/help/glossary/urgency');

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('[data-testid="glossary-term"]')->count());
        self::assertSelectorNotExists('[data-testid="glossary-catalog-usages"]');
        self::assertSelectorNotExists('[data-testid="glossary-term-filter"]');
        self::assertStringNotContainsString('/help/data-catalog', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('/explore/allocation', (string) $client->getResponse()->getContent());
    }

    /**
     * @param list<array{string, string}> $expected variable key and data catalog link of every usage on the page
     */
    #[DataProvider('usageProvider')]
    public function testGlossaryPagesLinkToTheCatalogVariablesThatStoreThem(string $slug, array $expected): void
    {
        $client = $this->createClientAsAreaUser();

        $crawler = $client->request(Request::METHOD_GET, '/help/glossary/'.$slug);

        self::assertResponseIsSuccessful();
        self::assertSame($expected, $this->usages($crawler->filter('[data-testid="glossary-section"]')));
    }

    /**
     * @return array<string, array{slug: string, expected: list<array{string, string}>}>
     */
    public static function usageProvider(): array
    {
        return [
            'one term stored in two tables' => ['slug' => 'urgency', 'expected' => [
                ['allocation.urgency', '/help/data-catalog/allocation#allocation-urgency'],
                ['mci_case.urgency', '/help/data-catalog/mci_case#mci-case-urgency'],
            ]],
            'one variable per section' => ['slug' => 'hospital-classifications', 'expected' => [
                ['hospital.tier', '/help/data-catalog/hospital#hospital-tier'],
                ['hospital.size', '/help/data-catalog/hospital#hospital-size'],
                ['hospital.location', '/help/data-catalog/hospital#hospital-location'],
            ]],
            'a page without stored variables' => ['slug' => 'clinical-indicators', 'expected' => []],
        ];
    }

    public function testUnknownGlossarySlugReturnsNotFound(): void
    {
        $client = $this->createClientAsAreaUser();
        $client->request(Request::METHOD_GET, '/help/glossary/unknown');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return list<array{string, string}>
     */
    private function usages(Crawler $section): array
    {
        return $section->filter('[data-testid="glossary-catalog-usage"]')->each(
            static fn (Crawler $link): array => [(string) $link->attr('data-variable-key'), (string) $link->attr('href')],
        );
    }
}
