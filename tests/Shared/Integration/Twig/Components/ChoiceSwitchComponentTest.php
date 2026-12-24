<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class ChoiceSwitchComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testThreeLinksAreAGroupFromTheBreakpointAndADropdownBelowIt(): void
    {
        $crawler = $this->renderTwigComponent('ChoiceSwitch', [
            'label' => 'Phase',
            'testId' => 'phases',
            'activeClass' => 'btn-primary',
            'inactiveClass' => 'btn-outline-secondary',
            'items' => [
                ['label' => 'Before', 'url' => '/before', 'badge' => 3, 'testId' => 'phase-before'],
                ['label' => 'During', 'url' => '/during', 'badge' => 0, 'testId' => 'phase-during', 'active' => true, 'attr' => ['data-turbo-frame' => 'frame']],
                ['label' => 'After', 'url' => '/after', 'badge' => 7, 'testId' => 'phase-after'],
            ],
        ])->crawler();

        $group = $crawler->filter('[role="group"]');
        self::assertSame('Phase', $group->attr('aria-label'));
        self::assertStringContainsString('d-none d-md-inline-flex', (string) $group->attr('class'));
        self::assertSame(['', 'true', ''], $group->filter('a')->extract(['aria-current']));
        self::assertSame('btn btn-primary', $group->filter('[data-testid="phase-during"]')->attr('class'));
        self::assertSame('btn btn-outline-secondary', $group->filter('[data-testid="phase-after"]')->attr('class'));

        $dropdown = $crawler->filter('.dropdown');
        self::assertStringContainsString('d-md-none', (string) $dropdown->attr('class'));
        self::assertSame('Phase: During 0', $dropdown->filter('[data-testid="phases-menu"]')->text());
        $entries = $dropdown->filter('a.dropdown-item');
        self::assertSame(['/before', '/during', '/after'], $entries->extract(['href']));
        self::assertSame(['', 'true', ''], $entries->extract(['aria-current']));
        self::assertSame(['', 'frame', ''], $entries->extract(['data-turbo-frame']));
        self::assertCount(0, $entries->filter('[data-testid]'), 'Test ids stay on the group, so a selector matches one element.');
        self::assertCount(0, $crawler->filter('[data-controller]'));
    }

    public function testButtonsThatChangeThePageKeepTheDropdownButtonCurrent(): void
    {
        $crawler = $this->renderTwigComponent('ChoiceSwitch', [
            'label' => 'Range',
            'size' => 'sm',
            'breakpoint' => 'lg',
            'inPage' => true,
            'items' => [
                ['label' => '7 days', 'attr' => ['data-days' => 7]],
                ['label' => '30 days', 'active' => true, 'attr' => ['data-days' => 30]],
                ['label' => '90 days', 'attr' => ['data-days' => 90]],
            ],
        ])->crawler();

        self::assertCount(1, $crawler->filter('[data-controller="choice-switch"]'));
        self::assertSame('30 days', $crawler->filter('.d-lg-none [data-choice-switch-target="current"]')->text());
        foreach (['[role="group"] button', '.dropdown-menu button'] as $selector) {
            self::assertSame(['7', '30', '90'], $crawler->filter($selector)->extract(['data-days']), $selector);
            self::assertSame(['false', 'true', 'false'], $crawler->filter($selector)->extract(['aria-pressed']), $selector);
        }
    }

    public function testTwoChoicesStayAGroupAtEveryWidth(): void
    {
        $crawler = $this->renderTwigComponent('ChoiceSwitch', [
            'label' => 'View',
            'inPage' => true,
            'items' => [['label' => 'Count', 'active' => true], ['label' => 'Share']],
        ])->crawler();

        self::assertStringNotContainsString('d-none', (string) $crawler->filter('[role="group"]')->attr('class'));
        self::assertCount(0, $crawler->filter('.dropdown'));
        self::assertCount(0, $crawler->filter('[data-controller]'));
    }
}
