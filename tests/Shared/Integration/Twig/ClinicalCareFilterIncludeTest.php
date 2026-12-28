<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The clinical filters of the drawers (#3001): each select has its own id and a label that points to it, also when
 * the caller has a variable `id`, as FilterDrawer has.
 */
final class ClinicalCareFilterIncludeTest extends KernelTestCase
{
    public function testEachSelectHasItsOwnIdAndALabelEvenWhenTheCallerHasAnId(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);

        $html = $twig->render('@Shared/_includes/_clinical_care_filter_checkboxes.html.twig', [
            'id' => 'statistics-filters-drawer',
            'values' => ['infection' => '', 'isInfectious' => null],
            'infections' => [],
        ]);

        $crawler = new Crawler($html);
        $selects = $crawler->filter('select');
        self::assertCount(8, $selects);

        $ids = $selects->each(static fn (Crawler $select): string => (string) $select->attr('id'));
        self::assertNotContains('statistics-filters-drawer', $ids);
        self::assertSame($ids, array_values(array_unique($ids)));
        foreach ($ids as $id) {
            self::assertCount(1, $crawler->filter(\sprintf('label[for="%s"]', $id)), $id);
        }
    }
}
