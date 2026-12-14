<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Infrastructure\Notification;

use App\Content\Infrastructure\Notification\AdminMediaIntegrityNotification;
use App\Content\Infrastructure\Notification\PostAnnouncementNotification;
use PHPUnit\Framework\TestCase;

/**
 * The tone of the content emails (#1991).
 */
final class ContentEmailToneTest extends TestCase
{
    public function testMissingOrDamagedMediaFilesAreADangerAndAnnouncementsInformation(): void
    {
        self::assertSame(
            ['danger', 'info'],
            [AdminMediaIntegrityNotification::emailTone(['missing' => 1, 'damaged' => 0]), PostAnnouncementNotification::emailTone([])],
        );
    }
}
