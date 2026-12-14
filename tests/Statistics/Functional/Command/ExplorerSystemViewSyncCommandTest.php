<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Command;

use App\Statistics\AnalysisExplorer\Application\ExplorerSystemViewDefinitions;
use App\Statistics\AnalysisExplorer\UI\Console\ExplorerSystemViewSyncCommand;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * `app:statistics:explorer-views:sync` counts the system views in a preview and saves them only with --apply (#953).
 */
#[ResetDatabase]
final class ExplorerSystemViewSyncCommandTest extends KernelTestCase
{
    use Factories;

    public function testWithoutApplyTheViewsAreCountedButNotSaved(): void
    {
        $tester = $this->tester();

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $display = $this->flat($tester);
        self::assertStringContainsString(sprintf('Created %d', \count(ExplorerSystemViewDefinitions::all())), $display);
        self::assertStringContainsString('Dry run: the counts show what would be created or updated. Nothing was saved.', $display);
        self::assertSame(0, $this->systemViews());
    }

    public function testWithApplyTheViewsAreSavedAndASecondRunSkipsThem(): void
    {
        $count = \count(ExplorerSystemViewDefinitions::all());
        $tester = $this->tester();

        $tester->execute(['--apply' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Explorer system views synced.', $this->flat($tester));
        self::assertSame($count, $this->systemViews());

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString(sprintf('Skipped %d', $count), $this->flat($tester));
        self::assertStringContainsString('Dry run: nothing to do', $this->flat($tester));
    }

    public function testWithoutApplyAnOutdatedViewIsCountedAsUpdateButKeptAsItIs(): void
    {
        $count = \count(ExplorerSystemViewDefinitions::all());
        $tester = $this->tester();
        $tester->execute(['--apply' => true]);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE saved_explorer_view SET category = 'outdated' WHERE id = (SELECT MIN(id) FROM saved_explorer_view WHERE is_system = true)");
        // A later console run starts with an empty identity map.
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $display = $this->flat($tester);
        self::assertStringContainsString('Updated 1', $display);
        self::assertStringContainsString(sprintf('Skipped %d', $count - 1), $display);
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM saved_explorer_view WHERE category = 'outdated'"));
    }

    private function tester(): CommandTester
    {
        self::bootKernel();
        UserFactory::createOne(['username' => 'admin', 'roles' => ['ROLE_USER', 'ROLE_ADMIN']]);

        return new CommandTester(self::getContainer()->get(ExplorerSystemViewSyncCommand::class));
    }

    private function systemViews(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM saved_explorer_view WHERE is_system = true');
    }

    /** Collapses table cells, line breaks and the ` ! ` that continues a wrapped note. */
    private function flat(CommandTester $tester): string
    {
        return (string) preg_replace('/[\s|]+(?:!\s+)?/', ' ', $tester->getDisplay());
    }
}
