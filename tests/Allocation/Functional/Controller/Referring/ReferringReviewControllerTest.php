<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Referring;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Domain\Entity\Hospital;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The referring hospital review pages (ADR 054, section 7) on an invented fixture: hospital A 'Klinikum Musterstadt',
 * owned by the owner, receives 'aus KH Nordtal' twice and 'aus KH Irgendwo' once; hospital B 'Klinikum Nordtal'
 * without owner receives 'aus KH Woanders'. nordtal resolves to B by its name, irgendwo and woanders to nothing.
 */
#[ResetDatabase]
final class ReferringReviewControllerTest extends WebTestCase
{
    use FreeTextAllocationFixture;

    private KernelBrowser $client;

    private User $owner;

    /** @var array{int, int} hospital A, hospital B */
    private array $hospitals;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        [$hospitalA, $hospitalB] = $this->createFreeTextBase(2);
        $this->hospitals = [(int) $hospitalA->getId(), (int) $hospitalB->getId()];
        foreach ([[$hospitalA, 'Klinikum Musterstadt', 'Musterstadt'], [$hospitalB, 'Klinikum Nordtal', 'Nordtal']] as [$hospital, $name, $city]) {
            $this->connection()->executeStatement('UPDATE hospital SET name = :name, address_city = :city WHERE id = :id', ['name' => $name, 'city' => $city, 'id' => $hospital->getId()]);
        }
        $this->owner = UserFactory::createOne();
        $this->own($hospitalA);
        foreach (['aus KH Nordtal', 'aus KH Nordtal', 'aus KH Irgendwo'] as $notes) {
            $this->allocationWithNotes($notes, ['hospital' => $hospitalA]);
        }
        $this->allocationWithNotes('aus KH Woanders', ['hospital' => $hospitalB]);

        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);
    }

    public function testTheOwnerSeesTheTermsOfOwnHospitalsWithTheirProposal(): void
    {
        $this->client->loginUser($this->owner);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/referring-review');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-test="referring-review-progress"][data-done="0"][data-total="2"]');
        self::assertSelectorTextContains('table', 'nordtal');
        self::assertSelectorTextContains('table', 'Klinikum Nordtal');
        self::assertSelectorTextNotContains('table', 'woanders');
        self::assertStringNotContainsString('segment=rejected', (string) $crawler->filter('body')->html());

        $this->client->request(Request::METHOD_GET, '/tools/referring-review?segment=without_proposal');
        self::assertSelectorTextContains('table', 'irgendwo');
        self::assertSelectorTextNotContains('table', 'nordtal');
    }

    public function testAccessIsLimitedToOwnersAndTheirTerms(): void
    {
        $this->client->loginUser($this->owner);
        $this->client->request(Request::METHOD_GET, '/tools/referring-review/'.$this->termId('woanders'));
        self::assertResponseStatusCodeSame(404);

        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]));
        $this->client->request(Request::METHOD_GET, '/tools/referring-review');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * Start opens nordtal (two allocations) with hospital B preselected as the proposal; assigning it opens irgendwo.
     * A place decision without place shows an error; rejecting irgendwo leaves no open term and deletes its link.
     */
    public function testTheOwnerDecidesTheOpenTerms(): void
    {
        $this->client->loginUser($this->owner);

        $this->client->request(Request::METHOD_GET, '/tools/referring-review/start');
        self::assertResponseRedirects('/tools/referring-review/'.$this->termId('nordtal'));
        $crawler = $this->client->followRedirect();
        $form = $crawler->selectButton('referring_review[assignHospital]')->form();
        self::assertSame((string) $this->hospitals[1], $form->get('referring_review[hospital]')->getValue());

        $this->client->submit($form);
        self::assertResponseRedirects('/tools/referring-review/'.$this->termId('irgendwo'));

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('referring_review[markPlace]')->form());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#referring-review-form', 'Choose a place.');

        $this->client->submit($crawler->selectButton('referring_review[reject]')->form());
        self::assertResponseRedirects('/tools/referring-review');

        self::assertSame(
            [['term' => 'irgendwo', 'decision' => 'rejected', 'hospital_id' => null, 'links' => 0],
                ['term' => 'nordtal', 'decision' => 'hospital', 'hospital_id' => $this->hospitals[1], 'links' => 2],
                ['term' => 'woanders', 'decision' => null, 'hospital_id' => null, 'links' => 1]],
            $this->terms(),
        );
        self::assertSame(['decision'], $this->connection()->fetchFirstColumn("SELECT DISTINCT resolved_by FROM allocation_referring_term l JOIN referring_term t ON t.id = l.referring_term_id WHERE t.term = 'nordtal'"));
    }

    public function testOnlyAdministratorsCorrectDecidedTerms(): void
    {
        $this->client->loginUser($this->owner);
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/referring-review/'.$this->termId('irgendwo'));
        $this->client->submit($crawler->selectButton('referring_review[markPlace]')->form(['referring_review[place]' => 'Nordtal']));
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/referring-review/'.$this->termId('irgendwo'));
        self::assertSelectorNotExists('[data-test="referring-review-reopen"]');
        self::assertSelectorNotExists('#referring-review-actions button[name="referring_review[reject]"]');
        $this->client->submit($crawler->selectButton('referring_review[reopen]')->form());
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::ADMIN]]));
        $crawler = $this->client->request(Request::METHOD_GET, '/tools/referring-review/'.$this->termId('irgendwo'));
        self::assertSelectorExists('[data-test="referring-review-reopen"]');
        $this->client->submit($crawler->selectButton('referring_review[reopen]')->form());
        self::assertResponseRedirects('/tools/referring-review/'.$this->termId('irgendwo'));

        self::assertNull($this->connection()->fetchOne("SELECT decision FROM referring_term WHERE term = 'irgendwo'"));
        $this->client->request(Request::METHOD_GET, '/tools/referring-review?segment=rejected');
        self::assertResponseIsSuccessful();
    }

    /**
     * The details page (#3241) has the access rule of the review page and counts the owner's allocations only.
     */
    public function testTheTitleOpensTheDetailsOfOwnTerms(): void
    {
        $this->connection()->executeStatement("INSERT INTO allocation_referring_term (allocation_id, referring_term_id) SELECT l.allocation_id, (SELECT id FROM referring_term WHERE term = 'nordtal') FROM allocation_referring_term l JOIN referring_term t ON t.id = l.referring_term_id WHERE t.term = 'woanders'");
        $this->client->loginUser($this->owner);

        $crawler = $this->client->request(Request::METHOD_GET, '/tools/referring-review?search=nordtal');
        $link = $crawler->filter('table.table tbody td.data-table-cell--primary a')->link();
        $details = '/tools/referring-review/'.$this->termId('nordtal').'/details?search=nordtal';
        self::assertStringEndsWith($details, $link->getUri());

        $crawler = $this->client->click($link);
        self::assertResponseIsSuccessful();
        self::assertSame('2', $crawler->filter('[data-testid="referring-term-allocations"]')->text());
        self::assertSame('Klinikum Musterstadt: 2', $crawler->filter('[data-testid="referring-term-receiving"]')->text());
        self::assertCount(2, $crawler->filter('[data-testid="sample-allocations"] tbody a'));
        self::assertSelectorNotExists('[data-testid="referring-term-result"]');
        self::assertSelectorTextContains('[data-testid="referring-term-resolutions"]', 'Klinikum Nordtal');
        self::assertSame('/tools/referring-review/'.$this->termId('nordtal').'?search=nordtal', $crawler->filter('[data-testid="review-details-review"]')->attr('href'));

        $this->client->request(Request::METHOD_GET, '/tools/referring-review/'.$this->termId('woanders').'/details');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheDetailsOfADecidedTermOfferTheReviewOnlyToAdministrators(): void
    {
        $this->connection()->executeStatement("UPDATE referring_term SET decision = 'hospital', hospital_id = :id WHERE term = 'nordtal'", ['id' => $this->hospitals[1]]);
        $details = '/tools/referring-review/'.$this->termId('nordtal').'/details';

        $this->client->loginUser($this->owner);
        $crawler = $this->client->request(Request::METHOD_GET, $details);
        $publicId = $this->connection()->fetchOne('SELECT public_id FROM hospital WHERE id = :id', ['id' => $this->hospitals[1]]);
        self::assertSame('/explore/hospital/'.$publicId, $crawler->filter('[data-testid="referring-term-result"] a')->attr('href'));
        self::assertSelectorNotExists('[data-testid="review-details-review"]');

        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::ADMIN]]));
        $this->client->request(Request::METHOD_GET, $details);
        self::assertSelectorExists('[data-testid="review-details-review"]');
    }

    /**
     * @return list<array{term: string, decision: string|null, hospital_id: int|null, links: int}>
     */
    private function terms(): array
    {
        return array_map(
            static fn (array $row): array => [
                'term' => (string) $row['term'],
                'decision' => null === $row['decision'] ? null : (string) $row['decision'],
                'hospital_id' => null === $row['hospital_id'] ? null : (int) $row['hospital_id'],
                'links' => (int) $row['links'],
            ],
            $this->connection()->fetchAllAssociative('SELECT t.term, t.decision, t.hospital_id, (SELECT COUNT(*) FROM allocation_referring_term l WHERE l.referring_term_id = t.id) AS links FROM referring_term t ORDER BY t.term'),
        );
    }

    private function own(Hospital $hospital): void
    {
        $this->owner->addHospital($hospital);
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->flush();
    }

    private function termId(string $term): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM referring_term WHERE term = :term', ['term' => $term]);
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
