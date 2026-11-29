<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Command;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The command's two modes over the real query. Which values the backfill derives:
 * `Integration\Audit\AuditDerivedColumnsBackfillQueryTest`.
 */
#[ResetDatabase]
final class BackfillAuditDerivedColumnsCommandTest extends KernelTestCase
{
    public function testThePreviewWritesNothing(): void
    {
        $tester = $this->commandWithALegacyRow();

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Preview', $tester->getDisplay());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE intent IS NOT NULL OR outcome IS NOT NULL'));
    }

    public function testApplyFillsTheDerivedColumns(): void
    {
        $tester = $this->commandWithALegacyRow();

        $exitCode = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Backfill finished', $tester->getDisplay());
        self::assertSame(
            [['intent' => 'import.run.failed', 'outcome' => 'failed']],
            $this->connection()->fetchAllAssociative('SELECT intent, outcome FROM audit_log'),
        );
    }

    private function commandWithALegacyRow(): CommandTester
    {
        $kernel = self::bootKernel();
        $this->connection()->executeStatement(
            "INSERT INTO audit_log (occurred_at, request_id, origin, action, entity_class, entity_id, changes, metadata)
             VALUES ('2026-06-01 10:00:00', 'r1', 'messenger', 'update', 'App\\Example', '1', '{}', '{\"intent\":\"import.run.failed\"}')",
        );

        return new CommandTester(new Application($kernel)->find('app:audit:backfill-derived'));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
