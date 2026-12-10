<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class ReviewActionBarComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testSkipOnTheLeftAndTheDecisionsOnTheRight(): void
    {
        $crawler = $this->renderTwigComponent(
            'ReviewActionBar',
            ['skipUrl' => '/tools/review/next', 'skipLabel' => 'Leave open', 'skipTestId' => 'leave-open', 'data-test' => 'review-actions'],
            '<button class="btn btn-success">Confirm</button>',
        )->crawler();

        $bar = $crawler->filter('.card.mt-3[data-test="review-actions"] .card-body > .review-action-bar__row');
        self::assertCount(1, $bar);
        $skip = $bar->filter('a.btn.btn-ghost-secondary[data-test="leave-open"]');
        self::assertSame('/tools/review/next', $skip->attr('href'));
        self::assertSame('Leave open', trim($skip->text()));
        self::assertCount(1, $skip->filter('svg'), 'with the skip icon');
        self::assertSame('Confirm', trim($bar->filter('.justify-content-end.flex-grow-1.gap-2 > button.btn-success')->text()));
        self::assertCount(0, $crawler->filter('.review-action-bar__help'), 'No help, no empty box.');
    }

    public function testNotesOnTheDecisionsSitBelowTheButtons(): void
    {
        $crawler = $this->renderTwigComponent(
            'ReviewActionBar',
            ['skipUrl' => '/tools/review/next', 'skipLabel' => 'Skip'],
            '<button class="btn">Unclear</button>',
            ['help' => '<p>"Unclear" counts as judged.</p>'],
        )->crawler();

        $help = $crawler->filter('.card-body > .review-action-bar__row + .review-action-bar__help');
        self::assertCount(1, $help);
        self::assertSame('"Unclear" counts as judged.', trim($help->text()));
    }

    public function testRootAttributesMergeAndTheSkipLinkNeedsNoTestId(): void
    {
        $crawler = $this->renderTwigComponent('ReviewActionBar', ['skipUrl' => '/next', 'skipLabel' => 'Skip', 'id' => 'actions', 'class' => 'mb-3'])->crawler();

        self::assertSame('card mt-3 mb-3', $crawler->filter('#actions')->attr('class'));
        self::assertNull($crawler->filter('.review-action-bar__skip')->attr('data-test'));
        self::assertCount(0, $crawler->filter('a.btn-link'), 'No "cancel" any more.');
    }
}
