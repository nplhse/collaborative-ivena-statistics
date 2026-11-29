<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Command;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Application\PublicId\PublicIdBackfillExitCode;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Wiring only: the command is found by its name and runs with the container's service. Exit codes, dry run,
 * runtime limit and signals: `Integration\UI\Console\Command\BackfillPublicIdsCommandTest`.
 */
#[ResetDatabase]
final class BackfillPublicIdsCommandTest extends KernelTestCase
{
    use Factories;

    public function testTheCommandBackfillsTheMissingPublicIds(): void
    {
        $kernel = self::bootKernel();
        DispatchAreaFactory::createOne(['state' => StateFactory::createOne()]);
        HospitalFactory::createOne();
        ImportFactory::createOne();
        MciCaseFactory::createOne();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE mci_case SET public_id = NULL');
        $tester = new CommandTester(new Application($kernel)->find('app:explore:backfill-public-ids'));

        $exitCode = $tester->execute(['--table' => ['mci_case']]);

        self::assertSame(PublicIdBackfillExitCode::SUCCESS, $exitCode);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM mci_case WHERE public_id IS NULL'));
    }
}
