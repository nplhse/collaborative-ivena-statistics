<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportExportPeriodSource;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The closure analytics overview is a shell; its blocks load in lazy frames (#1012). Fixture: hospital "Frame Own"
 * of the signed-in participant and hospital "Frame Foreign" of another participant, one closure each.
 */
#[ResetDatabase]
final class ClosureAnalyticsOverviewFramesTest extends WebTestCase
{
    use RebuildsClosureAnalysis;

    private const array FRAMES = [
        'stats-closure-duration',
        'stats-closure-volume-burden',
        'stats-closure-analysis',
        'stats-closure-data-coverage',
    ];

    private KernelBrowser $client;

    private int $ownId;

    private int $foreignId;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $owner = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $other = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->ownId = $this->seedClosure($owner, 'Frame Own', 'frame-own');
        $this->foreignId = $this->seedClosure($other, 'Frame Foreign', 'frame-foreign');
        $this->client->loginUser($owner);
    }

    public function testThePageRunsNoClosureCalculation(): void
    {
        $this->client->enableProfiler();

        $crawler = $this->client->request(Request::METHOD_GET, $this->ownPageUrl());

        self::assertResponseIsSuccessful();
        self::assertSame(self::FRAMES, $crawler->filter('turbo-frame[loading="lazy"][id^="stats-closure-"]')->each(static fn ($frame): string => (string) $frame->attr('id')));
        self::assertSame([], $this->closureCalculations());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frames(): iterable
    {
        foreach (self::FRAMES as $frame) {
            yield $frame => [$frame];
        }
    }

    #[DataProvider('frames')]
    public function testEveryFrameCarriesThePageQueryAndAnswersWithItsFrame(string $frame): void
    {
        $src = $this->frameUrl($frame);

        $this->client->request(Request::METHOD_GET, $src);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('hospital='.$this->ownId, $src);
        self::assertSelectorExists('turbo-frame#'.$frame);
    }

    /**
     * A frame request releases the session before its queries (#2589, #2593); the sign-in survives it, and the frame and the
     * next page still render.
     */
    public function testAFrameRequestKeepsTheSignIn(): void
    {
        $src = $this->frameUrl('stats-closure-analysis');

        $this->client->request(Request::METHOD_GET, $src, server: ['HTTP_TURBO_FRAME' => 'stats-closure-analysis']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#stats-closure-analysis');

        $this->client->request(Request::METHOD_GET, $this->ownPageUrl());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#stats-closure-analysis');
    }

    #[DataProvider('frames')]
    public function testAFrameOfAForeignHospitalShowsNothingOfIt(string $frame): void
    {
        $foreignUrl = str_replace('hospital='.$this->ownId, 'hospital='.$this->foreignId, $this->frameUrl($frame));
        $this->client->followRedirects(true);

        $this->client->request(Request::METHOD_GET, $foreignUrl);

        // The scope redirect of the page applies to the frame: it falls back to the user's own hospital.
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('hospital='.$this->foreignId, (string) $this->client->getRequest()->getUri());
        self::assertSelectorTextNotContains('body', 'Frame Foreign');
    }

    public function testTheAnalysisFrameLinksToThePageNotToItself(): void
    {
        $this->client->request(Request::METHOD_GET, $this->frameUrl('stats-closure-analysis'));

        $sortLink = $this->client->getCrawler()->filter('[data-testid="stats-closure-units"] a[href*="unitsSort="]')->first()->attr('href');

        self::assertNotNull($sortLink);
        self::assertStringStartsWith('/statistics/closure-analytics?', $sortLink);
    }

    public function testAScopeOfSeveralHospitalsHasNoImportCoverageFrame(): void
    {
        $this->loginWithoutOwnHospital();

        $crawler = $this->client->request(Request::METHOD_GET, '/statistics/closure-analytics?scope=public&period=all');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('turbo-frame#stats-closure-data-coverage'));
    }

    public function testTheImportCoverageFrameOfAScopeOfSeveralHospitalsIsEmpty(): void
    {
        $this->loginWithoutOwnHospital();

        $this->client->request(Request::METHOD_GET, '/statistics/closure-analytics/overview/coverage?scope=public&period=all');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#stats-closure-data-coverage');
        self::assertSelectorNotExists('[data-testid="stats-closure-data-coverage"]');
    }

    /**
     * A participant with a hospital of their own is redirected to it; without one, the public scope stays.
     */
    private function loginWithoutOwnHospital(): void
    {
        $this->client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']));
    }

    /**
     * The hospital has a closure of 2 hours in May 2026 from an import without an export period, and a closure import that
     * covers April 2026 without a closure. Nothing covers 2020.
     */
    public function testTheKeyFiguresTellMissingDataFromAPeriodWithoutAClosure(): void
    {
        ImportFactory::createOne([
            'hospital' => HospitalFactory::find($this->ownId),
            'type' => ImportType::CLOSURE,
            'status' => ImportStatus::COMPLETED,
            'exportStartsAt' => new \DateTimeImmutable('2026-04-01'),
            'exportEndsAt' => new \DateTimeImmutable('2026-05-01'),
            'exportPeriodSource' => ImportExportPeriodSource::DERIVED,
        ]);

        self::assertSame(['–not available', '–not available', '–not available'], $this->keyFigures('period=year&year=2020'));
        self::assertSame(["0\u{a0}min", 'n/anot applicable', 'n/anot applicable'], $this->keyFigures('period=month&year=2026&month=4'));
        self::assertSame("2\u{a0}h", $this->keyFigures('period=month&year=2026&month=5')[0]);
    }

    /**
     * @return list<string>
     */
    private function keyFigures(string $period): array
    {
        $values = [];
        foreach (['overview/duration', 'volume-burden'] as $frame) {
            $crawler = $this->client->request(Request::METHOD_GET, '/statistics/closure-analytics/'.$frame.'?scope=hospital&hospital='.$this->ownId.'&'.$period);
            self::assertResponseIsSuccessful();
            $values = [...$values, ...$crawler->filter('.h1')->each(static fn (Crawler $value): string => $value->text())];
        }

        return $values;
    }

    private function ownPageUrl(): string
    {
        return '/statistics/closure-analytics?scope=hospital&hospital='.$this->ownId.'&period=all';
    }

    private function frameUrl(string $frame): string
    {
        $crawler = $this->client->request(Request::METHOD_GET, $this->ownPageUrl());
        $src = $crawler->filter('turbo-frame#'.$frame)->attr('src');
        self::assertNotNull($src);

        return $src;
    }

    /**
     * The calculations of the overview blocks: the closure CTE of `ClosureTemporalSql` (`valid_closures`) and the
     * volume projection. The filter drawer of all closure tabs reads closure events for its choices; it stays on the page.
     *
     * @return list<string>
     */
    private function closureCalculations(): array
    {
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $calculations = [];
        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                $sql = (string) $query['sql'];
                if (str_contains($sql, 'valid_closures') || str_contains($sql, 'closure_volume_hour')) {
                    $calculations[] = $sql;
                }
            }
        }

        return $calculations;
    }

    private function seedClosure(User $owner, string $hospitalName, string $groupId): int
    {
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => $hospitalName,
            'state' => $state,
            'dispatchArea' => $dispatch,
            'owner' => $owner,
            'createdBy' => $owner,
        ]);
        $speciality = SpecialityFactory::createOne();
        $department = DepartmentFactory::createOne();
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $owner]);
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-05-01 10:00:00',
            'ends_at' => '2026-05-01 12:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => $hospitalName.' unit',
            'source_group_id' => $groupId,
            'source_recorded_at' => '2026-05-01 09:00:00',
            'source_changed_at' => '2026-05-01 09:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        return (int) $hospital->getId();
    }
}
