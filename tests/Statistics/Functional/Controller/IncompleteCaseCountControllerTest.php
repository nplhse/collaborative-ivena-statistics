<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * The mark "incomplete" at the central case count (#2996). Three hospitals with imports in the first quarter of 2026:
 *   Gap:     18 cases, imports for January and March, none for February
 *   Full, Other: 14 cases each, one import for the whole quarter
 */
#[Group('materialized-view')]
#[ShareSetUpBeforeClassChanges]
final class IncompleteCaseCountControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;
    use CreatesDataForTheClass;

    private const string NOW = '2026-04-15 12:00:00';

    private static int $gapHospitalId = 0;

    private static int $indicationId = 0;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::createDataForTheClass(self::seed(...));
    }

    /**
     * @return iterable<string, array{string, bool, list<string>}>
     */
    public static function views(): iterable
    {
        $overview = '/statistics/?scope=%s&period=%s';
        $insight = '/statistics/insights/indications/%%d?scope=%s&period=%s';
        $explorer = '/statistics/analysis/explorer?scope=%s&period=%s';
        $benchmarking = '/statistics/benchmarking?scope=%s&period=%s&comparison_scope=public&comparison_period=all';
        $compare = '/statistics/insights/compare?scope=%s&period=%s&subject_a_dimension=indications&subject_a_id=%%d&subject_b_dimension=indications&subject_b_id=%%d&comparison_scope=public&comparison_period=all';
        $march = 'month&year=2026&month=3';

        yield 'overview, own hospital' => [sprintf($overview, 'hospital:%d', 'all'), false, ['stats-overview-incomplete']];
        yield 'overview, own hospital, month without a gap' => [sprintf($overview, 'hospital:%d', $march), false, []];
        yield 'overview, all hospitals' => [sprintf($overview, 'public', 'all'), false, []];
        yield 'overview, all hospitals, administrator' => [sprintf($overview, 'public', 'all'), true, ['stats-overview-incomplete']];
        yield 'insights, own hospital' => [sprintf($insight, 'hospital:%d', 'all'), false, ['stats-indication-incomplete']];
        yield 'insights, all hospitals' => [sprintf($insight, 'public', 'all'), false, []];
        yield 'explorer, own hospital' => [sprintf($explorer, 'hospital:%d', 'all'), false, ['stats-analysis-explorer-data-basis-incomplete']];
        yield 'explorer, own hospital, month without a gap' => [sprintf($explorer, 'hospital:%d', $march), false, []];
        yield 'explorer, all hospitals' => [sprintf($explorer, 'public', 'all'), false, []];
        yield 'explorer, all hospitals, administrator' => [sprintf($explorer, 'public', 'all'), true, ['stats-analysis-explorer-data-basis-incomplete', 'stats-incomplete-periods-legend', 'stats-analysis-explorer-incomplete']];
        yield 'benchmarking, own hospital against all' => [sprintf($benchmarking, 'hospital:%d', 'all'), false, ['stats-benchmark-selection-incomplete-a']];
        yield 'benchmarking, administrator' => [sprintf($benchmarking, 'hospital:%d', 'all'), true, ['stats-benchmark-selection-incomplete-a', 'stats-benchmark-selection-incomplete-b']];
        yield 'insights compare, own hospital against all' => [sprintf($compare, 'hospital:%d', 'all'), false, ['stats-insights-compare-selection-incomplete-a']];
        yield 'insights compare, administrator, side A without a gap' => [sprintf($compare, 'hospital:%d', $march), true, ['stats-insights-compare-selection-incomplete-b']];
    }

    /**
     * @param list<string> $expected test ids of the marks on the page
     */
    #[DataProvider('views')]
    public function testOnlyViewersWhoMayKnowTheGapSeeTheMark(string $url, bool $administrator, array $expected): void
    {
        $crawler = $this->open($url, $administrator);

        self::assertSelectorNotExists('[data-testid="stats-comparison-withheld"]');
        self::assertSame($expected, $crawler->filter('[data-testid*="-incomplete"]')->extract(['data-testid']));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function emptyViews(): iterable
    {
        $february = 'scope=hospital:%d&period=month&year=2026&month=2';
        $april = 'scope=hospital:%d&period=month&year=2026&month=4';

        yield 'overview, month without imports' => ['/statistics/?'.$february, 'stats-overview-empty', true];
        yield 'overview, month after the last delivery' => ['/statistics/?'.$april, 'stats-overview-empty', false];
        yield 'insights, month without imports' => ['/statistics/insights/indications/%d?'.$february, 'stats-insights-empty', true];
        yield 'explorer, month without imports' => ['/statistics/analysis/explorer?'.$february, 'stats-analysis-explorer-chart-empty', true];
        yield 'explorer, month after the last delivery' => ['/statistics/analysis/explorer?'.$april, 'stats-analysis-explorer-chart-empty', false];
    }

    #[DataProvider('emptyViews')]
    public function testAnEmptySelectionNamesTheMissingImports(string $url, string $testId, bool $named): void
    {
        $crawler = $this->open($url, false);

        self::assertSame($named, str_contains($crawler->filter('[data-testid="'.$testId.'"]')->text(), 'imports of at least one hospital of this selection are missing'));
    }

    public function testTheExplorerDoesNotAdviseAgainstAnImportWhenImportsAreMissing(): void
    {
        $crawler = $this->open('/statistics/analysis/explorer?scope=hospital:%d&period=month&year=2026&month=2', false);

        self::assertStringNotContainsString('Importing more data will not fill', $crawler->filter('[data-testid="stats-analysis-explorer-chart-empty"]')->text());
    }

    private function open(string $url, bool $administrator): Crawler
    {
        $client = self::createClient();
        $client->followRedirects();
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $client->loginUser(UserFactory::find(['username' => $administrator ? 'incomplete-admin' : 'incomplete-owner']));

        $crawler = $client->request(Request::METHOD_GET, strtr($url, [
            'hospital:%d' => 'hospital:'.self::$gapHospitalId,
            '%d' => (string) self::$indicationId,
        ]));
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private static function seed(): void
    {
        $owner = UserFactory::createOne(['username' => 'incomplete-owner', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        UserFactory::createOne(['username' => 'incomplete-admin', 'roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        $other = UserFactory::createOne(['username' => 'incomplete-other']);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
        self::$indicationId = (int) IndicationNormalizedFactory::createOne(['name' => 'IncompleteNorm'])->getId();

        $imports = [
            ...self::hospital('Gap', $owner, [['2026-01-01', 31, 9], ['2026-03-01', 31, 9]]),
            ...self::hospital('Full', $other, [['2026-01-01', 90, 14]]),
            ...self::hospital('Other', $other, [['2026-01-01', 90, 14]]),
        ];
        self::rebuildProjectionForImports($imports);
        self::refreshOverviewMaterializedViews();
    }

    /**
     * @param list<array{string, int, int}> $imports first day, number of days, number of cases
     *
     * @return list<int> import ids
     */
    private static function hospital(string $name, User $owner, array $imports): array
    {
        $hospital = HospitalFactory::createOne(['name' => 'Incomplete '.$name, 'owner' => $owner, 'createdBy' => $owner]);
        if ('Gap' === $name) {
            self::$gapHospitalId = (int) $hospital->getId();
        }

        $ids = [];
        foreach ($imports as [$firstDay, $days, $cases]) {
            $start = new \DateTimeImmutable($firstDay);
            $import = ImportFactory::createOne([
                'hospital' => $hospital,
                'createdBy' => $owner,
                'type' => ImportType::ALLOCATION,
                'status' => ImportStatus::COMPLETED,
                'exportStartsAt' => $start,
                'exportEndsAt' => $start->modify(sprintf('+%d days', $days)),
            ]);
            $ids[] = (int) $import->getId();
            for ($i = 0; $i < $cases; ++$i) {
                // The first and the last day of the import have a case.
                $createdAt = $start->modify(sprintf('+%d days 10 hours', intdiv($i * ($days - 1), $cases - 1)));
                AllocationFactory::createOne([
                    'import' => $import,
                    'hospital' => $hospital,
                    'indicationNormalized' => IndicationNormalizedFactory::find(self::$indicationId),
                    'createdAt' => $createdAt,
                    'arrivalAt' => $createdAt->modify('+20 minutes'),
                ]);
            }
        }

        return $ids;
    }
}
