<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

/**
 * A lazy block of a page (#1012): a lazy Turbo Frame with the loading placeholder and the error state.
 */
final class LazyFrameComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testRendersALazyFrameWithPlaceholderAndErrorState(): void
    {
        $frame = $this->frame(['id' => 'report-block', 'src' => '/report/block?scope=public', 'class' => 'col-6']);

        self::assertSame(
            ['report-block', '/report/block?scope=public', 'lazy', '_top', 'lazy-frame', 'col-6', 'true'],
            [$frame->attr('id'), $frame->attr('src'), $frame->attr('loading'), $frame->attr('target'), $frame->attr('data-controller'), $frame->attr('class'), $frame->attr('aria-busy')],
        );
        self::assertStringContainsString('Loading the block', $frame->html());
        self::assertStringContainsString('This section could not be loaded.', $frame->filter('template[data-lazy-frame-target="error"]')->html());
    }

    public function testLinksCanNavigateInsideTheFrame(): void
    {
        $frame = $this->frame(['id' => 'report-block', 'src' => '/report/block', 'target' => null]);

        self::assertNull($frame->attr('target'));
    }

    public function testFailedLoadsAndMissingFramesReachTheErrorState(): void
    {
        $actions = (string) $this->frame(['id' => 'report-block', 'src' => '/report/block'])->attr('data-action');

        self::assertSame(
            ['turbo:frame-load->lazy-frame#loaded', 'turbo:frame-missing->lazy-frame#failed', 'turbo:fetch-request-error->lazy-frame#failed'],
            explode(' ', $actions),
        );
    }

    /**
     * @param array<string, mixed> $props
     */
    private function frame(array $props): Crawler
    {
        $html = (string) $this->renderTwigComponent('LazyFrame', $props, '<p>Loading the block</p>');

        return new Crawler($html)->filter('turbo-frame');
    }
}
