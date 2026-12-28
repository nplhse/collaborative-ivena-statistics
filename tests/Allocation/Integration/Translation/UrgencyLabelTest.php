<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Translation;

use App\Allocation\Domain\Enum\AllocationUrgency;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The code is the main label of an urgency level, the name follows it (#3003).
 */
final class UrgencyLabelTest extends KernelTestCase
{
    #[DataProvider('labelProvider')]
    public function testCodeComesBeforeTheName(AllocationUrgency $urgency, string $locale, string $code, string $label): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);

        self::assertSame($code, $translator->trans($urgency->codeLabel(), [], 'messages', $locale));
        self::assertSame($label, $translator->trans($urgency->label(), [], 'messages', $locale));
    }

    /**
     * @return iterable<string, array{AllocationUrgency, string, string, string}>
     */
    public static function labelProvider(): iterable
    {
        yield 'emergency, German' => [AllocationUrgency::EMERGENCY, 'de', 'SK1', 'SK1 (Notfallversorgung)'];
        yield 'inpatient, German' => [AllocationUrgency::INPATIENT, 'de', 'SK2', 'SK2 (Stationäre Versorgung)'];
        yield 'outpatient, German' => [AllocationUrgency::OUTPATIENT, 'de', 'SK3', 'SK3 (Ambulante Versorgung)'];
        yield 'emergency, English' => [AllocationUrgency::EMERGENCY, 'en', 'SC1', 'SC1 (Emergency care)'];
        yield 'inpatient, English' => [AllocationUrgency::INPATIENT, 'en', 'SC2', 'SC2 (Inpatient care)'];
        yield 'outpatient, English' => [AllocationUrgency::OUTPATIENT, 'en', 'SC3', 'SC3 (Outpatient care)'];
    }
}
