<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Announcement;

use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Infrastructure\Announcement\NewFeatureNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class NewFeatureNotificationTest extends KernelTestCase
{
    public function testIsRegistered(): void
    {
        $registry = self::getContainer()->get(NotificationRegistry::class);

        $definition = $registry->get(NewFeatureNotification::TYPE);

        self::assertSame(NewFeatureNotification::TYPE, $definition->type);
    }

    #[DataProvider('texts')]
    public function testTextsDependOnTheAnnouncedFeature(string $key, string $feature, string $locale, string $expected): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);

        $text = $translator->trans($key, ['feature' => $feature], 'notification', $locale);

        self::assertStringContainsString($expected, $text);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function texts(): iterable
    {
        yield 'title of the notification feature' => ['announcement.new_feature.title', 'notifications', 'de', 'Neu: Benachrichtigungen'];
        yield 'message of the notification feature' => ['announcement.new_feature.message', 'notifications', 'de', 'legen Sie selbst in den Einstellungen fest'];
        yield 'title of any other feature' => ['announcement.new_feature.title', 'something_else', 'en', 'New feature'];
    }
}
