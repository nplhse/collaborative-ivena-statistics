<?php

declare(strict_types=1);

namespace App\Tests\Install\Unit\UI\Console\Command;

use App\Install\UI\Console\Command\ConfirmSampleDataCommand;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ConfirmSampleDataCommandTest extends TestCase
{
    public function testStopsInAnotherEnvironmentWithoutAQuestion(): void
    {
        $tester = $this->tester('prod', installed: true);

        self::assertSame(Command::FAILURE, $tester->execute(['environment' => 'demo']));
        self::assertStringContainsString('This needs APP_ENV=demo, but the application runs with APP_ENV=prod', $this->display($tester));
        self::assertStringNotContainsString('Replace the data?', $this->display($tester));
    }

    public function testDoesNotAskForAnEmptyDatabase(): void
    {
        $tester = $this->tester('dev', installed: false);

        self::assertSame(Command::SUCCESS, $tester->execute(['environment' => 'dev']));
        self::assertSame('', $this->display($tester));
    }

    public function testDoesNotAskWhenTheDatabaseDoesNotExistYet(): void
    {
        $tester = $this->tester('dev', installed: null);

        self::assertSame(Command::SUCCESS, $tester->execute(['environment' => 'dev']));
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
    public function testAsksBeforeAnInstallationIsReplaced(string $answer, int $status): void
    {
        $tester = $this->tester('dev', installed: true);
        $tester->setInputs([$answer]);

        self::assertSame($status, $tester->execute(['environment' => 'dev']));
        self::assertStringContainsString('The database "app" (APP_ENV=dev) already holds an installation', $this->display($tester));
    }

    public function testKeepsAnInstallationWhenNobodyCanAnswer(): void
    {
        $tester = $this->tester('dev', installed: true);

        self::assertSame(Command::FAILURE, $tester->execute(['environment' => 'dev'], ['interactive' => false]));
    }

    /** The output with SymfonyStyle's line wrapping undone. */
    private function display(CommandTester $tester): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /**
     * @param bool|null $installed null: the database does not exist
     */
    private function tester(string $kernelEnvironment, ?bool $installed): CommandTester
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabase')->willReturn('app');
        if (null === $installed) {
            $connection->method('createSchemaManager')->willThrowException(new ConnectionException(DriverException::new(new \PDOException('database "app" does not exist')), null));
        } else {
            $schemaManager = $this->createStub(AbstractSchemaManager::class);
            $schemaManager->method('tablesExist')->willReturn($installed);
            $connection->method('createSchemaManager')->willReturn($schemaManager);
        }

        return new CommandTester(new ConfirmSampleDataCommand($connection, $kernelEnvironment));
    }
}
