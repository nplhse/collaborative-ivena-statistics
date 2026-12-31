<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\SampleData;

use App\DataFixtures\FixtureVolumeResolver;
use App\DataFixtures\SampleData\Application\Event\SampleDataGenerated;
use App\DataFixtures\SampleData\Infrastructure\Query\SampleDataHospitalsQuery;
use App\DataFixtures\SampleData\UI\Console\LoadPluginFixturesCommand;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class LoadPluginFixturesCommandTest extends TestCase
{
    private const array NORTH = ['id' => 1, 'name' => 'North', 'first_day' => '2026-09-01', 'last_day' => '2026-10-15'];
    private const array SOUTH = ['id' => 2, 'name' => 'South', 'first_day' => '2026-10-01', 'last_day' => '2026-10-31'];

    /** @var list<string> */
    private array $ran = [];

    public function testUpdatesTheStatisticsOnceAfterAllPlugins(): void
    {
        $events = new EventDispatcher();
        $events->addListener(SampleDataGenerated::class, function (SampleDataGenerated $event): void {
            self::assertSame([1, 2], $event->hospitalIds);
            self::assertSame('2026-09-01 – 2026-10-31', $event->firstDay->format('Y-m-d').' – '.$event->lastDay->format('Y-m-d'));
            self::assertSame(['small', 740], [$event->profile, $event->seed]);
            $event->output->writeln('Report of a plugin');
            $this->ran[] = 'first plugin';
        });
        $events->addListener(SampleDataGenerated::class, function (): void {
            $this->ran[] = 'second plugin';
        });
        $tester = $this->tester($events, [self::NORTH, self::SOUTH]);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(['first plugin', 'second plugin', 'app:statistics:rebuild-closure-volume-projection', 'app:statistics:refresh-mviews'], $this->ran);
        self::assertStringContainsString('Report of a plugin', $tester->getDisplay());
    }

    public function testAHospitalWithRealImportsIsLeftOutAndNamed(): void
    {
        $events = new EventDispatcher();
        $events->addListener(SampleDataGenerated::class, static function (SampleDataGenerated $event): void {
            self::assertSame([2], $event->hospitalIds);
            self::assertSame('2026-10-01', $event->firstDay->format('Y-m-d'));
        });
        $tester = $this->tester($events, [self::NORTH, self::SOUTH], real: [1]);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('real imports exist in the period: North.', $tester->getDisplay());
    }

    public function testNothingRunsWithoutSampleData(): void
    {
        $events = new EventDispatcher();
        $events->addListener(SampleDataGenerated::class, function (): void {
            $this->ran[] = 'plugin';
        });

        self::assertSame(Command::FAILURE, $this->tester($events, [])->execute([]));
        self::assertSame(Command::FAILURE, $this->tester($events, [self::NORTH], real: [1])->execute([]));
        self::assertSame([], $this->ran);
    }

    public function testAnErrorOfAPluginStopsTheCommand(): void
    {
        $events = new EventDispatcher();
        $events->addListener(SampleDataGenerated::class, static fn (): never => throw new \RuntimeException('Package "example/generator" is missing.'));
        $tester = $this->tester($events, [self::NORTH]);

        try {
            $tester->execute([]);
            self::fail('The error of the plugin must reach the console.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Package "example/generator" is missing.', $exception->getMessage());
        }
        self::assertSame([], $this->ran);
        self::assertStringNotContainsString('up to date', $tester->getDisplay());
    }

    public function testFailedStatisticsAreNoSuccess(): void
    {
        $tester = $this->tester(new EventDispatcher(), [self::NORTH], failing: 'app:statistics:rebuild-closure-volume-projection');

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame(['app:statistics:rebuild-closure-volume-projection'], $this->ran);
        self::assertStringContainsString('statistics are not up to date', $tester->getDisplay());
    }

    /**
     * @param list<array{id: int, name: string, first_day: string, last_day: string}> $hospitals
     * @param list<int>                                                               $real      hospitals with real imports
     */
    private function tester(EventDispatcher $events, array $hospitals, array $real = [], ?string $failing = null): CommandTester
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($hospitals);
        $connection->method('fetchFirstColumn')->willReturn($real);
        $volume = new FixtureVolumeResolver('small', ['small' => ['Small' => 1]], 1.0, [
            'months' => 1,
            'allocations_per_day' => ['Small' => 1],
            'mci_cases_per_hospital_and_year' => 0,
            'seed' => 740,
            'rebuild_projection' => true,
        ]);

        $application = new Application();
        $application->setAutoExit(false);
        foreach (['app:statistics:rebuild-closure-volume-projection', 'app:statistics:refresh-mviews'] as $name) {
            $command = new Command($name);
            $command->addOption('apply', null, InputOption::VALUE_NONE);
            $command->setCode(function () use ($name, $failing): int {
                $this->ran[] = $name;

                return $name === $failing ? Command::FAILURE : Command::SUCCESS;
            });
            $application->addCommand($command);
        }
        $application->addCommand(new LoadPluginFixturesCommand(new SampleDataHospitalsQuery($connection), $volume, $events));

        return new CommandTester($application->find('app:fixtures:load-plugins'));
    }
}
