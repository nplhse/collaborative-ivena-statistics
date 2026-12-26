<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentDistributionRow;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

final class ClosedDepartmentFeatureProgressTemplateTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(LocaleSwitcher::class)->reset();
        }

        parent::tearDown();
    }

    /**
     * Without a difference no delta is shown, so the regular share would only be visible in the bar.
     */
    public function testTheRegularShareIsAvailableAsTextWithoutADifference(): void
    {
        self::assertStringContainsString('Regular: 37.0%', $this->figures(regularPercent: 37.0, deltaPp: 0.0));
    }

    public function testAHiddenRegularShareIsNotMentioned(): void
    {
        self::assertStringNotContainsString('Regular', $this->figures(regularPercent: null, deltaPp: null));
    }

    private function figures(?float $regularPercent, ?float $deltaPp): string
    {
        self::bootKernel();
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('en');

        $html = self::getContainer()->get(Environment::class)->render('@Statistics/closed_department_assignments/_feature_progress.html.twig', [
            'rows' => [new ClosedDepartmentDistributionRow('stats.overview.gender.male', 37, 37.0, regularPercent: $regularPercent, deltaPp: $deltaPp)],
        ]);

        return new Crawler($html)->filter('.closed-department-feature-list__figures')->text();
    }
}
