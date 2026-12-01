<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Infrastructure\Notification;

use App\Notification\Application\Definition\AppNotification;
use App\User\Infrastructure\Notification\AccountLockedNotification;
use App\User\Infrastructure\Notification\AdminUserRegisteredNotification;
use App\User\Infrastructure\Notification\LoginFailurePatternNotification;
use App\User\Infrastructure\Notification\ParticipationActivatedNotification;
use App\User\Infrastructure\Notification\TwoFactorResetNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tone of the account and user administration emails (#1991).
 */
final class AccountEmailToneTest extends TestCase
{
    /**
     * @param class-string<AppNotification> $class
     */
    #[DataProvider('tones')]
    public function testEachTypeHasItsTone(string $class, string $tone): void
    {
        self::assertSame($tone, $class::emailTone([]));
    }

    /**
     * @return iterable<string, array{class-string<AppNotification>, string}>
     */
    public static function tones(): iterable
    {
        yield 'welcome' => [ParticipationActivatedNotification::class, 'success'];
        yield 'account locked' => [AccountLockedNotification::class, 'warning'];
        yield 'two-factor reset' => [TwoFactorResetNotification::class, 'warning'];
        yield 'failed sign-in pattern' => [LoginFailurePatternNotification::class, 'warning'];
        yield 'user registered' => [AdminUserRegisteredNotification::class, 'info'];
    }
}
