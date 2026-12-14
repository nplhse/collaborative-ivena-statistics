<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\Notification;

use App\Notification\Application\Delivery\NotificationEmailContent;
use App\Storage\Application\Notification\StorageNotificationParameters;
use App\Storage\Infrastructure\Notification\StorageCapacityAlertNotification;
use App\Storage\Infrastructure\Notification\StorageDailyReportNotification;
use App\Storage\Infrastructure\Notification\StorageEmailCustomizer;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * Which emails the customizer takes and what it keeps of the generic content; the translated rows are in the
 * integration test of the same name.
 */
final class StorageEmailCustomizerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function types(): iterable
    {
        yield 'capacity alert' => [StorageCapacityAlertNotification::TYPE, true];
        yield 'daily report' => [StorageDailyReportNotification::TYPE, true];
        yield 'other type' => ['admin.user_registered', false];
    }

    #[DataProvider('types')]
    public function testOnlyTakesTheStorageTypes(string $type, bool $expected): void
    {
        $customizer = new StorageEmailCustomizer(new IdentityTranslator());

        $supports = $customizer->supports($type);

        self::assertSame($expected, $supports);
    }

    public function testUsesTheStorageTemplate(): void
    {
        $content = $this->reportContent();

        new StorageEmailCustomizer(new IdentityTranslator())->customize($content, new User());

        self::assertSame(StorageEmailCustomizer::TEMPLATE, $content->htmlTemplate);
    }

    public function testKeepsTheGenericTexts(): void
    {
        $content = $this->reportContent();

        new StorageEmailCustomizer(new IdentityTranslator())->customize($content, new User());

        self::assertSame(
            ['Title', 'Message', 'https://example.test/admin', 'https://example.test/notifications'],
            [$content->context['title'], $content->context['message'], $content->context['actionUrl'], $content->context['inboxUrl']],
        );
    }

    private function reportContent(): NotificationEmailContent
    {
        return new NotificationEmailContent(
            type: StorageDailyReportNotification::TYPE,
            locale: 'en',
            parameters: StorageNotificationParameters::report(StorageMeasurementBuilder::create(), null),
            subject: 'Title',
            htmlTemplate: 'generic',
            context: ['title' => 'Title', 'message' => 'Message', 'actionUrl' => 'https://example.test/admin', 'inboxUrl' => 'https://example.test/notifications'],
        );
    }
}
