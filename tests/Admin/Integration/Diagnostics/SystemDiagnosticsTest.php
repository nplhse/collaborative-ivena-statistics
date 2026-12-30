<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Diagnostics;

use App\Admin\Application\Diagnostics\DiagnosticItem;
use App\Admin\Application\Diagnostics\DiagnosticStatus;
use App\Admin\Application\Diagnostics\SecurityDiagnostics;
use App\Admin\Application\Diagnostics\SystemDiagnostics;
use App\Admin\Infrastructure\Diagnostics\DoctrineSchemaStatus;
use App\Admin\Infrastructure\Query\DatabaseDiagnosticsQuery;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The lines that depend on the deployed release and on an unreachable database. The other lines are covered by
 * SystemDiagnosticsControllerTest and DiagnosticRulesTest.
 */
final class SystemDiagnosticsTest extends KernelTestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/diagnostics-'.bin2hex(random_bytes(4));
        mkdir($this->projectDir);
        file_put_contents($this->projectDir.'/composer.json', json_encode([
            'require' => ['php' => '>=8.5.13', 'ext-intl' => '*', 'ext-not-installed' => '*'],
            'suggest' => ['ext-also-not-installed' => 'optional'],
        ], \JSON_THROW_ON_ERROR));
        file_put_contents($this->projectDir.'/REVISION', "0123456789abcdef0123456789abcdef01234567\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->projectDir.'/composer.json');
        @unlink($this->projectDir.'/REVISION');
        @rmdir($this->projectDir);
        parent::tearDown();
    }

    public function testUnreachableDatabaseIsAnErrorAndTheReleaseCommitIsShown(): void
    {
        // Port 1 on this machine: nothing listens, so the connection fails.
        $unreachable = new DatabaseDiagnosticsQuery(DriverManager::getConnection([
            'driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'nobody', 'password' => 'x', 'dbname' => 'none',
        ]));
        $diagnostics = new SystemDiagnostics(
            databaseQuery: $unreachable,
            schemaStatus: self::getContainer()->get(DoctrineSchemaStatus::class),
            security: self::getContainer()->get(SecurityDiagnostics::class),
            clock: new MockClock(),
            projectDir: $this->projectDir,
            coreDir: $this->projectDir,
            environment: 'prod',
            debug: false,
            appVersion: 'v9.9.9',
            importsMaxSize: '15M',
            mailerDsn: 'null://null',
            sentryDsn: '',
            openRouteServiceKey: '',
            directories: [],
        );

        $sections = [];
        foreach ($diagnostics->sections() as $section) {
            $sections[$section->key] = $section->items;
        }

        self::assertSame('0123456789ab', $this->valueOf($sections['versions'], 'diagnostics.label.version.commit'), 'shortened to 12 characters');
        self::assertSame(DiagnosticStatus::Error, $this->statusOf($sections['versions'], 'diagnostics.label.version.postgresql'));
        self::assertCount(1, $sections['database']);
        self::assertSame(DiagnosticStatus::Error, $sections['database'][0]->status);

        $extensions = array_map(static fn (DiagnosticItem $item): DiagnosticStatus => $item->status, $sections['extensions']);
        self::assertSame([DiagnosticStatus::Ok, DiagnosticStatus::Error, DiagnosticStatus::Warning], \array_slice($extensions, 0, 3), 'intl loaded, a missing required and a missing optional extension');
    }

    /**
     * @param list<DiagnosticItem> $items
     */
    private function valueOf(array $items, string $labelKey): string
    {
        $value = $this->item($items, $labelKey)->value;

        return $value instanceof TranslatableMessage ? $value->getMessage() : $value;
    }

    /**
     * @param list<DiagnosticItem> $items
     */
    private function statusOf(array $items, string $labelKey): DiagnosticStatus
    {
        return $this->item($items, $labelKey)->status;
    }

    /**
     * @param list<DiagnosticItem> $items
     */
    private function item(array $items, string $labelKey): DiagnosticItem
    {
        foreach ($items as $item) {
            if ($item->label instanceof TranslatableMessage && $labelKey === $item->label->getMessage()) {
                return $item;
            }
        }

        self::fail('No line '.$labelKey);
    }
}
