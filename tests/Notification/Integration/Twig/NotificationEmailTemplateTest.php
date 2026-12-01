<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Twig;

use App\Notification\Infrastructure\Delivery\NotificationEmailFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The generic notification email on the shared email layout (#1991). Which footer a type gets is decided in
 * NotificationEmailFactoryTest; here only that the layout shows it.
 */
final class NotificationEmailTemplateTest extends KernelTestCase
{
    public function testTheEmailHasHeaderGreetingMessageButtonAndTheFooterWithTheSettingsLink(): void
    {
        $email = $this->render([
            'greetingName' => 'jdoe',
            'actionUrl' => 'https://example.test/import',
            'emailFooter' => ['text' => 'Why you get this email.', 'settingsUrl' => 'https://example.test/settings/notifications?type=import.failed#notification-type-import.failed'],
        ]);

        self::assertStringContainsString('Go to platform', $email->filter('[data-testid="email-header"]')->text());
        self::assertSame('Import failed', $email->filter('h1')->text());
        self::assertStringContainsString('Hello jdoe,', $email->text());
        self::assertStringContainsString('The import could not be read.', $email->text());
        self::assertSame('https://example.test/import', $email->filter('[data-testid="email-action"] a')->attr('href'));
        self::assertStringContainsString('Why you get this email.', $email->filter('[data-testid="email-footer"]')->text());
        self::assertSame(
            ['Manage this notification', 'https://example.test/settings/notifications?type=import.failed#notification-type-import.failed'],
            [$email->filter('[data-testid="email-footer-settings"]')->text(), $email->filter('[data-testid="email-footer-settings"]')->attr('href')],
        );
    }

    public function testWithoutSettingsUrlAndLinkTheEmailHasNeitherSettingsLinkNorButton(): void
    {
        $email = $this->render([
            'greetingName' => null,
            'actionUrl' => null,
            'emailFooter' => ['text' => 'About your account.', 'settingsUrl' => null],
        ]);

        self::assertStringContainsString('Hello,', $email->text());
        self::assertStringContainsString('About your account.', $email->filter('[data-testid="email-footer"]')->text());
        self::assertCount(0, $email->filter('[data-testid="email-footer-settings"]'));
        self::assertCount(0, $email->filter('[data-testid="email-action"]'));
        self::assertCount(0, $email->filter('[data-testid="email-tone"]'));
        self::assertSame('Open', $this->render(['greetingName' => null, 'actionUrl' => 'https://example.test/x', 'emailFooter' => null])->filter('[data-testid="email-action"] a')->text());
    }

    public function testACustomizerCanAddToneHeadingHighlightNoteAndButtonText(): void
    {
        $email = $this->render([
            'greetingName' => 'jdoe',
            'actionUrl' => 'https://example.test/hospitals',
            'emailFooter' => ['text' => 'Why you get this email.', 'settingsUrl' => null],
            'emailTone' => 'success',
            'heading' => 'Your request was approved',
            'highlight' => ['label' => 'Hospital', 'value' => 'Klinikum Musterstadt'],
            'note' => 'My hospitals shows your hospitals.',
            'actionLabel' => 'Open my hospitals',
        ]);

        self::assertSame('success', $email->filter('[data-testid="email-tone"]')->attr('data-tone'));
        self::assertSame('Your request was approved', $email->filter('h1')->text());
        self::assertSame('Import failed', $email->filter('title')->text(), 'the document title stays the subject');
        self::assertStringContainsString('Klinikum Musterstadt', $email->filter('[data-testid="email-highlight"]')->text());
        self::assertStringContainsString('My hospitals shows your hospitals.', $email->text());
        self::assertSame('Open my hospitals', $email->filter('[data-testid="email-action"] a')->text());
    }

    public function testAnUnknownToneShowsNoSymbol(): void
    {
        $email = $this->render(['greetingName' => null, 'actionUrl' => null, 'emailFooter' => null, 'emailTone' => 'party']);

        self::assertCount(0, $email->filter('[data-testid="email-tone"]'));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(array $context): Crawler
    {
        $html = self::getContainer()->get(Environment::class)->render(NotificationEmailFactory::DEFAULT_TEMPLATE, [
            'title' => 'Import failed',
            'message' => 'The import could not be read.',
            'inboxUrl' => 'https://example.test/notifications',
            ...$context,
        ]);

        return new Crawler($html);
    }
}
