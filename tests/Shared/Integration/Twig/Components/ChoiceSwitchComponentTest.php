<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class ChoiceSwitchComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testThreeChoicesAreAlsoADropdownThatNamesTheCurrentChoice(): void
    {
        $crawler = $this->renderTwigComponent('ChoiceSwitch', [
            'label' => 'Period',
            'testId' => 'period',
            'choices' => [
                ['label' => '30 days', 'active' => false, 'href' => '/?period=30'],
                ['label' => '90 days', 'active' => true, 'href' => '/?period=90'],
                ['label' => 'All', 'active' => false, 'href' => '/?period=all'],
            ],
        ])->crawler();

        $group = $crawler->filter('[data-testid="period"]');
        self::assertStringContainsString('d-none d-md-inline-flex', (string) $group->attr('class'));
        foreach ([$group->filter('a'), $crawler->filter('.dropdown.d-md-none a.dropdown-item')] as $links) {
            self::assertSame(['/?period=30', '/?period=90', '/?period=all'], $links->extract(['href']));
            self::assertSame(['', 'true', ''], $links->extract(['aria-current']));
        }
        self::assertSame('Period: 90 days', $crawler->filter('[data-testid="period-menu"]')->text());
    }

    public function testTwoChoicesStayAButtonGroupOnEveryScreen(): void
    {
        $crawler = $this->renderTwigComponent('ChoiceSwitch', [
            'label' => 'Values',
            'testId' => 'values',
            'choices' => [
                ['label' => 'Absolute', 'active' => true],
                ['label' => 'Relative', 'active' => false],
            ],
        ])->crawler();

        self::assertStringNotContainsString('d-none', (string) $crawler->filter('[data-testid="values"]')->attr('class'));
        self::assertSame(['true', 'false'], $crawler->filter('button')->extract(['aria-pressed']));
        self::assertCount(0, $crawler->filter('.dropdown'));
    }

    public function testAClientSideChoiceKeepsItsOwnActionAndUpdatesTheMenuButton(): void
    {
        $choice = static fn (string $label): array => [
            'label' => $label,
            'active' => 'A' === $label,
            'attributes' => ['data-action' => 'chart#select'],
        ];
        $crawler = $this->renderTwigComponent('ChoiceSwitch', [
            'label' => 'Chart',
            'clientSide' => true,
            'choices' => [$choice('A'), $choice('B'), $choice('C')],
        ])->crawler();

        self::assertCount(1, $crawler->filter('[data-controller="choice-switch"]'));
        self::assertSame(array_fill(0, 3, 'chart#select choice-switch#select'), $crawler->filter('.dropdown-item')->extract(['data-action']));
        self::assertSame(['A', 'B', 'C'], $crawler->filter('.dropdown-item')->extract(['data-choice-switch-label-param']));
    }
}
