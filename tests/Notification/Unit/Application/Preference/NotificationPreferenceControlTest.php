<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Preference;

use App\Notification\Application\Preference\NotificationPreferenceControl;
use App\Notification\Application\Preference\NotificationPreferenceControlKind;
use App\Notification\Domain\Enum\NotificationChannel;
use App\Notification\Domain\Enum\NotificationPreferenceScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotificationPreferenceControlTest extends TestCase
{
    public function testFieldNameReplacesTheDotsOfTheType(): void
    {
        $control = $this->control(NotificationPreferenceScope::Type, 'import.batch_finished', NotificationChannel::Email);

        $fieldName = $control->fieldName();

        self::assertSame('type-import-batch_finished-email', $fieldName);
    }

    #[DataProvider('checkedStates')]
    public function testIsChecked(NotificationPreferenceControl $control, bool $expected): void
    {
        self::assertSame($expected, $control->isChecked());
    }

    /**
     * @return iterable<string, array{NotificationPreferenceControl, bool}>
     */
    public static function checkedStates(): iterable
    {
        yield 'override beats inherited' => [self::control(override: false, inherited: true), false];
        yield 'inherited without override' => [self::control(inherited: true), true];
        yield 'neither override nor inherited' => [self::control(), false];
        yield 'mandatory is always checked' => [self::control(kind: NotificationPreferenceControlKind::Mandatory, override: false), true];
        yield 'unavailable is never checked' => [self::control(kind: NotificationPreferenceControlKind::Unavailable, override: true), false];
        yield 'fixed shows its default' => [self::control(kind: NotificationPreferenceControlKind::Fixed, inherited: true), true];
    }

    #[DataProvider('mixedStates')]
    public function testIsMixed(NotificationPreferenceControl $control, bool $expected): void
    {
        self::assertSame($expected, $control->isMixed());
    }

    /**
     * @return iterable<string, array{NotificationPreferenceControl, bool}>
     */
    public static function mixedStates(): iterable
    {
        yield 'configurable category whose types differ' => [self::control(NotificationPreferenceScope::Category, typesDiffer: true), true];
        yield 'differing defaults alone' => [self::control(NotificationPreferenceScope::Category), false];
        yield 'mandatory control' => [self::control(kind: NotificationPreferenceControlKind::Mandatory, typesDiffer: true), false];
    }

    private static function control(
        NotificationPreferenceScope $scope = NotificationPreferenceScope::Type,
        string $key = 'imports',
        NotificationChannel $channel = NotificationChannel::InApp,
        NotificationPreferenceControlKind $kind = NotificationPreferenceControlKind::Configurable,
        ?bool $override = null,
        ?bool $inherited = null,
        bool $typesDiffer = false,
    ): NotificationPreferenceControl {
        return new NotificationPreferenceControl($scope, $key, $channel, $kind, $override, $inherited, typesDiffer: $typesDiffer);
    }
}
