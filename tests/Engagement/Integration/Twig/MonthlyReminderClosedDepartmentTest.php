<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Integration\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

final class MonthlyReminderClosedDepartmentTest extends KernelTestCase
{
    public function testGermanRecipientGetsGermanSeparators(): void
    {
        // 1234 closed-department allocations, 12,5 % share, +25,0 % against the previous month.
        $html = $this->render('de', 1234, 25.0);

        self::assertStringContainsString('1.234', $html);
        self::assertStringContainsString("12,5\u{00A0}%", $html);
        self::assertStringContainsString("+25,0\u{00A0}%", $html);
    }

    public function testEnglishRecipientGetsEnglishSeparators(): void
    {
        $html = $this->render('en', 1234, -25.0);

        self::assertStringContainsString('1,234', $html);
        self::assertStringContainsString('12.5%', $html);
        self::assertStringContainsString('-25.0%', $html);
    }

    #[DataProvider('provideChangesThatRoundToZero')]
    public function testChangeThatRoundsToZeroIsNeutralWithoutSign(float $momPercent): void
    {
        $html = $this->render('de', 1234, $momPercent);

        self::assertStringContainsString("<span style=\"color:#667382;\">0,0\u{00A0}%</span>", $html);
        self::assertStringNotContainsString('+0,0', $html);
        self::assertStringNotContainsString('-0,0', $html);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function provideChangesThatRoundToZero(): iterable
    {
        yield 'zero' => [0.0];
        yield 'just above zero' => [0.04];
        yield 'just below zero' => [-0.04];
    }

    public function testMonthWithoutClosedDepartmentAllocationsSaysSo(): void
    {
        $html = $this->render('de', 0, null);

        self::assertStringContainsString('Keine in diesem Monat.', $html);
        self::assertStringNotContainsString('zum Vormonat', $html);
    }

    private function render(string $locale, int $count, ?float $momPercent): string
    {
        self::bootKernel();
        $container = self::getContainer();
        $switcher = $container->get(LocaleSwitcher::class);
        self::assertInstanceOf(LocaleSwitcher::class, $switcher);
        $twig = $container->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);

        return $switcher->runWithLocale($locale, static fn (): string => $twig->render('@Engagement/email/_monthly_reminder_closed_department.html.twig', [
            'content' => [
                'closedDepartmentCount' => $count,
                'closedDepartmentSharePercent' => 12.5,
                'closedDepartmentMomPercent' => $momPercent,
                'reportUrl' => 'https://example.test/statistics/reports/monthly',
                'periodUnit' => 'month',
            ],
            'muted' => '#667382',
            'border' => '#e6e7e9',
            'fgHeading' => '#232b42',
            'link' => '#206bc4',
        ]));
    }
}
