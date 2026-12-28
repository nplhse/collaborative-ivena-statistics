<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Entity;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestQueryVersion;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\Exception\DataRequestException;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Export queries and their versions on a data extract request (ADR 045); a request holds several queries, each one file.
 */
final class DataRequestQueryTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'taken name' => ['taken', 'Description', 'SELECT 1', 'Another query of this request has that name.'];
        yield 'uppercase name' => ['ByMonth', 'Description', 'SELECT 1', 'A query name is a lowercase identifier, for example "allocations_by_month".'];
        yield 'name with a trailing newline' => ["by_month\n", 'Description', 'SELECT 1', 'A query name is a lowercase identifier, for example "allocations_by_month".'];
        yield 'empty description' => ['a', '  ', 'SELECT 1', 'A query needs a description in plain language.'];
        yield 'empty SQL' => ['b', 'Description', '  ', 'A query needs between 1 and 20000 characters of SQL.'];
        yield 'too long SQL' => ['c', 'Description', str_repeat('x', DataRequestQueryVersion::MAX_SQL_LENGTH + 1), 'A query needs between 1 and 20000 characters of SQL.'];
    }

    public function testARequestKeepsItsQueriesInTheOrderTheyWereAdded(): void
    {
        $request = $this->request();

        $byMonth = $request->addQuery('by_month', 'Allocations per month.', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-12-01 09:00'));
        $cases = $request->addQuery('cases', 'Single cases.', QueryKind::SingleCases, 'SELECT 2', null, new \DateTimeImmutable('2026-12-01 09:00'));

        self::assertSame([$byMonth, $cases], $request->getQueries());
    }

    public function testAQueryIsFoundByItsName(): void
    {
        $request = $this->request();
        $request->addQuery('by_month', 'Allocations per month.', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-12-01 09:00'));
        $cases = $request->addQuery('cases', 'Single cases.', QueryKind::SingleCases, 'SELECT 2', null, new \DateTimeImmutable('2026-12-01 09:00'));

        $found = $request->findQuery('cases');

        self::assertSame($cases, $found);
    }

    public function testAnUnknownNameFindsNoQuery(): void
    {
        $request = $this->request();
        $request->addQuery('by_month', 'Allocations per month.', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-12-01 09:00'));

        $found = $request->findQuery('missing');

        self::assertNull($found);
    }

    public function testANewQueryKeepsItsNameKindAndTrimmedDescription(): void
    {
        $request = $this->request();

        $query = $request->addQuery('cases', '  Single cases.  ', QueryKind::SingleCases, 'SELECT 1', null, new \DateTimeImmutable('2026-12-01 09:00'));

        self::assertSame($request, $query->getRequest());
        self::assertSame('cases', $query->getName());
        self::assertSame('Single cases.', $query->getDescription());
        self::assertSame(QueryKind::SingleCases, $query->getKind());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 09:00'), $query->getCreatedAt());
    }

    public function testTheFirstVersionHoldsTheTrimmedSqlAndItsChecksum(): void
    {
        $author = new User();

        $query = $this->request()->addQuery('by_month', 'Allocations per month.', QueryKind::Aggregated, ' SELECT 1 ', $author, new \DateTimeImmutable('2026-12-01 09:00'));

        $version = $query->getCurrentVersion();
        self::assertSame($query, $version->getQuery());
        self::assertSame(1, $version->getNumber());
        self::assertSame('SELECT 1', $version->getSql());
        self::assertSame(hash('sha256', 'SELECT 1'), $version->getChecksum());
        self::assertSame($author, $version->getCreatedBy());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 09:00'), $version->getCreatedAt());
    }

    public function testARevisionAddsTheNextVersion(): void
    {
        $query = $this->request()->addQuery('by_month', 'Allocations per month.', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-12-01 09:00'));

        $query->revise('SELECT 3', null, new \DateTimeImmutable('2026-12-02 09:00'));

        self::assertSame([1, 2], array_map(static fn (DataRequestQueryVersion $version): int => $version->getNumber(), $query->getVersions()));
        self::assertSame('SELECT 3', $query->getCurrentVersion()->getSql());
    }

    public function testAnUncheckedVersionDoesNotPass(): void
    {
        $version = $this->version();

        $passes = $version->passesCheck();

        self::assertFalse($passes);
        self::assertNull($version->getCheckedAt());
        self::assertNull($version->getDryRun());
    }

    public function testACheckWithViolationsDoesNotPass(): void
    {
        $version = $this->version();
        $violation = ['code' => 'table', 'parameters' => ['table' => 'user']];

        $version->recordCheck([$violation], new \DateTimeImmutable('2026-12-01 10:00'));

        self::assertFalse($version->passesCheck());
        self::assertSame([$violation], $version->getViolations());
    }

    public function testALaterCheckWithoutViolationsPasses(): void
    {
        $version = $this->version();
        $version->recordCheck([['code' => 'table', 'parameters' => ['table' => 'user']]], new \DateTimeImmutable('2026-12-01 10:00'));

        $version->recordCheck([], new \DateTimeImmutable('2026-12-01 11:00'));

        self::assertTrue($version->passesCheck());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 11:00'), $version->getCheckedAt());
    }

    public function testTheVersionKeepsTheSummaryOfItsDryRun(): void
    {
        $version = $this->version();

        $version->recordDryRun(['rows' => 3]);

        self::assertSame(['rows' => 3], $version->getDryRun());
    }

    #[DataProvider('invalidQueries')]
    public function testAnInvalidQueryIsRefused(string $name, string $description, string $sql, string $message): void
    {
        $request = $this->request();
        $request->addQuery('taken', 'Description', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-12-01'));

        $this->expectException(DataRequestException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $request->addQuery($name, $description, QueryKind::Aggregated, $sql, null, new \DateTimeImmutable('2026-12-01'));
    }

    private function version(): DataRequestQueryVersion
    {
        return $this->request()->addQuery('q', 'Description', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-12-01'))->getCurrentVersion();
    }

    private function request(): DataRequest
    {
        return new DataRequest(new User(), new DataRequestContent(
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
        ), new \DateTimeImmutable('2026-11-30 09:00'));
    }
}
