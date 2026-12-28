<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\UI\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The rows of one step on the hospital data removal pages: items of the application by their label, the items of
 * plugins, which have no label in the application, together in one line (#2464).
 */
final class HospitalDataRemovalCountsTemplateTest extends KernelTestCase
{
    public function testPluginItemsShareOneLine(): void
    {
        self::assertSame(
            ['Encounter imports: 2', 'Encounters: 5', 'Records from plugins: 7'],
            $this->lines(['encounter_imports' => 2, 'encounters' => 5, 'ed_visit_visits' => 3, 'ed_visit_matches' => 4]),
        );
    }

    public function testThePluginLineIsShownWithoutRows(): void
    {
        self::assertSame(['Encounters: 0', 'Records from plugins: 0'], $this->lines(['encounters' => 0, 'ed_visit_visits' => 0]));
    }

    public function testAStepWithoutPluginItemsHasNoPluginLine(): void
    {
        self::assertSame(['Allocations: 1,234'], $this->lines(['allocations' => 1234]));
    }

    /**
     * @param array<string, int> $counts
     *
     * @return list<string>
     */
    private function lines(array $counts): array
    {
        $html = self::getContainer()->get(Environment::class)->render('@Allocation/hospitals/data_removal/_counts.html.twig', ['counts' => $counts]);

        return new Crawler($html)->filter('li')->each(static fn (Crawler $line): string => $line->text());
    }
}
