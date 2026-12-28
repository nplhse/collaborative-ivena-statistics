<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * #2998: the filters follow the language of the page and name the rounding limits in words.
 */
final class NumberFormatExtensionTest extends KernelTestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(LocaleSwitcher::class)->reset();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function filters(): iterable
    {
        yield 'German share' => ['de', '{{ 55.55|format_share }}', "55,6\u{00A0}%"];
        yield 'German limit in words' => ['de', '{{ 0.04|format_share }}', "unter 0,1\u{00A0}%"];
        yield 'English limit in words' => ['en', '{{ 99.96|format_share }}', 'more than 99.9%'];
        yield 'German short limit' => ['de', '{{ 0.04|format_share(short: true) }}', "&lt;\u{00A0}0,1\u{00A0}%"]; // escaped as text in HTML
        yield 'German count' => ['de', '{{ 20000|format_count }}', '20.000'];
        yield 'English factor' => ['en', '{{ 0.93958866969248|format_factor }}', '0.9×'];
    }

    #[DataProvider('filters')]
    public function testTheFilter(string $locale, string $template, string $expected): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);
        $twig = self::getContainer()->get(Environment::class);

        self::assertSame($expected, $twig->createTemplate($template)->render());
    }
}
