<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosureAnalytics;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureCoverageQuery;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ClosureCoverageQueryTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function exportEnds(): iterable
    {
        yield 'end at the start of April' => ['2026-04-01 00:00:00', ['2026-03']];
        yield 'end one day into April' => ['2026-04-02 00:00:00', ['2026-03', '2026-04']];
    }

    /**
     * @param list<string> $expectedMonths
     */
    #[DataProvider('exportEnds')]
    public function testAnExportCoversAMonthOnlyWhenItReachesIntoIt(string $exportEndsAt, array $expectedMonths): void
    {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $hospital = HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'owner' => $user,
            'createdBy' => $user,
        ]);
        ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'type' => ImportType::CLOSURE,
            'status' => ImportStatus::COMPLETED,
            'exportStartsAt' => new \DateTimeImmutable('2026-03-01 00:00:00'),
            'exportEndsAt' => new \DateTimeImmutable($exportEndsAt),
        ]);

        $coverage = self::getContainer()->get(ClosureCoverageQuery::class)->closureMonths([(int) $hospital->getId()]);

        self::assertSame($expectedMonths, $coverage->months());
    }
}
