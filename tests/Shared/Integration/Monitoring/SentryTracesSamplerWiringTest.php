<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Monitoring;

use App\Shared\Infrastructure\Monitoring\Sentry\SentryTracesSampler;
use PHPUnit\Framework\Attributes\DataProvider;
use Sentry\Tracing\SamplingContext;
use Sentry\Tracing\TransactionContext;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The sampler service gets the JobRunSentryProfile of every job, so each job op is sampled completely.
 * The sampling rules themselves: SentryTracesSamplerTest (unit).
 */
final class SentryTracesSamplerWiringTest extends KernelTestCase
{
    /** @return array<string, array{string}> */
    public static function jobOps(): array
    {
        return [
            'closure rebuild' => ['closure.rebuild'],
            'allocation import' => ['import.allocations'],
            'closure import' => ['import.closures'],
            'allocation projection' => ['projection.allocation_stats'],
        ];
    }

    #[DataProvider('jobOps')]
    public function testEveryJobIsSampledCompletelyInTheContainer(string $op): void
    {
        self::bootKernel();
        $sampler = self::getContainer()->get('sentry.callback.traces_sampler');
        self::assertInstanceOf(SentryTracesSampler::class, $sampler);

        $rate = $sampler(SamplingContext::getDefault(TransactionContext::make()->setOp($op)));

        self::assertSame(1.0, $rate);
    }
}
