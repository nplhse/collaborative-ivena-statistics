<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\DataRequest;

use App\Research\Application\DataRequest\DataRequestTimeline;
use App\Research\Application\DataRequest\TimelineEntry;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\TimelineEventType;
use App\Research\Domain\Enum\Visibility;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * Events that belong together become one timeline entry (ADR 045): the same person, the same visibility, at most ten
 * minutes apart, not separated by a comment.
 */
final class DataRequestTimelineTest extends TestCase
{
    private const array ALL = [Visibility::Internal, Visibility::Private, Visibility::Public];

    public function testEventsOfTheSamePersonWithinTenMinutesFormOneEntry(): void
    {
        [$request, $admin] = $this->request();
        $request->recordEvent(TimelineEventType::QuerySaved, $admin, Visibility::Public, new \DateTimeImmutable('2026-12-01 19:35'), ['query' => 'a', 'version' => 1]);
        $request->recordEvent(TimelineEventType::QuerySaved, $admin, Visibility::Public, new \DateTimeImmutable('2026-12-01 19:45'), ['query' => 'b', 'version' => 1]);

        $entries = DataRequestTimeline::build($request, self::ALL);

        self::assertSame([2], $this->eventCounts($entries));
    }

    public function testMoreThanTenMinutesStartANewEntry(): void
    {
        [$request, $admin] = $this->request();
        $request->recordEvent(TimelineEventType::QuerySaved, $admin, Visibility::Public, new \DateTimeImmutable('2026-12-01 19:35'), ['query' => 'a', 'version' => 1]);
        $request->recordEvent(TimelineEventType::QuerySaved, $admin, Visibility::Public, new \DateTimeImmutable('2026-12-01 19:45:01'), ['query' => 'b', 'version' => 1]);

        $entries = DataRequestTimeline::build($request, self::ALL);

        self::assertSame([1, 1], $this->eventCounts($entries));
    }

    public function testAnotherVisibilityStartsANewEntry(): void
    {
        [$request, $admin] = $this->request();
        $request->recordEvent(TimelineEventType::QuerySaved, $admin, Visibility::Public, new \DateTimeImmutable('2026-12-01 19:45'), ['query' => 'a', 'version' => 1]);
        $request->recordEvent(TimelineEventType::Released, $admin, Visibility::Private, new \DateTimeImmutable('2026-12-01 19:46'), ['release' => 1]);

        $entries = DataRequestTimeline::build($request, self::ALL);

        self::assertSame([1, 1], $this->eventCounts($entries));
    }

    public function testAnotherPersonStartsANewEntry(): void
    {
        [$request, $admin, $applicant] = $this->request();
        $request->recordEvent(TimelineEventType::Released, $admin, Visibility::Private, new \DateTimeImmutable('2026-12-01 19:46'), ['release' => 1]);
        $request->recordEvent(TimelineEventType::ExportRequested, $applicant, Visibility::Private, new \DateTimeImmutable('2026-12-01 19:47'), ['release' => 1]);

        $entries = DataRequestTimeline::build($request, self::ALL);

        self::assertSame([1, 1], $this->eventCounts($entries));
    }

    public function testACommentBetweenTwoEventsOfTheSamePersonEndsTheGroup(): void
    {
        [$request, , $applicant] = $this->request();
        $request->recordEvent(TimelineEventType::ExportRequested, $applicant, Visibility::Private, new \DateTimeImmutable('2026-12-01 19:58'), ['release' => 1]);
        $request->addComment($applicant, 'Thanks.', Visibility::Public, null, new \DateTimeImmutable('2026-12-01 19:59'));
        $request->recordEvent(TimelineEventType::ExportRequested, $applicant, Visibility::Private, new \DateTimeImmutable('2026-12-01 20:00'), ['release' => 1]);

        $entries = DataRequestTimeline::build($request, self::ALL);

        self::assertSame([1, 0, 1], $this->eventCounts($entries));
    }

    public function testTheLastEventOfAGroupIsTheLatestOne(): void
    {
        [$request, $admin] = $this->request();
        $request->recordEvent(TimelineEventType::QuerySaved, $admin, Visibility::Public, new \DateTimeImmutable('2026-12-01 19:35'), ['query' => 'a', 'version' => 1]);
        $request->recordEvent(TimelineEventType::QuerySaved, $admin, Visibility::Public, new \DateTimeImmutable('2026-12-01 19:36'), ['query' => 'b', 'version' => 1]);
        [$entry] = DataRequestTimeline::build($request, self::ALL);

        $last = $entry->lastEvent();

        self::assertSame(['query' => 'b', 'version' => 1], $last?->getDetails());
    }

    public function testACommentEntryHasNoLastEvent(): void
    {
        [$request, , $applicant] = $this->request();
        $request->addComment($applicant, 'Thanks.', Visibility::Public, null, new \DateTimeImmutable('2026-12-01 19:59'));
        [$entry] = DataRequestTimeline::build($request, self::ALL);

        $last = $entry->lastEvent();

        self::assertNull($last);
    }

    public function testTheReaderSeesOnlyTheLevelsTheReaderMayRead(): void
    {
        [$request, $admin, $applicant] = $this->request();
        $request->recordEvent(TimelineEventType::QuerySaved, $admin, Visibility::Public, new \DateTimeImmutable('2026-12-01 19:45'), ['query' => 'a', 'version' => 1]);
        $request->recordEvent(TimelineEventType::Released, $admin, Visibility::Private, new \DateTimeImmutable('2026-12-01 19:46'), ['release' => 1]);
        $request->addComment($applicant, 'Thanks.', Visibility::Public, null, new \DateTimeImmutable('2026-12-01 19:59'));

        $entries = DataRequestTimeline::build($request, [Visibility::Public]);

        self::assertSame([1, 0], $this->eventCounts($entries));
    }

    /**
     * A request of the applicant (user 2); user 1 is an administrator.
     *
     * @return array{DataRequest, User, User}
     */
    private function request(): array
    {
        $admin = $this->user(1);
        $applicant = $this->user(2);

        return [new DataRequest($applicant, $this->content(), new \DateTimeImmutable('2026-12-01 09:00')), $admin, $applicant];
    }

    /**
     * Number of events per entry; a comment entry has none.
     *
     * @param list<TimelineEntry> $entries
     *
     * @return list<int>
     */
    private function eventCounts(array $entries): array
    {
        return array_map(static fn (TimelineEntry $entry): int => \count($entry->events), $entries);
    }

    private function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }

    private function content(): DataRequestContent
    {
        return new DataRequestContent(
            title: 'Title',
            summary: 'Summary',
            institution: 'University',
            enrichmentPlanned: false,
            purpose: 'Purpose',
            periodFrom: new \DateTimeImmutable('2024-01-01'),
            periodTo: new \DateTimeImmutable('2024-12-31'),
            population: 'All allocations',
            variables: 'Month',
            granularity: 'Month',
            recipients: 'Team',
            enrichmentDetails: null,
            singleCases: false,
            description: 'Description',
            dataNeeds: 'Data needs',
            responsiblePersons: 'Dr. A',
            conflictsOfInterest: 'none',
            ethics: 'Not needed',
        );
    }
}
