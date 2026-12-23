<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\UI\Console\Command;

use App\Plugin\Application\InstalledPlugin;
use App\Plugin\Application\MigrationCounts;
use App\Plugin\Application\PluginKey;
use App\Plugin\Application\PluginStatus;
use App\Plugin\Infrastructure\PluginDataTables;
use App\Plugin\Infrastructure\PluginStatusReader;
use App\Plugin\Infrastructure\RemovedPluginDataTables;
use App\Plugin\Infrastructure\Repository\RegisteredPluginRepository;
use App\Plugin\UI\Console\Command\PluginStatusCommand;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Output and exit codes of `app:plugin:status` for given states. Which states are problems is in PluginStatusTest;
 * the integration test runs the wired command.
 */
final class PluginStatusCommandTest extends TestCase
{
    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->output = new BufferedOutput();
    }

    public function testNoPluginAndNoDataWithoutPlugin(): void
    {
        $exit = $this->render(new PluginStatus('1.0.0', [], [['label' => new TranslatableMessage('Encounter schemas'), 'entries' => []]], []), strict: true);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('No plugin is installed.', $this->output->fetch());
    }

    public function testListsComponentsAndDataWithoutPlugin(): void
    {
        $status = new PluginStatus('1.0.0', [$this->plugin(new MigrationCounts(3, 0, 0), ['acme_visit'])], [
            ['label' => new TranslatableMessage('Encounter schemas'), 'entries' => ['old_visit' => new TranslatableMessage('2 imports')]],
        ], []);

        $exit = $this->render($status, strict: true);

        $display = $this->output->fetch();
        self::assertSame(Command::SUCCESS, $exit, 'data without plugin is no problem');
        self::assertMatchesRegularExpression('/Plugin key\s+acme/', $display);
        self::assertMatchesRegularExpression('/Encounter schemas\s+acme_visit/', $display);
        self::assertStringContainsString('* old_visit: 2 imports', $display);
    }

    public function testAPluginWithoutComponentsShowsADash(): void
    {
        $this->render(new PluginStatus('1.0.0', [$this->plugin(new MigrationCounts(1, 0, 0), [])], [], []), strict: false);

        self::assertMatchesRegularExpression('/Encounter schemas\s+-/', $this->output->fetch());
    }

    public function testAPackageWithoutRegisteredBundleSaysSo(): void
    {
        $plugin = new InstalledPlugin('acme/plugin', '1.2.0', '^1.0', true, new MigrationCounts(0, 0, 0), [], null);

        self::assertSame(Command::FAILURE, $this->render(new PluginStatus('1.0.0', [$plugin], [], []), strict: true));
        self::assertMatchesRegularExpression('/Plugin key\s+bundle not registered/', $this->output->fetch());
    }

    public function testObligationProblemsFailWithStrict(): void
    {
        $status = new PluginStatus('1.0.0', [$this->plugin(new MigrationCounts(1, 0, 0), [])], [], []);

        self::assertSame(Command::FAILURE, $this->render($status, strict: true, obligations: ['The route name "x" is defined in core file a and plugin B.']));
        self::assertStringContainsString('[ERROR] The route name "x" is defined in core file a and plugin B.', $this->output->fetch());
    }

    public function testProblemsAreAWarningWithoutStrictAndAFailureWithStrict(): void
    {
        $status = new PluginStatus('1.0.0', [$this->plugin(new MigrationCounts(1, 2, 0), [])], [], []);

        self::assertSame(Command::SUCCESS, $this->render($status, strict: false));
        self::assertStringContainsString('[WARNING] acme/plugin has 2 new migration(s).', $this->output->fetch());

        self::assertSame(Command::FAILURE, $this->render($status, strict: true));
        self::assertStringContainsString('[ERROR] acme/plugin has 2 new migration(s).', $this->output->fetch());
    }

    /**
     * @param list<string> $obligations
     */
    private function render(PluginStatus $status, bool $strict, array $obligations = []): int
    {
        $keys = new RegisteredPluginRepository($this->createStub(ManagerRegistry::class));
        $command = new PluginStatusCommand(
            new PluginStatusReader($this->createStub(DependencyFactory::class), [], '/unused', [], [], $keys, []),
            $keys,
            new PluginDataTables([], new RemovedPluginDataTables([], $keys, $this->createStub(Connection::class))),
            new IdentityTranslator(),
        );

        return $command->render(new SymfonyStyle(new ArrayInput([]), $this->output), $status, $strict, $obligations);
    }

    /**
     * @param list<string> $schemas
     */
    private function plugin(MigrationCounts $migrations, array $schemas): InstalledPlugin
    {
        return new InstalledPlugin('acme/plugin', '1.2.0', '^1.0', true, $migrations, [
            'encounter' => ['label' => new TranslatableMessage('Encounter schemas'), 'identifiers' => $schemas],
        ], new PluginKey('acme', 'acme/plugin', 'acme/plugin'));
    }
}
