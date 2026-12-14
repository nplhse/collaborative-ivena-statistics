<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class ReviewSkipLinkComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testRendersAButtonLinkWithTheLabelBeforeTheSkipIcon(): void
    {
        $crawler = $this->renderTwigComponent('ReviewSkipLink', ['href' => '/next', 'label' => 'Leave open', 'data-test' => 'leave-open'])->crawler();

        $link = $crawler->filter('a.btn[data-test="leave-open"]');
        self::assertSame('/next', $link->attr('href'));
        self::assertSame('Leave open', trim($link->text()));
        self::assertCount(1, $link->filter('svg.ms-1'));
    }

    public function testEscapesTheLabel(): void
    {
        $html = (string) $this->renderTwigComponent('ReviewSkipLink', ['href' => '/next', 'label' => '<b>Skip</b>']);

        self::assertStringContainsString('&lt;b&gt;Skip&lt;/b&gt;', $html);
    }
}
