<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Preference;

use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Preference\NotificationPreferenceChange;
use App\Notification\Application\Preference\NotificationPreferenceOverrides;
use App\Notification\Application\Preference\NotificationPreferenceSet;
use App\Notification\Domain\Enum\NotificationChannel;
use App\Notification\Domain\Enum\NotificationPreferenceScope;
use App\Tests\Support\Notification\Type\FixedTestNotification;
use App\Tests\Support\Notification\Type\ToastTestNotification;
use PHPUnit\Framework\TestCase;

final class NotificationPreferenceSetTest extends TestCase
{
    public function testSplitsTheOverridesOfADefinitionIntoTypeAndCategory(): void
    {
        $set = NotificationPreferenceSet::fromOverrides([
            new NotificationPreferenceChange(NotificationPreferenceScope::Category, 'announcements', NotificationChannel::InApp, false),
            new NotificationPreferenceChange(NotificationPreferenceScope::Type, 'test.toast', NotificationChannel::Toast, true),
            new NotificationPreferenceChange(NotificationPreferenceScope::Type, 'test.toast', NotificationChannel::InApp, null),
            new NotificationPreferenceChange(NotificationPreferenceScope::Category, 'imports', NotificationChannel::Toast, false),
        ]);

        $overrides = $set->forDefinition($this->definition(ToastTestNotification::class));

        self::assertSame(
            ['category in_app' => false, 'category toast' => null, 'type toast' => true, 'type in_app' => null],
            $this->summary($overrides),
            'other categories do not apply; changes without a value are no overrides',
        );
    }

    public function testGetReturnsTheStoredValueEvenForNonConfigurableTypes(): void
    {
        $set = NotificationPreferenceSet::fromOverrides([
            new NotificationPreferenceChange(NotificationPreferenceScope::Type, 'test.fixed', NotificationChannel::InApp, false),
        ]);

        $value = $set->get(NotificationPreferenceScope::Type, 'test.fixed', NotificationChannel::InApp);

        self::assertFalse($value);
    }

    public function testGetReturnsNullWithoutAStoredValue(): void
    {
        $set = NotificationPreferenceSet::fromOverrides([]);

        $value = $set->get(NotificationPreferenceScope::Type, 'test.fixed', NotificationChannel::InApp);

        self::assertNull($value);
    }

    public function testNonConfigurableDefinitionsGetNoOverrides(): void
    {
        $set = NotificationPreferenceSet::fromOverrides([
            new NotificationPreferenceChange(NotificationPreferenceScope::Type, 'test.fixed', NotificationChannel::InApp, false),
        ]);

        $overrides = $set->forDefinition($this->definition(FixedTestNotification::class));

        self::assertNull($overrides->forType(NotificationChannel::InApp));
    }

    /**
     * @return array<string, bool|null>
     */
    private function summary(NotificationPreferenceOverrides $overrides): array
    {
        return [
            'category in_app' => $overrides->forCategory(NotificationChannel::InApp),
            'category toast' => $overrides->forCategory(NotificationChannel::Toast),
            'type toast' => $overrides->forType(NotificationChannel::Toast),
            'type in_app' => $overrides->forType(NotificationChannel::InApp),
        ];
    }

    /**
     * @param class-string $class
     */
    private function definition(string $class): NotificationDefinition
    {
        $definition = NotificationRegistry::readDefinition($class);
        self::assertNotNull($definition);

        return $definition;
    }
}
