<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Functional\Controller;

use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalogCuration;
use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalogFirstSeenWriter;
use Cois\Plugin\EdVisit\Domain\Entity\MtsAlias;
use Cois\Plugin\EdVisit\Domain\Entity\MtsDiagram;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogSource;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The public MTS catalog for the data preparation tool (#1157): the curated seed (40 diagrams, 70 indicators) and
 * the aliases to curated entries, among them the alias of a merged entry. A provisional entry and an alias to it are
 * left out. Read only, no session, cacheable. Which entries and aliases the catalog lists is covered by
 * MtsCatalogTest::testToolCatalogListsCuratedEntriesAndTheirAliases; here they come from the database.
 *
 * Moved from DataPrepToolControllerTest::testMtsCatalogIsPublicWithoutCookies (#1348).
 */
#[ResetDatabase]
final class MtsCatalogForDataPrepControllerTest extends WebTestCase
{
    use Factories;

    public function testTheCatalogIsPublicCacheableAndSetsNoCookies(): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, '/data-prep/mts-catalog.json', server: ['HTTP_ORIGIN' => 'null']);

        self::assertResponseIsSuccessful();
        $response = $client->getResponse();
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame([], $response->headers->getCookies(), 'The catalog must not set cookies.');
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame('300', $response->headers->getCacheControlDirective('max-age'));
        self::assertNotNull($response->getEtag());
    }

    public function testTheCatalogListsTheCuratedEntriesAndTheirAliases(): void
    {
        $client = self::createClient();
        $this->curateAliasesAndAMergedEntry();

        $client->request(Request::METHOD_GET, '/data-prep/mts-catalog.json');

        /** @var array{format: string, version: int, id: string, diagrams: list<array{code: string, name: string, englishName: ?string}>, indicators: list<array<string, mixed>>, aliases: array{diagrams: array<string, string>, indicators: list<string>|array<string, string>}} $catalog */
        $catalog = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['encounter-mts-catalog', 1, 'mts-de'], [$catalog['format'], $catalog['version'], $catalog['id']]);
        self::assertCount(40, $catalog['diagrams'], 'the curated seed; neither the provisional nor the merged entry');
        self::assertCount(70, $catalog['indicators']);
        self::assertContains(['code' => 'thoraxschmerz', 'name' => 'Thoraxschmerz', 'englishName' => 'Chest pain'], $catalog['diagrams']);
        self::assertNotContains('zz_neu', array_column($catalog['diagrams'], 'code'));
        self::assertSame(['brust_schmerzen' => 'thoraxschmerz', 'thorax_schmerz' => 'thoraxschmerz'], $catalog['aliases']['diagrams']);
        self::assertSame([], $catalog['aliases']['indicators']);
    }

    public function testAnUnchangedCatalogIsNotSentAgain(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/data-prep/mts-catalog.json');
        $etag = $client->getResponse()->getEtag();

        $client->request(Request::METHOD_GET, '/data-prep/mts-catalog.json', server: ['HTTP_IF_NONE_MATCH' => $etag]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_MODIFIED);
    }

    private function curateAliasesAndAMergedEntry(): void
    {
        $container = self::getContainer();
        $firstSeen = $container->get(MtsCatalogFirstSeenWriter::class);
        self::assertInstanceOf(MtsCatalogFirstSeenWriter::class, $firstSeen);
        $firstSeen->record(MtsCatalogKind::Diagram, ['zz_neu' => new \DateTimeImmutable('2026-11-14 09:00')]);
        $curation = $container->get(MtsCatalogCuration::class);
        self::assertInstanceOf(MtsCatalogCuration::class, $curation);
        $curation->createAlias(new MtsAlias(MtsCatalogKind::Diagram, '', 'Brust Schmerzen', 'thoraxschmerz'));
        $curation->createAlias(new MtsAlias(MtsCatalogKind::Diagram, '', 'ZZ alt', 'zz_neu'));
        $merged = new MtsDiagram('', 'Thorax Schmerz', MtsCatalogSource::Manual, MtsCatalogStatus::Provisional);
        $curation->createEntry($merged);
        $entityManager = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $thorax = $entityManager->getRepository(MtsDiagram::class)->findOneBy(['code' => 'thoraxschmerz']);
        self::assertInstanceOf(MtsDiagram::class, $thorax);
        $curation->merge($merged, $thorax);
    }
}
