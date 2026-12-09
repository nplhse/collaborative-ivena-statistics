<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class ToolHospitalListComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testListsOneLinkPerHospitalInTheGivenOrder(): void
    {
        $crawler = $this->renderTwigComponent('ToolHospitalList', [
            'hospitals' => [7 => 'Alpha Hospital', 3 => 'Beta Hospital'],
            'route' => 'app_hospitals_edit',
            'intro' => 'Choose a hospital.',
            'emptyMessage' => 'No hospital.',
            'testId' => 'tool',
        ])->crawler();

        self::assertSame('Choose a hospital.', $crawler->filter('.card > .card-body > p.text-secondary')->text());
        $links = $crawler->filter('[data-test="tool-hospitals"].list-group > a.list-group-item.list-group-item-action');
        self::assertSame(
            [['/hospitals/7/edit', 'Alpha Hospital'], ['/hospitals/3/edit', 'Beta Hospital']],
            $links->each(static fn (Crawler $link): array => [(string) $link->attr('href'), $link->text()]),
        );
        self::assertCount(0, $crawler->filter('[data-test="tool-no-hospitals"]'));
        self::assertStringNotContainsString('No hospital.', $crawler->html());
    }

    public function testShowsTheEmptyMessageWithoutAList(): void
    {
        $crawler = $this->renderTwigComponent('ToolHospitalList', [
            'hospitals' => [],
            'route' => 'app_hospitals_edit',
            'intro' => 'Choose a hospital.',
            'emptyMessage' => 'No hospital.',
            'testId' => 'tool',
        ])->crawler();

        self::assertSame('No hospital.', $crawler->filter('p.text-secondary.mb-0[data-test="tool-no-hospitals"]')->text());
        self::assertCount(0, $crawler->filter('.list-group'));
    }

    public function testOmitsTheTestHooksWithoutATestIdAndMergesRootAttributes(): void
    {
        $html = (string) $this->renderTwigComponent('ToolHospitalList', [
            'hospitals' => [1 => 'Alpha Hospital'],
            'route' => 'app_hospitals_edit',
            'intro' => 'Choose a hospital.',
            'emptyMessage' => 'No hospital.',
            'class' => 'mb-3',
            'data-testid' => 'hospital-choice',
        ]);

        self::assertStringNotContainsString('data-test=', $html);
        self::assertStringContainsString('class="card mb-3"', $html);
        self::assertStringContainsString('data-testid="hospital-choice"', $html);
    }

    public function testEscapesHospitalNames(): void
    {
        $html = (string) $this->renderTwigComponent('ToolHospitalList', [
            'hospitals' => [1 => '<b>Alpha</b> & Co'],
            'route' => 'app_hospitals_edit',
            'intro' => 'Choose a hospital.',
            'emptyMessage' => 'No hospital.',
        ]);

        self::assertStringContainsString('&lt;b&gt;Alpha&lt;/b&gt; &amp; Co', $html);
    }
}
