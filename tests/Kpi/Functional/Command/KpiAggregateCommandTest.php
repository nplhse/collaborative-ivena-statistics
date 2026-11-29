<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Functional\Command;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Kpi\UI\Console\Command\KpiAggregateCommand;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Options, exit codes and output of the command. What the aggregation writes is tested in KpiAggregationServiceTest.
 * Today is 19.11.2026 (Berlin).
 */
final class KpiAggregateCommandTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private CommandTester $tester;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-19 10:00:00');
        $this->tester = new CommandTester(self::getContainer()->get(KpiAggregateCommand::class));
    }

    public function testAggregatesTheGivenDate(): void
    {
        $user = UserFactory::createOne(['username' => 'kpi-aggregate']);
        ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['owner' => $user]),
            'createdBy' => $user,
            'createdAt' => new \DateTimeImmutable('2026-05-10 14:00:00', new \DateTimeZone('Europe/Berlin')),
            'status' => ImportStatus::COMPLETED,
        ]);

        $this->tester->execute(['--date' => '2026-05-10']);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString('KPI aggregation finished: 2 row(s) written, 1 of 1 day(s) with data (2026-05-10).', $this->display());
        self::assertStringNotContainsString('No rows written', $this->display());
    }

    public function testAggregatesTheLastDaysUpToYesterdayAndNotesWhenNoRowsWereWritten(): void
    {
        $this->tester->execute(['--days' => '2']);

        $this->tester->assertCommandIsSuccessful();
        self::assertStringContainsString(
            'KPI aggregation finished: 0 row(s) written, 0 of 2 day(s) with data (2026-11-17 … 2026-11-18). No rows written — only final imports count; Pending/Running are excluded.',
            $this->display(),
        );
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('provideInvalidOptions')]
    public function testRejectsInvalidOptions(array $options, string $message): void
    {
        $exitCode = $this->tester->execute($options);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString($message, $this->display());
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: string}>
     */
    public static function provideInvalidOptions(): iterable
    {
        yield 'no date' => [['--date' => 'not-a-date'], 'Invalid --date "not-a-date". Expected format YYYY-MM-DD.'];
        yield 'zero days' => [['--days' => '0'], 'The --days option must be between 1 and 366.'];
        yield 'more than a year' => [['--days' => '367'], 'The --days option must be between 1 and 366.'];
    }

    /**
     * The output wraps at the console width; compare without line breaks.
     */
    private function display(): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->tester->getDisplay());
    }
}
