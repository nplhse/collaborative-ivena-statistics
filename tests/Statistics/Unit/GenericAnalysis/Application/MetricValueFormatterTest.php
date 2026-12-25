<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Application;

use App\Statistics\GenericAnalysis\Application\MetricValueFormatter;
use App\Statistics\GenericAnalysis\Registry\MetricRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Translator;

final class MetricValueFormatterTest extends TestCase
{
    public function testFormatsPercentMinutesAndDecimal(): void
    {
        $formatter = new MetricValueFormatter(new MetricRegistry(), new Translator('de'));
        $registry = new MetricRegistry();

        self::assertSame("8,4\u{00A0}%", $formatter->format($registry->get('percent_of_total'), 8.4));
        self::assertSame("8,4\u{00A0}%", $formatter->format($registry->get('resus_rate'), 8.4));
        self::assertSame('18 min', $formatter->format($registry->get('median_transport_time'), 18));
        self::assertSame('17,3 min', $formatter->format($registry->get('median_transport_time'), 17.3));
        self::assertSame('17,3 min', $formatter->format($registry->get('mean_transport_time'), 17.3));
        self::assertSame('123', $formatter->format($registry->get('count'), 123));
        self::assertSame("12\u{00A0}%", $formatter->format($registry->get('percent_of_total'), 12.0));
    }

    /**
     * Separators and the percent sign follow the reader's locale (#2003, #3173): same digits, same rounding.
     */
    public function testSeparatorsFollowTheLocale(): void
    {
        $registry = new MetricRegistry();
        $german = new MetricValueFormatter($registry, new Translator('de'));
        $english = new MetricValueFormatter($registry, new Translator('en'));

        self::assertSame('1.234', $german->format($registry->get('count'), 1234));
        self::assertSame('1,234', $english->format($registry->get('count'), 1234));
        self::assertSame('17,3 min', $german->format($registry->get('mean_transport_time'), 17.3));
        self::assertSame('17.3 min', $english->format($registry->get('mean_transport_time'), 17.3));
        self::assertSame("8,4\u{00A0}%", $german->format($registry->get('percent_of_total'), 8.4));
        self::assertSame('8.4%', $english->format($registry->get('percent_of_total'), 8.4));
        self::assertSame('1.234,5', $german->formatMany(['unregistered' => 1234.5])['unregistered']);
        self::assertSame('1,234.5', $english->formatMany(['unregistered' => 1234.5])['unregistered']);
    }
}
