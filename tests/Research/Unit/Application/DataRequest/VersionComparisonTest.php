<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\DataRequest;

use App\Research\Application\DataRequest\FieldChange;
use App\Research\Application\DataRequest\VersionComparison;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestVersion;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Field-by-field comparison of two versions, and the pair a reader compares (ADR 045).
 */
final class VersionComparisonTest extends TestCase
{
    /**
     * The request of user 1 has the submitted versions 1 and 2 and the open version 3.
     *
     * @return iterable<string, array{int, int, int, list<int>, int, int}>
     */
    public static function pairs(): iterable
    {
        yield 'the applicant, by default the latest with the one before' => [1, 0, 0, [1, 2, 3], 2, 3];
        yield 'another reader, without the open version' => [2, 0, 0, [1, 2], 1, 2];
        yield 'the applicant, a chosen pair' => [1, 1, 3, [1, 2, 3], 1, 3];
        yield 'another reader, the open version falls back to the latest submitted one' => [2, 1, 3, [1, 2], 1, 2];
    }

    public function testOnlyChangedFieldsAreListedInFormOrder(): void
    {
        [$first, $second] = $this->versions(
            ['variables' => "Month\nPZC", 'periodTo' => '2024-12-31', 'singleCases' => false, 'ethics' => 'Not needed'],
            ['variables' => "Month\nPZC\nAge group", 'periodTo' => '2025-06-30', 'singleCases' => true, 'ethics' => 'Vote 2025-03'],
        );

        $changes = VersionComparison::compare($first, $second, true);

        self::assertSame(['periodTo', 'variables', 'singleCases', 'ethics'], array_map(static fn (FieldChange $change): string => $change->field, $changes));
        self::assertSame(['2024-12-31', '2025-06-30'], [$changes[0]->before, $changes[0]->after]);
        self::assertSame(FieldChange::DATE, $changes[0]->kind);
        self::assertSame(['0', '1'], [$changes[2]->before, $changes[2]->after]);
        self::assertSame([
            ['type' => 'same', 'text' => 'Month'],
            ['type' => 'same', 'text' => 'PZC'],
            ['type' => 'added', 'text' => 'Age group'],
        ], $changes[1]->lines);
        self::assertSame([
            ['type' => 'removed', 'text' => 'Not needed'],
            ['type' => 'added', 'text' => 'Vote 2025-03'],
        ], $changes[3]->lines);
    }

    public function testInternalFieldsStayHiddenWithoutTheRight(): void
    {
        [$first, $second] = $this->versions(
            ['recipients' => 'Team A', 'ethics' => 'Not needed', 'granularity' => 'Month'],
            ['recipients' => 'Team B', 'ethics' => 'Vote 2025-03', 'granularity' => 'Quarter'],
        );

        $changes = VersionComparison::compare($first, $second, false);

        self::assertSame(['granularity'], array_map(static fn (FieldChange $change): string => $change->field, $changes));
    }

    public function testIdenticalVersionsHaveNoChanges(): void
    {
        [$first, $second] = $this->versions([], []);

        $changes = VersionComparison::compare($first, $second, true);

        self::assertSame([], $changes);
    }

    /**
     * @param list<int> $versions
     */
    #[DataProvider('pairs')]
    public function testTheReaderComparesAPairOfTheVersionsTheReaderMaySee(int $readerId, int $from, int $to, array $versions, int $expectedFrom, int $expectedTo): void
    {
        $request = $this->requestWithThreeVersions();

        $comparison = VersionComparison::forReader($request, $this->user($readerId), $from, $to, true);

        self::assertSame($versions, array_map(static fn (DataRequestVersion $version): int => $version->getNumber(), $comparison['versions']));
        self::assertSame($expectedFrom, $comparison['from']?->getNumber());
        self::assertSame($expectedTo, $comparison['to']?->getNumber());
    }

    public function testTheReaderSeesTheChangesBetweenThePair(): void
    {
        $request = $this->requestWithThreeVersions();

        $comparison = VersionComparison::forReader($request, $this->user(1), 1, 2, true);

        self::assertSame(['variables'], array_map(static fn (FieldChange $change): string => $change->field, $comparison['changes'] ?? []));
    }

    public function testASingleVersionHasNothingToCompare(): void
    {
        $request = new DataRequest($this->user(1), $this->content([]), new \DateTimeImmutable('2026-12-01 09:00'));

        $comparison = VersionComparison::forReader($request, $this->user(1), 0, 0, true);

        self::assertNull($comparison['from']);
        self::assertSame(1, $comparison['to']?->getNumber());
        self::assertNull($comparison['changes']);
    }

    public function testTheSameVersionOnBothSidesHasNoChanges(): void
    {
        $request = $this->requestWithThreeVersions();

        $comparison = VersionComparison::forReader($request, $this->user(1), 2, 2, true);

        self::assertNull($comparison['changes']);
    }

    /**
     * A request of user 1 with the submitted versions 1 and 2 and the open version 3; only "variables" differs.
     */
    private function requestWithThreeVersions(): DataRequest
    {
        $request = new DataRequest($this->user(1), $this->content(['variables' => 'Month']), new \DateTimeImmutable('2026-12-01 09:00'));
        $request->recordSubmission(new \DateTimeImmutable('2026-12-01 10:00'));
        $request->addVersion($this->content(['variables' => 'Quarter']), null, new \DateTimeImmutable('2026-12-02 09:00'));
        $request->recordSubmission(new \DateTimeImmutable('2026-12-02 10:00'));
        $request->addVersion($this->content(['variables' => 'Year']), null, new \DateTimeImmutable('2026-12-03 09:00'));

        return $request;
    }

    private function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }

    /**
     * @param array<string, string|bool> $first
     * @param array<string, string|bool> $second
     *
     * @return array{DataRequestVersion, DataRequestVersion}
     */
    private function versions(array $first, array $second): array
    {
        $request = new DataRequest(new User(), $this->content($first), new \DateTimeImmutable('2026-12-01 09:00'));
        $request->recordSubmission(new \DateTimeImmutable('2026-12-01 10:00'));
        $request->addVersion($this->content($second), null, new \DateTimeImmutable('2026-12-02 09:00'));
        [$one, $two] = $request->getVersions();

        return [$one, $two];
    }

    /**
     * @param array<string, string|bool> $values
     */
    private function content(array $values): DataRequestContent
    {
        $text = static fn (string $field, string $default): string => \is_string($values[$field] ?? null) ? $values[$field] : $default;

        return new DataRequestContent(
            title: 'Title',
            summary: 'Summary',
            institution: 'University',
            enrichmentPlanned: false,
            purpose: 'Purpose',
            periodFrom: new \DateTimeImmutable('2024-01-01'),
            periodTo: new \DateTimeImmutable($text('periodTo', '2024-12-31')),
            population: 'All allocations',
            variables: $text('variables', 'Month'),
            granularity: $text('granularity', 'Month'),
            recipients: $text('recipients', 'Team'),
            enrichmentDetails: null,
            singleCases: true === ($values['singleCases'] ?? false),
            description: 'Description',
            dataNeeds: 'Data needs',
            responsiblePersons: 'Dr. A',
            conflictsOfInterest: 'none',
            ethics: $text('ethics', 'Not needed'),
        );
    }
}
