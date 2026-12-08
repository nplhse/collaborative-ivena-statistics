<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Console\Command;

use App\Statistics\Infrastructure\MaterializedView\MaterializedViewRefresher;
use App\Statistics\UI\Console\Command\RefreshMaterializedViewsCommand;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The overview group holds the three statistics materialized views, so both modes refresh the same three views; in
 * the test environment without CONCURRENTLY.
 */
final class RefreshMaterializedViewsCommandTest extends TestCase
{
    /** @var list<string> */
    private array $statements = [];

    public function testRefreshesAllViewsAndSucceeds(): void
    {
        [$exitCode, $output] = $this->execute(overview: false);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([
            'REFRESH MATERIALIZED VIEW mv_projection_state_hospital_count',
            'REFRESH MATERIALIZED VIEW mv_projection_dispatch_area_hospital_count',
            'REFRESH MATERIALIZED VIEW mv_projection_hospital_dimensions',
        ], $this->statements);
        self::assertStringContainsString('Refreshing all statistics materialized views', $output);
        self::assertStringContainsString('Refreshed mv_projection_hospital_dimensions', $output);
    }

    public function testTheOverviewOptionNamesTheGroup(): void
    {
        [$exitCode, $output] = $this->execute(overview: true);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertCount(3, $this->statements);
        self::assertStringContainsString('Refreshing materialized views for group(s): overview', $output);
    }

    public function testWithoutApplyNoViewIsRefreshed(): void
    {
        [$exitCode, $output] = $this->execute(overview: true, apply: false);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame([], $this->statements);
        self::assertStringContainsString('Dry run: would refresh materialized views for group(s): overview.', (string) preg_replace('/\s+(?:!\s+)?/', ' ', $output));
    }

    /**
     * One failing view fails the command; the other views are still refreshed.
     */
    public function testAFailingViewFailsTheCommandAfterRefreshingTheOthers(): void
    {
        [$exitCode, $output] = $this->execute(overview: false, failingView: 'mv_projection_dispatch_area_hospital_count');

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertCount(3, $this->statements);
        self::assertStringContainsString('Failed to refresh mv_projection_dispatch_area_hospital_count: view is locked', $output);
        self::assertStringContainsString('Refreshed mv_projection_hospital_dimensions', $output);
    }

    /**
     * @return array{int, string}
     */
    private function execute(bool $overview, ?string $failingView = null, bool $apply = true): array
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql) use ($failingView): int {
            $this->statements[] = $sql;
            if (null !== $failingView && str_ends_with($sql, ' '.$failingView)) {
                throw new \RuntimeException('view is locked');
            }

            return 0;
        });
        $output = new BufferedOutput();
        $command = new RefreshMaterializedViewsCommand(new MaterializedViewRefresher($connection, new NullLogger(), 'test'));

        $exitCode = $command(new SymfonyStyle(new ArrayInput([]), $output), $overview, $apply);

        return [$exitCode, (string) preg_replace('/\s+/', ' ', $output->fetch())];
    }
}
