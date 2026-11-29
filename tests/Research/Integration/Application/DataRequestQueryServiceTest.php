<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Application;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestQueryService;
use App\Research\Application\DataRequest\DataRequestRefused;
use App\Research\Application\DataRequest\DataRequestReviewService;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestEvent;
use App\Research\Domain\Entity\DataRequestQuery;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Enum\TimelineEventType;
use App\Research\Domain\Enum\VoteChoice;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Administrators manage the export queries of an approved request (ADR 045): each query with its own versions, checked
 * by the real QueryGuard when saved, and a dry run on the real export connection. Who may manage is in
 * DataRequestAccessTest, the rules of names and versions in DataRequestQueryTest.
 */
#[ResetDatabase]
final class DataRequestQueryServiceTest extends KernelTestCase
{
    use Factories;

    private const string ALLOWED = 'SELECT count(*) AS allocations, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a';
    private const string BLOCKED = 'SELECT h.name, array_agg(DISTINCT h.id) AS _hospital_ids FROM hospital h GROUP BY h.name';

    /**
     * Steps of a Board member on a query of an approved request.
     *
     * @return iterable<string, array{\Closure(DataRequestQueryService, User, DataRequestQuery): void}>
     */
    public static function stepsOfABoardMember(): iterable
    {
        yield 'add' => [static function (DataRequestQueryService $queries, User $member, DataRequestQuery $query): void {
            $queries->add($member, $query->getRequest(), 'x', 'X.', QueryKind::Aggregated, self::ALLOWED);
        }];
        yield 'revise' => [static function (DataRequestQueryService $queries, User $member, DataRequestQuery $query): void {
            $queries->revise($member, $query, 'X.', self::ALLOWED);
        }];
        yield 'dry run' => [static function (DataRequestQueryService $queries, User $member, DataRequestQuery $query): void {
            $queries->dryRun($member, $query);
        }];
    }

    public function testAnAdministratorAddsAQueryThatPassesTheCheck(): void
    {
        $request = $this->approved();

        $this->queries()->add(UserFactory::new()->asAdmin()->create(), $request, ' total ', 'All allocations.', QueryKind::Aggregated, self::ALLOWED);

        self::assertTrue($this->query($request, 'total')->getCurrentVersion()->passesCheck());
    }

    public function testAQueryOnABlockedColumnIsSavedButFailsTheCheck(): void
    {
        $request = $this->approved();

        $this->queries()->add(UserFactory::new()->asAdmin()->create(), $request, 'names', 'Hospital names.', QueryKind::Aggregated, self::BLOCKED);

        self::assertFalse($this->query($request, 'names')->getCurrentVersion()->passesCheck());
    }

    public function testAQueryNameIsUsedOnlyOnce(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approved();
        $this->queries()->add($admin, $request, 'total', 'All allocations.', QueryKind::Aggregated, self::ALLOWED);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::QUERY_INVALID));

        $this->queries()->add($admin, $request, 'total', 'Again.', QueryKind::Aggregated, self::ALLOWED);
    }

    public function testARevisionWithoutSqlIsRefused(): void
    {
        [$admin, $total] = $this->total();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::QUERY_INVALID));

        $this->queries()->revise($admin, $total, 'X.', ' ');
    }

    public function testTheSameSqlWithAnotherDescriptionIsNoNewVersion(): void
    {
        [$admin, $total] = $this->total();

        $this->queries()->revise($admin, $total, 'Only the description changes.', self::ALLOWED);

        self::assertCount(1, $total->getVersions());
        self::assertSame('Only the description changes.', $total->getDescription());
    }

    public function testChangedSqlIsANewCheckedVersionInTheTimeline(): void
    {
        [$admin, $total] = $this->total();

        $this->queries()->revise($admin, $total, 'All allocations.', self::ALLOWED.' HAVING count(*) > 0');

        self::assertCount(2, $total->getVersions());
        self::assertTrue($total->getCurrentVersion()->passesCheck());
        $saved = array_filter($total->getRequest()->getEvents(), static fn (DataRequestEvent $event): bool => TimelineEventType::QuerySaved === $event->getType());
        self::assertCount(2, $saved, 'the added query and its new version');
    }

    public function testADryRunRecordsTheRows(): void
    {
        [$admin, $total] = $this->total();

        $this->queries()->dryRun($admin, $total);

        self::assertSame(1, $total->getCurrentVersion()->getDryRun()['rows'] ?? null, 'one total row, no allocations in the fixture');
    }

    public function testADryRunNeedsAPassingCheck(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approved();
        $this->queries()->add($admin, $request, 'names', 'Hospital names.', QueryKind::Aggregated, self::BLOCKED);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::QUERY_CHECK_FAILED));

        $this->queries()->dryRun($admin, $this->query($request, 'names'));
    }

    /**
     * @param \Closure(DataRequestQueryService, User, DataRequestQuery): void $step
     */
    #[DataProvider('stepsOfABoardMember')]
    public function testOnlyAdministratorsManageQueries(\Closure $step): void
    {
        [, $total] = $this->total();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_ALLOWED));

        $step($this->queries(), UserFactory::new()->asBoardMember()->create(), $total);
    }

    /**
     * An administrator and the checked query "total" of an approved request.
     *
     * @return array{User, DataRequestQuery}
     */
    private function total(): array
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $request = $this->approved();
        $this->queries()->add($admin, $request, 'total', 'All allocations.', QueryKind::Aggregated, self::ALLOWED);

        return [$admin, $this->query($request, 'total')];
    }

    private function query(DataRequest $request, string $name): DataRequestQuery
    {
        $query = $request->findQuery($name);
        self::assertInstanceOf(DataRequestQuery::class, $query);

        return $query;
    }

    private function approved(): DataRequest
    {
        $request = $this->submitted(UserFactory::new()->asParticipant()->create());
        $member = UserFactory::new()->asBoardMember()->create();
        $review = self::getContainer()->get(DataRequestReviewService::class);
        $review->openRound($member, $request);
        $review->castVote($member, $request, VoteChoice::Approve, null);

        return $request;
    }

    private function submitted(User $applicant): DataRequest
    {
        $draft = new DataRequestDraft();
        $draft->title = 'Stroke pathways';
        $draft->summary = 'Summary';
        $draft->institution = 'University';
        $draft->purpose = 'Purpose';
        $draft->periodFrom = new \DateTimeImmutable('2024-01-01');
        $draft->periodTo = new \DateTimeImmutable('2024-12-31');
        $draft->population = 'All allocations';
        $draft->variables = 'Month';
        $draft->granularity = 'Month';
        $draft->recipients = 'Team';
        $draft->description = 'Description';
        $draft->dataNeeds = 'Data needs';
        $draft->responsiblePersons = 'Dr. A';
        $draft->conflictsOfInterest = 'none';
        $draft->ethics = 'Not needed';

        $service = self::getContainer()->get(DataRequestService::class);
        $request = $service->createDraft($applicant, $draft);
        $service->submit($applicant, $request);

        return $request;
    }

    private function queries(): DataRequestQueryService
    {
        return self::getContainer()->get(DataRequestQueryService::class);
    }
}
