<?php

declare(strict_types=1);

namespace App\Tests\Support\Content;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * The SQL of the last request, read from the profiler's `db` collector. Call `$client->enableProfiler()` before the
 * request; `when@test` enables Doctrine profiling, so this works without the debug kernel.
 */
final class RecordedQueries
{
    /**
     * @return list<string>
     */
    public static function of(KernelBrowser $client): array
    {
        $profile = $client->getProfile();
        Assert::assertInstanceOf(Profile::class, $profile, 'Enable the profiler before the request.');
        $collector = $profile->getCollector('db');
        Assert::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $sql = [];
        foreach ($collector->getQueries() as $connectionQueries) {
            foreach ($connectionQueries as $query) {
                $sql[] = (string) ($query['sql'] ?? '');
            }
        }

        return $sql;
    }

    /**
     * How many queries of the last request match the pattern.
     */
    public static function count(KernelBrowser $client, string $pattern): int
    {
        return \count(preg_grep($pattern, self::of($client)) ?: []);
    }
}
