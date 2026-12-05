<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\TopList\TopListDefinitionInterface;
use App\Statistics\Application\TopList\TopListDefinitionRegistry;
use App\Statistics\UI\Http\Controller\TopListsIndexPresenter;
use App\Statistics\UI\Http\Controller\TopListsIndexViewModel;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TopListsIndexPresenterTest extends TestCase
{
    public function testBuildsCardUrlsForShowRoute(): void
    {
        $diagnoses = $this->createStub(TopListDefinitionInterface::class);
        $diagnoses->method('key')->willReturn('top_diagnoses');
        $diagnoses->method('labelTranslationKey')->willReturn('stats.top_lists.top_diagnoses.label');
        $diagnoses->method('descriptionTranslationKey')->willReturn('stats.top_lists.top_diagnoses.description');
        $diagnoses->method('icon')->willReturn('tabler:id');

        $index = $this->present([$diagnoses]);

        self::assertCount(1, $index->cards);
        self::assertSame('top_diagnoses', $index->cards[0]->key);
        self::assertSame('tabler:id', $index->cards[0]->icon);
        self::assertStringContainsString('app_stats_top_lists_show', $index->cards[0]->url);
        self::assertStringContainsString('report=top_diagnoses', $index->cards[0]->url);
        self::assertStringContainsString('scope=public', $index->cards[0]->url);
        self::assertStringContainsString('period=year', $index->cards[0]->url);
        self::assertStringContainsString('year=2024', $index->cards[0]->url);
    }

    public function testSortsCardsByTranslatedLabel(): void
    {
        $specialities = $this->createStub(TopListDefinitionInterface::class);
        $specialities->method('key')->willReturn('top_specialities');
        $specialities->method('labelTranslationKey')->willReturn('stats.top_lists.top_specialities.label');
        $specialities->method('descriptionTranslationKey')->willReturn('stats.top_lists.top_specialities.description');
        $specialities->method('icon')->willReturn('tabler:folder-pin');

        $assignments = $this->createStub(TopListDefinitionInterface::class);
        $assignments->method('key')->willReturn('top_assignments');
        $assignments->method('labelTranslationKey')->willReturn('stats.top_lists.top_assignments.label');
        $assignments->method('descriptionTranslationKey')->willReturn('stats.top_lists.top_assignments.description');
        $assignments->method('icon')->willReturn('tabler:archery-arrow');

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id): string => match ($id) {
                'stats.top_lists.top_specialities.label' => 'Zebra',
                'stats.top_lists.top_assignments.label' => 'Alpha',
                default => $id,
            },
        );

        $index = $this->present([$specialities, $assignments], $translator);

        self::assertSame(['top_assignments', 'top_specialities'], array_map(
            static fn (\App\Statistics\UI\Http\Controller\TopListsIndexCardViewModel $card): string => $card->key,
            $index->cards,
        ));
    }

    /**
     * @param list<TopListDefinitionInterface> $definitions
     */
    private function present(array $definitions, ?TranslatorInterface $translator = null): TopListsIndexViewModel
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $routeName, array $params): string => sprintf('%s?%s', $routeName, http_build_query($params)),
        );

        if (!$translator instanceof TranslatorInterface) {
            $translator = $this->createStub(TranslatorInterface::class);
            $translator->method('trans')->willReturnCallback(
                static fn (string $id): string => $id,
            );
        }

        return new TopListsIndexPresenter(
            new TopListDefinitionRegistry($definitions),
            new StatisticsNavigationUrlBuilder($router),
            $translator,
        )->present(new Request(query: ['scope' => 'public', 'period' => 'year', 'year' => '2024']));
    }
}
