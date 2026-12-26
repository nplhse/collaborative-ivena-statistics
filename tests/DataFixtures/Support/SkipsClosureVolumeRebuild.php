<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Support;

use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Replaces the closure analysis and volume rebuild, which calculates every hour of every department and takes most of
 * the time of a generation run. Its figures are checked with fixed closures in `ClosureVolumeProjectionRebuildTest`,
 * a complete run in `GenerationRunPipelineTest`.
 *
 * @phpstan-require-extends KernelTestCase
 */
trait SkipsClosureVolumeRebuild
{
    /**
     * Call it before the first service that uses the rebuild is created.
     */
    private function skipClosureVolumeRebuild(): void
    {
        $rebuild = self::createStub(ClosureVolumeProjectionRebuildInterface::class);
        $rebuild->method('whileRebuildsPaused')->willReturnCallback(static fn (callable $work): mixed => $work());
        self::getContainer()->set(ClosureVolumeProjectionRebuildInterface::class, $rebuild);
    }
}
