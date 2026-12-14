<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class BreadcrumbsComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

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

    public function testAStringThatLooksLikeAKeyIsPrintedAsItIs(): void
    {
        // #1141: no prefix guessing any more; only t(...) labels are translated.
        $rendered = $this->renderTwigComponent('Breadcrumbs', [
            'items' => [
                ['label' => 'notification.title'],
            ],
        ]);

        self::assertSame('notification.title', trim($rendered->crawler()->filter('.breadcrumb-item.active')->text()));
    }

    public function testTheHomeLinkIsTranslated(): void
    {
        $rendered = $this->renderTwigComponent('Breadcrumbs', ['items' => []]);

        self::assertSame('Home', trim($rendered->crawler()->filter('.breadcrumb-item')->first()->text()));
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

    public function testPhonesGetABackLinkToTheNearestLinkedParent(): void
    {
        // #954: below md the trail is replaced by one link to the parent page.
        $rendered = $this->renderTwigComponent('Breadcrumbs', [
            'items' => [
                ['label' => 'Explore', 'path' => '/explore'],
                ['label' => 'Hospitals'],
                ['label' => 'Kiel Klinikum'],
            ],
        ]);

        $back = $rendered->crawler()->filter('[data-testid="breadcrumb-back"]');
        self::assertCount(1, $back);
        self::assertSame('/explore', $back->attr('href'));
        self::assertStringContainsString('Explore', $back->text());
        self::assertStringContainsString('d-md-none', (string) $back->attr('class'));
        self::assertStringContainsString('d-none d-md-flex', (string) $rendered->crawler()->filter('ol.breadcrumb')->attr('class'));
    }

    public function testWithoutAParentPageTheTrailStaysVisibleEverywhere(): void
    {
        $rendered = $this->renderTwigComponent('Breadcrumbs', ['items' => []]);

        self::assertCount(0, $rendered->crawler()->filter('[data-testid="breadcrumb-back"]'));
        self::assertStringNotContainsString('d-none', (string) $rendered->crawler()->filter('ol.breadcrumb')->attr('class'));
    }
}
