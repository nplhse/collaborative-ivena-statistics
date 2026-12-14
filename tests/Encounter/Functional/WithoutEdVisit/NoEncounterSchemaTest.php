<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\WithoutEdVisit;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Kernel\KernelWithoutEncounterSchemas;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The application without any encounter schema (#1300 step 5).
 * The encounter import and the data preparation tool are hidden; grants and keys stay manageable.
 *
 * Moved/covered:
 * - no data preparation entry on the Tools page → tests/Encounter/Integration/UI/DataPrep/
 *   DataPrepContributionsWithoutSchemasTest::testWithoutAnySchemaTheToolHasNoContribution (this kernel has no
 *   contribution) and tests/Encounter/Unit/UI/Navigation/DataPrepToolProviderTest::testWithoutContributionsTheToolEntryIsGone.
 */
#[ResetDatabase]
final class NoEncounterSchemaTest extends WebTestCase
{
    use EncounterTestFixtures;
    use Factories;
    use NoMissingRouteLinks;

    private KernelBrowser $client;

    #[\Override]
    protected static function getKernelClass(): string
    {
        return KernelWithoutEncounterSchemas::class;
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testTheImportFormOffersOnlyAllocationsAndClosures(): void
    {
        $this->client->loginUser($this->uploader());

        $crawler = $this->client->request(Request::METHOD_GET, '/import/new');

        // Without schemas the encounter type is not offered; allocations and closure lists remain (#1350).
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Allocation', 'Closure'],
            $crawler->filter('select[name="import_create[type]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('data-import-type')),
        );
        self::assertCount(0, $crawler->filter('select[name="import_create[encounterSchema]"]'));
    }

    public function testTheDataPrepToolIsNotFound(): void
    {
        $this->client->loginUser($this->uploader());

        $this->client->request(Request::METHOD_GET, '/tools/data-prep');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hospitalEncounterPages(): iterable
    {
        yield 'grants' => ['encounter-access'];
        yield 'key' => ['encounter-key'];
    }

    #[DataProvider('hospitalEncounterPages')]
    public function testTheGrantAndKeyPagesOpen(string $page): void
    {
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $this->client->loginUser($owner);

        $this->client->request(Request::METHOD_GET, '/hospitals/'.$hospital->getId().'/edit/'.$page);

        self::assertResponseIsSuccessful();
    }

    public function testNoMenuEntryPointsToAMissingRoute(): void
    {
        $admin = $this->user(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA', 'ROLE_ENCOUNTER_CATALOG_REVIEWER']);
        $this->hospital($admin);
        $this->client->loginUser($admin);

        $this->assertNoLinkToAMissingRoute($this->client, ['/', '/tools', '/explore', '/hospitals', '/admin', '/import/new']);
    }

    /** A user with the grants to upload and review encounter data of a hospital the user owns. */
    private function uploader(): User
    {
        $user = $this->user();
        $this->encounterGrant($this->hospital($user), $user, [EncounterGrantAction::Upload, EncounterGrantAction::Review]);

        return $user;
    }
}
