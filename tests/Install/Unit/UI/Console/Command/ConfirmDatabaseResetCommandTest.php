<?php

declare(strict_types=1);

namespace App\Tests\Install\Unit\UI\Console\Command;

use App\Install\Infrastructure\Query\ExistingInstallationQuery;
use App\Install\UI\Console\Command\ConfirmDatabaseResetCommand;
use App\Install\UI\Console\DatabaseResetApproval;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ConfirmDatabaseResetCommandTest extends TestCase
{
    public function testNeverRunsInProductionEvenWithAnApproval(): void
    {
        $tester = $this->tester('prod', installed: true);

        self::assertSame(Command::FAILURE, $tester->execute(['--replace-data' => true]));
        self::assertStringContainsString('only runs with APP_ENV=dev or demo, not with APP_ENV=prod', $this->display($tester));
    }

    public function testDoesNotAskForAnEmptyDatabase(): void
    {
        $tester = $this->tester('dev', installed: false);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame('', $this->display($tester));
    }

    public function testDoesNotAskWhenTheDatabaseDoesNotExistYet(): void
    {
        $tester = $this->tester('dev', installed: null);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame('', $this->display($tester));
    }

    /** @return iterable<string, array{string, int}> */
    public static function answers(): iterable
    {
        yield 'yes' => ['yes', Command::SUCCESS];
        yield 'no' => ['no', Command::FAILURE];
        yield 'default' => ['', Command::FAILURE];
    }

    #[DataProvider('answers')]
    public function testAsksBeforeAnInstallationIsDeleted(string $answer, int $status): void
    {
        $tester = $this->tester('dev', installed: true);
        $tester->setInputs([$answer]);

        self::assertSame($status, $tester->execute([]));
        self::assertStringContainsString('The database "app" (APP_ENV=dev) already holds an installation', $this->display($tester));
    }

    public function testARunWithoutATerminalIsNoApproval(): void
    {
        $tester = $this->tester('dev', installed: true);

        self::assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
        self::assertSame(Command::SUCCESS, $tester->execute(['--replace-data' => true], ['interactive' => false]));
    }

    public function testRealImportsAreProtectedEvenWithAnApproval(): void
    {
        $tester = $this->tester('dev', installed: true, realImports: true);

        self::assertSame(Command::FAILURE, $tester->execute(['--replace-data' => true]));
        self::assertStringContainsString('holds imports that are not synthetic', $this->display($tester));
    }

    public function testInTheDemoAnApprovalIsSufficientForUploadedFiles(): void
    {
        $tester = $this->tester('demo', installed: true, realImports: true);

        self::assertSame(Command::SUCCESS, $tester->execute(['--replace-data' => true]));
        self::assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
    }

    /** The output with SymfonyStyle's line wrapping undone. */
    private function display(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /**
     * @param bool|null $installed null: the database does not exist
     */
    private function tester(string $environment, ?bool $installed, bool $realImports = false): CommandTester
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabase')->willReturn('app');
        $connection->method('fetchOne')->willReturn($realImports);
        if (null === $installed) {
            $connection->method('createSchemaManager')->willThrowException(new ConnectionException(DriverException::new(new \PDOException('database "app" does not exist')), null));
        } else {
            $schemaManager = $this->createStub(AbstractSchemaManager::class);
            $schemaManager->method('tablesExist')->willReturn($installed);
            $connection->method('createSchemaManager')->willReturn($schemaManager);
        }

        return new CommandTester(new ConfirmDatabaseResetCommand(new DatabaseResetApproval(new ExistingInstallationQuery($connection, $environment), $connection, $environment)));
    }
}
