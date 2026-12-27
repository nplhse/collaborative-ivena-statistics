<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Integration\Twig;

use App\Statistics\Application\Insights\HospitalInsight;
use App\Statistics\Application\Insights\HospitalInsightTrend;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

final class MonthlyReminderInsightsTest extends KernelTestCase
{
    /**
     * The arrow shows the direction, its colour the rating (#3298).
     */
    #[DataProvider('provideArrowColourFollowsTheRatingCases')]
    public function testArrowColourFollowsTheRating(HospitalInsightTrend $trend, ?bool $favourable, string $expected): void
    {
        $html = self::getContainer()->get(Environment::class)->render('@Engagement/email/_monthly_reminder_insights.html.twig', [
            'content' => ['insights' => [new HospitalInsight('Title', 'Body', $trend, favourable: $favourable)]],
        ]);

        self::assertStringContainsString($expected, $html);
    }

    /**
     * @return iterable<string, array{HospitalInsightTrend, ?bool, string}>
     */
    public static function provideArrowColourFollowsTheRatingCases(): iterable
    {
        yield 'up without a rating is grey' => [HospitalInsightTrend::Up, null, 'color:#667382;font-size:16px;">▲'];
        yield 'up and favourable is green' => [HospitalInsightTrend::Up, true, 'color:#2fb344;font-size:16px;">▲'];
        yield 'down and unfavourable is red' => [HospitalInsightTrend::Down, false, 'color:#d63939;font-size:16px;">▼'];
    }
}
