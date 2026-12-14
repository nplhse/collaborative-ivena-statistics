<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Integration\UI\Console\Command;

use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Output and exit codes of the command; what the summary reports is covered by FeedbackQuarantineSummaryTest.
 */
final class SendFeedbackQuarantineSummaryCommandTest extends DatabaseKernelTestCase
{
    public function testWithoutApplyItOnlyCounts(): void
    {
        $this->quarantinedFeedback();

        $tester = $this->command([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Entries waiting for the summary: 1', $tester->getDisplay());
        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne('SELECT quarantine_reported_at FROM feedback'));
    }

    public function testSendReportsAndMarksTheEntries(): void
    {
        $this->quarantinedFeedback();

        $tester = $this->command(['--apply' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Summary sent for 1 quarantined entry.', $tester->getDisplay());
        self::assertNotNull(self::getContainer()->get(Connection::class)->fetchOne('SELECT quarantine_reported_at FROM feedback'));
    }

    public function testWithoutNewEntriesNoSummaryIsSent(): void
    {
        $tester = $this->command(['--apply' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Nothing new in quarantine; no summary sent.', $tester->getDisplay());
    }

    private function quarantinedFeedback(): void
    {
        $feedback = new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage('Spam')
            ->setPageUrl('https://example.test/')
            ->quarantine(['spam_pattern'], 6, null, new \DateTimeImmutable('2026-11-10 08:00:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($feedback);
        $entityManager->flush();
    }

    /** @param array<string, bool> $input */
    private function command(array $input): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:feedback:quarantine-summary'));
        $tester->execute($input);

        return $tester;
    }
}
