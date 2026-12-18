<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The local map page of the data preparation tool, which the plugin owns since #2737, the guide's links to it and to
 * the match review (#2464), and the template download with the ed_visit local map (#1130): department names, care
 * levels and dispositions.
 */
#[ResetDatabase]
final class EdVisitDataPrepLocalMapPageTest extends WebTestCase
{
    use EncounterTestFixtures;
    use Factories;

    public function testPageNeedsTheBetaRole(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user(['ROLE_USER', 'ROLE_PARTICIPANT']));

        $client->request(Request::METHOD_GET, '/tools/data-prep/local-map');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testTheGuideLinksThePageOfTheLocalMap(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $crawler = $client->request(Request::METHOD_GET, '/tools/data-prep');

        self::assertResponseIsSuccessful();
        self::assertSame('/tools/data-prep/local-map', $crawler->filter('[data-test="data-prep-local-map-link"]')->attr('href'));
        self::assertSame(['/tools/data-prep/local-map'], $crawler->filter('[data-test="data-prep-step-map"] a')->each(static fn ($link): ?string => $link->attr('href')));
        self::assertSelectorNotExists('[data-test="data-prep-map-not-needed"]', 'the ED local map makes step 2 needed (#2743)');
    }

    public function testTheGuideLinksTheMatchReview(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $crawler = $client->request(Request::METHOD_GET, '/tools/data-prep');

        $review = $crawler->filter('[data-test="data-prep-review"][href="/tools/encounter-review"]');
        self::assertCount(1, $review);
        self::assertSame('ED match review', trim($review->text()));
    }

    public function testLocalMapHelpListsUniqueDepartmentNamesAndTheAllowedValues(): void
    {
        $client = self::createClient();
        $createdBy = UserFactory::createOne();
        foreach (['Unfallchirurgie', 'Innere Medizin', 'Kardiologie', 'kardiologie'] as $name) {
            DepartmentFactory::createOne(['name' => $name, 'createdBy' => $createdBy]);
        }

        $client->loginUser($this->user());
        $crawler = $client->request(Request::METHOD_GET, '/tools/data-prep/local-map');

        self::assertResponseIsSuccessful();
        self::assertSame('Mappings', trim($crawler->filter('.breadcrumb-item.active')->text()));
        self::assertSame('/tools/data-prep/local-map-template.json', $crawler->filter('[data-test="data-prep-local-map-template"]')->attr('href'));
        self::assertSame(
            ['Innere Medizin', 'Unfallchirurgie'],
            $crawler->filter('[data-test="data-prep-department-name"]')->each(static fn ($item): string => trim($item->text())),
            'a name two catalog entries share is not resolvable and not listed',
        );
        self::assertStringContainsString('icu', $crawler->filter('[data-test="data-prep-care-levels"]')->text());
        self::assertStringContainsString('transferred_external', $crawler->filter('[data-test="data-prep-dispositions"]')->text());
        self::assertStringContainsString('"encounter-local-map"', $crawler->filter('[data-test="data-prep-local-map-example"]')->text());
    }

    public function testTemplateDownloadIsAnEmptyLocalMap(): void
    {
        $client = self::createClient();
        $client->loginUser($this->user());

        $client->request(Request::METHOD_GET, '/tools/data-prep/local-map-template.json');

        self::assertResponseIsSuccessful();
        self::assertSame('attachment; filename=encounter-local-map-template.json', $client->getResponse()->headers->get('Content-Disposition'));
        self::assertSame([
            'format' => 'encounter-local-map',
            'version' => 1,
            'profile' => 'orbis-mts',
            'hospital' => '',
            'departments' => [],
            'stations' => [],
            'dispositions' => [],
        ], json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }
}
