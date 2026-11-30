<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class BreadcrumbsComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testTranslatesALabelFromAnExplicitDomainOutsideTheKnownPrefixes(): void
    {
        // #1086: "notification." is not a known prefix; the explicit domain alone must be enough.
        $rendered = $this->renderTwigComponent('Breadcrumbs', [
            'items' => [
                ['label' => 'notification.title', 'label_domain' => 'notification'],
            ],
        ]);

        $active = $rendered->crawler()->filter('.breadcrumb-item.active');
        self::assertSame('Notifications', trim($active->text()));
    }

    public function testPrintsPlainTextLabelsAsTheyAre(): void
    {
        $rendered = $this->renderTwigComponent('Breadcrumbs', [
            'items' => [
                ['label' => 'Kiel Klinikum'],
            ],
        ]);

        self::assertSame('Kiel Klinikum', trim($rendered->crawler()->filter('.breadcrumb-item.active')->text()));
    }

    public function testTranslatesATranslatableLabelWithItsOwnDomain(): void
    {
        // #1141: t('…', {}, 'domain') carries key and domain; no prefix guessing is involved.
        $rendered = $this->renderTwigComponent('Breadcrumbs', [
            'items' => [
                ['label' => new TranslatableMessage('title.settings', [], 'user'), 'path' => '/settings'],
                ['label' => new TranslatableMessage('title.settings.notifications', [], 'user')],
            ],
        ]);

        $items = $rendered->crawler()->filter('.breadcrumb-item');
        self::assertCount(3, $items);
        self::assertSame('Settings', trim($items->eq(1)->text()));
        self::assertSame('/settings', $items->eq(1)->filter('a')->attr('href'));
        self::assertSame('Notifications', trim($items->eq(2)->text()));
    }

    public function testATranslatableLabelIsNotTranslatedTwice(): void
    {
        // A label with an unknown key stays the key; it is not looked up again in another domain.
        $rendered = $this->renderTwigComponent('Breadcrumbs', [
            'items' => [
                ['label' => new TranslatableMessage('stats.no_such_key', [], 'user')],
            ],
        ]);

        self::assertSame('stats.no_such_key', trim($rendered->crawler()->filter('.breadcrumb-item.active')->text()));
    }
}
