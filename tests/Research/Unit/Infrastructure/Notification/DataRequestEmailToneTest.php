<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Infrastructure\Notification;

use App\Notification\Application\Definition\AppNotification;
use App\Research\Infrastructure\Notification\AdminNotification;
use App\Research\Infrastructure\Notification\BoardStatusNotification;
use App\Research\Infrastructure\Notification\BoardVoteNotification;
use App\Research\Infrastructure\Notification\CommentedNotification;
use App\Research\Infrastructure\Notification\DecidedNotification;
use App\Research\Infrastructure\Notification\ExportNotification;
use App\Research\Infrastructure\Notification\RequestSubmittedNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tone of the data extract request emails (#1991) follows the stored kind or outcome.
 */
final class DataRequestEmailToneTest extends TestCase
{
    /**
     * @param class-string<AppNotification> $class
     * @param array<string, string>         $parameters
     */
    #[DataProvider('tones')]
    public function testTheToneFollowsKindOrOutcome(string $class, array $parameters, string $tone): void
    {
        self::assertSame($tone, $class::emailTone($parameters));
    }

    /**
     * @return iterable<string, array{class-string<AppNotification>, array<string, string>, string}>
     */
    public static function tones(): iterable
    {
        yield 'submitted' => [RequestSubmittedNotification::class, [], 'info'];
        yield 'vote opened' => [BoardVoteNotification::class, ['kind' => 'opened'], 'info'];
        yield 'vote revision' => [BoardVoteNotification::class, ['kind' => 'revision'], 'info'];
        yield 'vote reminder' => [BoardVoteNotification::class, ['kind' => 'reminder'], 'warning'];
        yield 'board veto' => [BoardStatusNotification::class, ['kind' => 'vetoed'], 'warning'];
        yield 'board withdrawn' => [BoardStatusNotification::class, ['kind' => 'withdrawn'], 'info'];
        yield 'comment' => [CommentedNotification::class, ['own' => '1'], 'info'];
        yield 'approved' => [DecidedNotification::class, ['outcome' => 'approved'], 'success'];
        yield 'rejected' => [DecidedNotification::class, ['outcome' => 'rejected'], 'danger'];
        yield 'expired' => [DecidedNotification::class, ['outcome' => 'expired'], 'danger'];
        yield 'returned' => [DecidedNotification::class, ['outcome' => 'returned'], 'warning'];
        yield 'revision requested' => [DecidedNotification::class, ['outcome' => 'revision_requested'], 'warning'];
        yield 'stalled' => [DecidedNotification::class, ['outcome' => 'stalled'], 'warning'];
        yield 'unknown outcome' => [DecidedNotification::class, ['outcome' => 'something'], 'info'];
        yield 'released' => [ExportNotification::class, ['kind' => 'released'], 'success'];
        yield 'provided' => [ExportNotification::class, ['kind' => 'provided'], 'success'];
        yield 'release expiring' => [ExportNotification::class, ['kind' => 'release_expiring'], 'warning'];
        yield 'download expiring' => [ExportNotification::class, ['kind' => 'download_expiring'], 'warning'];
        yield 'admin approved' => [AdminNotification::class, ['kind' => 'approved'], 'info'];
        yield 'admin veto' => [AdminNotification::class, ['kind' => 'vetoed'], 'warning'];
        yield 'admin blocked' => [AdminNotification::class, ['kind' => 'blocked'], 'warning'];
        yield 'admin failed' => [AdminNotification::class, ['kind' => 'failed'], 'danger'];
    }
}
