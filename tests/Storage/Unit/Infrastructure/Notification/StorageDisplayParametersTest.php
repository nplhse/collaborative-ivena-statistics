<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\Notification;

use App\Storage\Infrastructure\Notification\StorageCapacityAlertNotification;
use App\Storage\Infrastructure\Notification\StorageDailyReportNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Both storage types show their sizes in the reader's locale (#2742); 256 MB = 268435456 bytes.
 */
final class StorageDisplayParametersTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<StorageCapacityAlertNotification|StorageDailyReportNotification>, string, string}>
     */
    public static function variants(): iterable
    {
        foreach ([StorageCapacityAlertNotification::class, StorageDailyReportNotification::class] as $class) {
            yield $class::TYPE.' in German' => [$class, 'de', '256,0 MB'];
            yield $class::TYPE.' in English' => [$class, 'en', '256.0 MB'];
        }
    }

    /**
     * @param class-string<StorageCapacityAlertNotification|StorageDailyReportNotification> $class
     */
    #[DataProvider('variants')]
    public function testSizesFollowTheLocale(string $class, string $locale, string $expected): void
    {
        $parameters = $class::displayParameters(['used' => 268435456, 'level' => 'normal'], $locale);

        self::assertSame(['used' => $expected, 'level' => 'normal'], $parameters);
    }
}
