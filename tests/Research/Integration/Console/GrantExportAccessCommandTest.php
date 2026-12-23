<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Console;

use App\Research\Infrastructure\Export\ExportConnection;
use App\Research\Infrastructure\Export\ExportGrants;
use App\Research\UI\Console\Command\GrantExportAccessCommand;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command takes the role from RESEARCH_DATABASE_URL (#1636). A role created inside the test transaction stands in
 * for the hosting's read-only user; the rollback removes it with its privileges.
 */
#[CoversClass(GrantExportAccessCommand::class)]
#[CoversClass(ExportConnection::class)]
final class GrantExportAccessCommandTest extends DatabaseKernelTestCase
{
    public function testWithoutAnExportConnectionNothingIsGranted(): void
    {
        $tester = $this->tester('');

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('RESEARCH_DATABASE_URL is not set', $tester->getDisplay());
    }

    public function testTheApplicationUserIsRefused(): void
    {
        $tester = new CommandTester(self::getContainer()->get(GrantExportAccessCommand::class));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('is the application user', $tester->getDisplay());
    }

    public function testWithoutApplyItOnlyShowsTheStatements(): void
    {
        $role = $this->role();
        $tester = $this->tester(\sprintf('postgresql://%s:secret@127.0.0.1:5432/app', $role));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('GRANT SELECT', $tester->getDisplay());
        self::assertFalse($this->mayRead($role, 'allocation', 'urgency'), 'nothing granted');
    }

    public function testItGrantsTheReleasedColumnsToTheRoleOfTheUrl(): void
    {
        $role = $this->role();
        $tester = $this->tester(\sprintf('postgresql://%s:secret@127.0.0.1:5432/app', $role));

        $exitCode = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertTrue($this->mayRead($role, 'allocation', 'urgency'));
        self::assertFalse($this->mayRead($role, 'allocation', 'notes'));
    }

    private function tester(string $url): CommandTester
    {
        $exportConnection = new ExportConnection(self::getContainer()->get(ManagerRegistry::class), $url);

        return new CommandTester(new GrantExportAccessCommand($exportConnection, self::getContainer()->get(ExportGrants::class)));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function role(): string
    {
        $role = 'research_ro_'.bin2hex(random_bytes(4));
        $this->connection()->executeStatement(\sprintf('CREATE ROLE %s NOLOGIN', $role));

        return $role;
    }

    private function mayRead(string $role, string $table, string $column): bool
    {
        return \in_array($this->connection()->fetchOne('SELECT has_column_privilege(?, ?, ?, ?)', [$role, $table, $column, 'SELECT']), [true, 't', 1, '1'], true);
    }
}
