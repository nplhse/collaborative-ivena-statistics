<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class ReviewActionBarComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testCancelOnTheLeftAndTheDecisionsOnTheRight(): void
    {
        $crawler = $this->renderTwigComponent(
            'ReviewActionBar',
            ['cancelUrl' => '/tools/review', 'data-test' => 'review-actions'],
            '<button class="btn btn-success">Confirm</button>',
        )->crawler();

        $bar = $crawler->filter('.card.mt-3[data-test="review-actions"] .card-body > .d-flex.gap-2');
        self::assertCount(1, $bar);
        $cancel = $bar->filter('a.btn.btn-link');
        self::assertSame('/tools/review', $cancel->attr('href'));
        self::assertSame('Cancel', trim($cancel->text()));
        self::assertSame('Confirm', trim($bar->filter('.justify-content-end.flex-grow-1.gap-2 > button.btn-success')->text()));
    }

    public function testTheCancelLabelCanBeReplacedAndRootAttributesMerge(): void
    {
        $html = (string) $this->renderTwigComponent('ReviewActionBar', ['cancelUrl' => '/back', 'cancelLabel' => 'Back to the list', 'id' => 'actions', 'class' => 'mb-3']);

        self::assertStringContainsString('class="card mt-3 mb-3"', $html);
        self::assertStringContainsString('id="actions"', $html);
        self::assertStringContainsString('Back to the list', $html);
        self::assertStringNotContainsString('>Cancel<', $html);
    }
}
