<?php

declare(strict_types=1);

namespace App\Tests\Install\Unit\UI\Console\Command;

use App\Install\Infrastructure\Query\ExistingInstallationQuery;
use App\Install\UI\Console\Command\LoadFixturesCommand;
use App\Install\UI\Console\DatabaseResetApproval;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class LoadFixturesCommandTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    public function testRunsEveryStepInOrder(): void
    {
        $tester = $this->tester(installed: false);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame([
            'doctrine:database:create',
            'doctrine:migrations:migrate',
            'doctrine:fixtures:load',
            'app:statistics:rebuild-closure-volume-projection',
            'app:statistics:refresh-mviews',
        ], $this->ran);
    }

    public function testAFailedStepStopsTheSetupAndIsNoSuccess(): void
    {
        $tester = $this->tester(installed: false, failing: 'doctrine:fixtures:load');

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame(['doctrine:database:create', 'doctrine:migrations:migrate', 'doctrine:fixtures:load'], $this->ran);
        self::assertStringContainsString('The sample data is not complete', $tester->getDisplay());
    }

    public function testRunsNothingWithoutAnApproval(): void
    {
        $tester = $this->tester(installed: true);

        self::assertSame(Command::FAILURE, $tester->execute([], ['interactive' => false]));
        self::assertSame([], $this->ran);
    }

    public function testRunsNothingInAnotherEnvironmentThanTheExpectedOne(): void
    {
        $tester = $this->tester(installed: false);

        self::assertSame(Command::FAILURE, $tester->execute(['environment' => 'demo']));
        self::assertSame([], $this->ran);
        self::assertStringContainsString('This needs APP_ENV=demo', $tester->getDisplay());
    }

    private function tester(bool $installed, ?string $failing = null): CommandTester
    {
        $schemaManager = $this->createStub(AbstractSchemaManager::class);
        $schemaManager->method('tablesExist')->willReturn($installed);
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($schemaManager);
        $connection->method('fetchOne')->willReturn(false);

        $application = new Application();
        $application->setAutoExit(false);
        $steps = [
            'doctrine:database:create' => ['if-not-exists'],
            'doctrine:migrations:migrate' => ['allow-no-migration'],
            'doctrine:fixtures:load' => ['group'],
            'app:statistics:rebuild-closure-volume-projection' => ['apply'],
            'app:statistics:refresh-mviews' => ['apply'],
        ];
        foreach ($steps as $name => $options) {
            $step = new Command($name);
            foreach ($options as $option) {
                $step->addOption($option, null, 'group' === $option ? InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY : InputOption::VALUE_NONE);
            }
            $step->setCode(function (InputInterface $input, OutputInterface $output) use ($name, $failing): int {
                $this->ran[] = $name;

                return $name === $failing ? Command::FAILURE : Command::SUCCESS;
            });
            $application->addCommand($step);
        }
        $application->addCommand(new LoadFixturesCommand(new DatabaseResetApproval(new ExistingInstallationQuery($connection, 'dev'), $connection, 'dev'), 'dev'));

        return new CommandTester($application->find('app:fixtures:load'));
    }
}
