<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Integration\Infrastructure\Retention;

use App\Feedback\Application\Contract\FeedbackQuarantinePurgeInterface;
use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Retention 30 days (default), now = 2026-12-01 12:00:00, so the cutoff is 2026-11-01 12:00:00.
 */
final class FeedbackQuarantinePurgeTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-12-01 12:00:00');
    }

    public function testCountsOnlyQuarantinedEntriesOlderThanTheRetention(): void
    {
        $this->retentionFixture();

        $expired = $this->purge()->countExpired();

        self::assertSame(2, $expired);
    }

    public function testDeletesOnlyQuarantinedEntriesOlderThanTheRetention(): void
    {
        $ids = $this->retentionFixture();

        $deleted = $this->purge()->purge();

        self::assertSame(2, $deleted);
        self::assertSame(
            [$ids['exactly 30 days'], $ids['29 days'], $ids['old normal'], $ids['released']],
            array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM feedback ORDER BY id')),
        );
    }

    public function testCommandOnlyCountsWithoutApply(): void
    {
        $this->feedback('old spam', '2026-10-01 12:00:00');

        $tester = $this->command([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('past their retention: 1 (dry run, nothing deleted)', $tester->getDisplay());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM feedback'));
    }

    public function testCommandDeletesWithApply(): void
    {
        $this->feedback('old spam', '2026-10-01 12:00:00');

        $tester = $this->command(['--apply' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Deleted 1 quarantined entry.', $tester->getDisplay());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM feedback'));
    }

    /** @return array<string, int> */
    private function retentionFixture(): array
    {
        return [
            '31 days' => $this->feedback('31 days in quarantine', '2026-10-31 12:00:00'),
            '30 days and a second' => $this->feedback('30 days and a second', '2026-11-01 11:59:59'),
            'exactly 30 days' => $this->feedback('exactly 30 days', '2026-11-01 12:00:00'),
            '29 days' => $this->feedback('29 days in quarantine', '2026-11-02 12:00:00'),
            'old normal' => $this->feedback('old normal feedback', null, createdAt: '2026-06-01 12:00:00'),
            'released' => $this->feedback('released after quarantine', '2026-10-01 12:00:00', release: true),
        ];
    }

    private function purge(): FeedbackQuarantinePurgeInterface
    {
        return self::getContainer()->get(FeedbackQuarantinePurgeInterface::class);
    }

    /** @param array<string, bool> $input */
    private function command(array $input): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:feedback:purge-quarantine'));
        $tester->execute($input);

        return $tester;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function feedback(string $message, ?string $quarantinedAt, ?string $createdAt = null, bool $release = false): int
    {
        $feedback = new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage($message)
            ->setPageUrl('https://example.test/');
        if (null !== $quarantinedAt) {
            $feedback->quarantine(['spam_pattern'], 6, null, new \DateTimeImmutable($quarantinedAt));
        }

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($feedback);
        $entityManager->flush();
        if ($release) {
            $reviewer = UserFactory::new()->asAdmin()->create();
            $feedback->release($reviewer, new \DateTimeImmutable('2026-10-02 12:00:00'));
            $entityManager->flush();
        }

        if (null !== $createdAt) {
            $this->connection()->executeStatement('UPDATE feedback SET created_at = ? WHERE id = ?', [$createdAt, $feedback->getId()]);
        }

        return (int) $feedback->getId();
    }
}
