<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\DataTable;

use App\Shared\UI\Twig\DataTable\BadgePalette;
use App\Shared\UI\Twig\DataTable\BadgePresentation;
use App\Tests\Shared\Doubles\HospitalLocationValue;
use App\Tests\Shared\Doubles\StringableValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

final class BadgePaletteTest extends TestCase
{
    public function testResolvesNamedPaletteAndEnumValue(): void
    {
        $view = new BadgePalette()->resolve('hospital_location', HospitalLocationValue::Urban);

        self::assertEquals(new TranslatableMessage('hospital.badge.location.Urban', domain: 'allocation'), $view->label);
        self::assertSame(BadgePresentation::Property, $view->presentation);
        self::assertSame('tabler:building-skyscraper', $view->icon);
        self::assertNull($view->level);
        self::assertTrue($view->isTranslatable());
    }

    public function testUnknownValueFallsBackToSecondaryBadge(): void
    {
        $view = new BadgePalette()->resolve('hospital_location', 'Unknown');

        self::assertSame('Unknown', $view->label);
        self::assertSame('bg-secondary text-secondary-fg', $view->cssClass);
    }

    public function testImportStatusUsesStatusPresentationAndAnimatedDot(): void
    {
        $view = new BadgePalette()->resolve('import_status', 'Running');

        self::assertSame(BadgePresentation::Status, $view->presentation);
        self::assertSame('status status-lime', $view->cssClass);
        self::assertTrue($view->animatedDot);
        self::assertSame('lime', $view->statusColor);
        self::assertEquals(new TranslatableMessage('import.status.label.running', domain: 'import'), $view->label);
    }

    public function testImportTypeCoversEncounterImports(): void
    {
        $view = new BadgePalette()->resolve('import_type', 'Encounter');

        self::assertEquals(new TranslatableMessage('import.type.label.encounter', domain: 'import'), $view->label);
        self::assertSame('status status-teal', $view->cssClass);
    }

    public function testAllocationUrgencyAcceptsIntegerKeys(): void
    {
        $view = new BadgePalette()->resolve('allocation_urgency', 1);

        self::assertEquals(new TranslatableMessage('allocation.urgency.1', domain: 'allocation'), $view->label);
        self::assertSame('badge-urgency-1', $view->cssClass);
    }

    public function testUrgencyCodeBadgeCarriesTheNameAsFullLabel(): void
    {
        $view = new BadgePalette()->resolve('allocation_urgency_code', 2);

        self::assertEquals(new TranslatableMessage('label.urgency.code.inpatient', domain: 'messages'), $view->label);
        self::assertEquals(new TranslatableMessage('label.urgency.inpatient', domain: 'messages'), $view->fullLabel);
        self::assertSame('badge-urgency-2', $view->cssClass);
    }

    #[DataProvider('closureCareLevelProvider')]
    public function testClosureCareLevelUsesAllocationUrgencyColors(string $careLevel, string $expectedClass): void
    {
        $palette = new BadgePalette();

        $view = $palette->resolve('closure_care_level', $careLevel);

        self::assertSame($expectedClass, $view->cssClass);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function closureCareLevelProvider(): iterable
    {
        yield 'emergency' => ['emergency', 'badge-urgency-1-lt'];
        yield 'inpatient' => ['inpatient', 'badge-urgency-2-lt'];
        yield 'outpatient' => ['outpatient', 'badge-urgency-3-lt'];
    }

    #[DataProvider('closureReasonProvider')]
    public function testClosureReasonsUseQuietGrayVariants(string $reason, string $expectedClass): void
    {
        $palette = new BadgePalette();

        $view = $palette->resolve('closure_reason', $reason);

        self::assertSame($expectedClass, $view->cssClass);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function closureReasonProvider(): iterable
    {
        yield 'no bed capacity' => ['no_bed_capacity', 'bg-gray-lt text-gray'];
        yield 'emergency department overload' => ['emergency_department_overload', 'bg-secondary-lt text-secondary'];
        yield 'technical fault' => ['technical_fault', 'bg-dark-lt text-dark'];
        yield 'operating room notice' => ['operating_room_notice', 'bg-gray-dark-lt text-gray-dark'];
        yield 'not specified' => ['not_specified', 'bg-gray-muted-lt text-secondary'];
    }

    public function testStringableValueNormalizesToItsLabel(): void
    {
        $palette = new BadgePalette();

        $view = $palette->resolve('hospital_location', new StringableValue('Urban'));

        self::assertEquals(new TranslatableMessage('hospital.badge.location.Urban', domain: 'allocation'), $view->label);
        self::assertSame(BadgePresentation::Property, $view->presentation);
    }

    #[DataProvider('orderedPropertyProvider')]
    public function testOrderedHospitalPropertiesHaveARisingLevel(string $palette, string $value, int $expectedLevel): void
    {
        $view = new BadgePalette()->resolve($palette, $value);

        self::assertSame(BadgePresentation::Property, $view->presentation);
        self::assertSame($expectedLevel, $view->level);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function orderedPropertyProvider(): iterable
    {
        yield 'basic care' => ['hospital_tier', 'Basic', 1];
        yield 'extended care' => ['hospital_tier', 'Extended', 2];
        yield 'full care' => ['hospital_tier', 'Full', 3];
        yield 'small' => ['hospital_size', 'Small', 1];
        yield 'medium' => ['hospital_size', 'Medium', 2];
        yield 'large' => ['hospital_size', 'Large', 3];
    }

    public function testFalseBecomesAnEmptySecondaryBadge(): void
    {
        $palette = new BadgePalette();

        $view = $palette->resolve('hospital_location', false);

        self::assertSame('', $view->label);
        self::assertSame('bg-secondary text-secondary-fg', $view->cssClass);
    }
}
