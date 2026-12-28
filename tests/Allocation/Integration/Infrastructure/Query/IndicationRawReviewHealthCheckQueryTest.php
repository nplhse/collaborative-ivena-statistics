<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus as Status;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\IndicationRawReviewHealthCheckQuery;
use App\Allocation\Infrastructure\Query\IndicationRawReviewHealthCheckResult;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Fixture: seven raw terms, each breaking at most two mapping rules.
 *
 * | raw    | target | normalized | status       | reviewed by | first matcher | breaks                                              |
 * |--------|--------|------------|--------------|-------------|---------------|-----------------------------------------------------|
 * | clean  | A      | A          | matched      | yes         | yes           | –                                                   |
 * | open 1 | A      | A          | needs_review | –           | –             | target_not_matched, target_without_first_matcher    |
 * | open 2 | A      | A          | needs_review | –           | –             | target_not_matched, target_without_first_matcher    |
 * | lost   | –      | –          | matched      | –           | –             | matched_without_target, matched_without_reviewed_by |
 * | noise  | –      | B          | unreviewed   | –           | –             | normalized_without_target                           |
 * | split  | A      | B          | matched      | yes         | yes           | target_normalized_mismatch                          |
 * | fix    | A      | B          | needs_review | yes         | yes           | target_not_matched (a pending correction, #3456)    |
 * | stuck  | –      | –          | needs_review | –           | –             | needs_review_without_target                         |
 *
 * Allocations of "clean": one without a normalized indication, one with B instead of A.
 */
#[ResetDatabase]
final class IndicationRawReviewHealthCheckQueryTest extends KernelTestCase
{
    /** @var array<string, IndicationRaw> */
    private array $raws = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->seed();
    }

    public function testMappingChecksCountTheRawTermsThatBreakEachRule(): void
    {
        $results = $this->query()->runMappingIntegrityChecks();

        self::assertSame([
            'target_not_matched' => 3,
            'matched_without_target' => 1,
            'normalized_without_target' => 1,
            'target_normalized_mismatch' => 1,
            'needs_review_without_target' => 1,
            'matched_without_reviewed_by' => 1,
            'target_without_first_matcher' => 2,
        ], $this->counts($results));
    }

    public function testRunAllAddsStatusCountsAndAllocationChecks(): void
    {
        $counts = $this->counts($this->query()->runAll());

        self::assertSame(8, $counts['raw_total']);
        self::assertSame(3, $counts['raw_by_status:matched']);
        self::assertSame(4, $counts['raw_by_status:needs_review']);
        self::assertSame(1, $counts['raw_by_status:unreviewed']);
        self::assertSame(5, $counts['raw_open_queue']);
        self::assertSame(1, $counts['alloc_primary_missing_normalized']);
        self::assertSame(1, $counts['alloc_primary_normalized_mismatch']);
        self::assertSame(0, $counts['projection_orphan_rows']);
    }

    public function testSampleIdsAreOrderedAndLimited(): void
    {
        $ids = $this->query()->fetchSampleIds('target_not_matched', 1);

        self::assertSame([$this->raws['open 1']->getId()], $ids);
    }

    public function testAnUnknownCheckHasNoSamples(): void
    {
        self::assertSame([], $this->query()->fetchSampleIds('unknown'));
    }

    /**
     * @param list<IndicationRawReviewHealthCheckResult> $results
     *
     * @return array<string, int>
     */
    private function counts(array $results): array
    {
        $counts = [];
        foreach ($results as $result) {
            $counts[$result->id] = $result->count;
        }

        return $counts;
    }

    private function seed(): void
    {
        $reviewer = UserFactory::createOne(['username' => 'reviewer']);
        $a = IndicationNormalizedFactory::createOne(['name' => 'A']);
        $b = IndicationNormalizedFactory::createOne(['name' => 'B']);

        $this->raw('clean', 1, $a, null, Status::Matched, $reviewer);
        $this->raw('open 1', 2, $a, null, Status::NeedsReview, null);
        $this->raw('open 2', 3, $a, null, Status::NeedsReview, null);
        $this->raw('lost', 4, null, null, Status::Matched, null);
        $this->raw('noise', 5, null, $b, Status::Unreviewed, null);
        $this->raw('split', 6, $a, $b, Status::Matched, $reviewer);
        $this->raw('fix', 8, $a, $b, Status::NeedsReview, $reviewer);
        $this->raw('stuck', 7, null, null, Status::NeedsReview, null);

        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'North', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        ImportFactory::createOne(['hospital' => $hospital]);
        AssignmentFactory::createOne(['name' => 'Rettungsdienst']);
        DepartmentFactory::createOne(['name' => 'Innere']);
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        AllocationFactory::createOne(['indicationRaw' => $this->raws['clean'], 'indicationNormalized' => null]);
        AllocationFactory::createOne(['indicationRaw' => $this->raws['clean'], 'indicationNormalized' => $b]);
    }

    private function raw(string $name, int $code, ?IndicationNormalized $target, ?IndicationNormalized $normalized, Status $status, ?User $reviewer): void
    {
        $raw = IndicationRawFactory::createOne([
            'code' => $code,
            'name' => $name,
            'target' => $target,
            'reviewStatus' => $status,
            'reviewedBy' => $reviewer,
            'firstMatchedBy' => $reviewer,
        ]);
        if ($normalized instanceof IndicationNormalized) {
            $raw->setNormalized($normalized);
            self::getContainer()->get('doctrine')->getManager()->flush();
        }

        $this->raws[$name] = $raw;
    }

    private function query(): IndicationRawReviewHealthCheckQuery
    {
        return self::getContainer()->get(IndicationRawReviewHealthCheckQuery::class);
    }
}
