<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\UI\Console\Command;

use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Reconciliation\NotificationReconciliation;
use App\Notification\UI\Console\Command\ReconcileNotificationsCommand;
use App\Tests\Notification\Doubles\CountingResumer;
use App\Tests\Notification\Doubles\RecordingReconciler;
use App\Tests\Support\Notification\Type\InAppTestNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The clock stands at 2026-10-22 12:00:00; the only registered type keeps its keys for seven days. The
 * reconciler publishes 3 outcomes, 4 pending deliveries are resumed.
 */
final class ReconcileNotificationsCommandTest extends TestCase
{
    private RecordingReconciler $reconciler;

    protected function setUp(): void
    {
        $this->reconciler = new RecordingReconciler(3);
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('ranges')]
    public function testReconcilesTheRange(array $options, string $from, string $to): void
    {
        $this->tester()->execute([...$options, '--apply' => true]);

        self::assertSame([[$from, $to]], $this->reconciler->ranges);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function ranges(): iterable
    {
        yield 'default: the last 24 hours' => [[], '2026-10-21 12:00:00', '2026-10-22 12:00:00'];
        yield 'explicit range' => [['--from' => '2026-10-19 08:00', '--to' => '2026-10-20 08:00'], '2026-10-19 08:00:00', '2026-10-20 08:00:00'];
        yield 'only an end: 24 hours before it' => [['--to' => '2026-10-20 08:00'], '2026-10-19 08:00:00', '2026-10-20 08:00:00'];
        yield 'only a start: up to now' => [['--from' => '2026-10-20 08:00'], '2026-10-20 08:00:00', '2026-10-22 12:00:00'];
        yield 'relative start and end follow the clock' => [['--from' => '-1 day', '--to' => 'now'], '2026-10-21 12:00:00', '2026-10-22 12:00:00'];
        yield 'relative start: up to now' => [['--from' => '-2 days'], '2026-10-20 12:00:00', '2026-10-22 12:00:00'];
        yield 'yesterday starts at midnight of the clock date' => [['--from' => 'yesterday'], '2026-10-21 00:00:00', '2026-10-22 12:00:00'];
        yield 'relative end: 24 hours before it' => [['--to' => '-1 day'], '2026-10-20 12:00:00', '2026-10-21 12:00:00'];
    }

    public function testReportsPublishedOutcomesAndResumedDeliveries(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('3 outcome(s) published again', $this->flat($tester->getDisplay()));
        self::assertStringContainsString('4 pending delivery job(s) resumed', $this->flat($tester->getDisplay()));
    }

    public function testWithoutApplyTheRangeIsCheckedButNothingIsPublished(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--from' => '2026-10-21 08:00', '--to' => '2026-10-22 08:00']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([], $this->reconciler->ranges);
        self::assertStringContainsString('Dry run: would publish the outcomes of 2026-10-21 08:00:00 to 2026-10-22 08:00:00 again', $this->flat($tester->getDisplay()));
        self::assertStringNotContainsString('pending delivery job(s) resumed', $this->flat($tester->getDisplay()));
    }

    public function testWithoutApplyAnInvalidRangeIsStillRejected(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::INVALID, $tester->execute(['--from' => '2026-10-21 08:00', '--to' => '2026-10-20 08:00']));
        self::assertStringContainsString('must be before its end', $this->flat($tester->getDisplay()));
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('invalidRanges')]
    public function testRejectsInvalidRanges(array $options, string $message): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute([...$options, '--apply' => true]);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString($message, $this->flat($tester->getDisplay()));
        self::assertSame([], $this->reconciler->ranges);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidRanges(): iterable
    {
        yield 'unreadable start' => [['--from' => 'not a date'], 'Could not read --from or --to as a date.'];
        yield 'unreadable end' => [['--to' => 'not a date'], 'Could not read --from or --to as a date.'];
        yield 'beyond the deduplication period' => [['--from' => '2026-10-15 11:59:59', '--to' => '2026-10-16 12:00:00'], 'may not start before 2026-10-15 12:00:00'];
        yield 'end before start' => [['--from' => '2026-10-21 08:00', '--to' => '2026-10-20 08:00'], 'must be before its end'];
    }

    private function tester(): CommandTester
    {
        $clock = new MockClock('2026-10-22 12:00:00');
        $reconciliation = new NotificationReconciliation([$this->reconciler], new NotificationRegistry(['test.in_app' => InAppTestNotification::class]), $clock, new CountingResumer(4));
        $command = new Application()->addCommand(new ReconcileNotificationsCommand($reconciliation, $clock));
        self::assertInstanceOf(Command::class, $command);

        return new CommandTester($command);
    }

    /** Collapses line breaks, including the ` ! ` that continues a wrapped note. */
    private function flat(string $display): string
    {
        return (string) preg_replace('/\s+(?:!\s+)?/', ' ', $display);
    }
}
