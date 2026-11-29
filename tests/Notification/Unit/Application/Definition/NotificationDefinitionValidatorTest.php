<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Definition;

use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Application\Definition\NotificationDefinitionValidator;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Notification\Domain\Enum\NotificationCategory;
use App\Notification\Domain\Enum\NotificationChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotificationDefinitionValidatorTest extends TestCase
{
    private const array TOAST = [NotificationChannel::InApp, NotificationChannel::Toast];

    #[DataProvider('validDefinitions')]
    public function testAcceptsValidDefinition(NotificationDefinition $definition): void
    {
        $errors = new NotificationDefinitionValidator()->validate($definition);

        self::assertSame([], $errors);
    }

    /**
     * @return iterable<string, array{NotificationDefinition}>
     */
    public static function validDefinitions(): iterable
    {
        yield 'toast by default, email available' => [self::definition(
            defaultChannels: self::TOAST,
            availableChannels: [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Toast],
        )];
        yield 'role-scoped with a role' => [self::definition(accessScope: NotificationAccessScope::Role, requiredRole: 'ROLE_ADMIN')];
        yield 'toast group with a route' => [self::definition(
            defaultChannels: self::TOAST,
            availableChannels: self::TOAST,
            toastGroup: 'test.group',
            toastGroupRoute: 'app_import_index',
        )];
    }

    /**
     * @param list<NotificationChannel> $defaultChannels
     * @param list<NotificationChannel> $availableChannels
     * @param list<NotificationChannel> $mandatoryChannels
     */
    #[DataProvider('invalidDefinitions')]
    public function testRejectsInvalidDefinition(
        string $expectedError,
        string $type = 'test.example',
        array $defaultChannels = [NotificationChannel::InApp],
        array $availableChannels = [NotificationChannel::InApp],
        array $mandatoryChannels = [],
        bool $configurable = true,
        string $deduplicationTtl = 'P7D',
        NotificationAccessScope $accessScope = NotificationAccessScope::None,
        ?string $requiredRole = null,
        ?string $toastGroup = null,
        ?string $toastGroupRoute = null,
    ): void {
        $definition = self::definition($type, $defaultChannels, $availableChannels, $mandatoryChannels, $configurable, $deduplicationTtl, $accessScope, $requiredRole, $toastGroup, $toastGroupRoute);

        $errors = new NotificationDefinitionValidator()->validate($definition);

        self::assertStringContainsString($expectedError, implode(' | ', $errors));
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function invalidDefinitions(): iterable
    {
        yield 'type without dot' => ['expectedError' => 'lowercase dotted identifier', 'type' => 'example'];
        yield 'type with uppercase' => ['expectedError' => 'lowercase dotted identifier', 'type' => 'Import.Finished'];
        yield 'no available channel' => ['expectedError' => 'at least one channel', 'defaultChannels' => [], 'availableChannels' => []];
        yield 'default outside available' => [
            'expectedError' => 'defaultChannels contains "toast", which is not in availableChannels',
            'defaultChannels' => self::TOAST,
        ];
        yield 'mandatory outside available' => [
            'expectedError' => 'mandatoryChannels contains "email", which is not in availableChannels',
            'mandatoryChannels' => [NotificationChannel::Email],
        ];
        yield 'toast available without in-app' => [
            'expectedError' => 'toast is available without in_app',
            'defaultChannels' => [],
            'availableChannels' => [NotificationChannel::Toast],
        ];
        yield 'toast default without in-app' => [
            'expectedError' => 'toast is a default channel without in_app',
            'defaultChannels' => [NotificationChannel::Toast],
            'availableChannels' => self::TOAST,
        ];
        yield 'mandatory toast' => [
            'expectedError' => 'toast is best effort and cannot be mandatory',
            'availableChannels' => self::TOAST,
            'mandatoryChannels' => [NotificationChannel::Toast],
        ];
        yield 'non-configurable without channels' => [
            'expectedError' => 'non-configurable type needs a default or mandatory channel',
            'defaultChannels' => [],
            'configurable' => false,
        ];
        yield 'ttl not iso 8601' => ['expectedError' => 'is not an ISO 8601 duration', 'deduplicationTtl' => '7 days'];
        yield 'ttl equal to reconciliation window' => ['expectedError' => 'must be longer than the reconciliation window', 'deduplicationTtl' => 'PT24H'];
        yield 'ttl shorter than reconciliation window' => ['expectedError' => 'must be longer than the reconciliation window', 'deduplicationTtl' => 'PT1H'];
        yield 'role scope without role' => ['expectedError' => 'role-scoped type needs a requiredRole', 'accessScope' => NotificationAccessScope::Role];
        yield 'role scope with invalid role' => ['expectedError' => 'role-scoped type needs a requiredRole', 'accessScope' => NotificationAccessScope::Role, 'requiredRole' => 'admin'];
        yield 'role outside role scope' => ['expectedError' => 'requiredRole is only allowed for role-scoped types', 'requiredRole' => 'ROLE_ADMIN'];
        yield 'toast group not a dotted identifier' => [
            'expectedError' => 'toastGroup must be a lowercase dotted identifier',
            'defaultChannels' => self::TOAST,
            'availableChannels' => self::TOAST,
            'toastGroup' => 'Group',
        ];
        yield 'toast group without toast channel' => ['expectedError' => 'a toastGroup needs the toast channel', 'toastGroup' => 'test.group'];
        yield 'toast group route without group' => [
            'expectedError' => 'toastGroupRoute is only allowed with a toastGroup',
            'defaultChannels' => self::TOAST,
            'availableChannels' => self::TOAST,
            'toastGroupRoute' => 'app_import_index',
        ];
    }

    /**
     * @param list<NotificationChannel> $defaultChannels
     * @param list<NotificationChannel> $availableChannels
     * @param list<NotificationChannel> $mandatoryChannels
     */
    private static function definition(
        string $type = 'test.example',
        array $defaultChannels = [NotificationChannel::InApp],
        array $availableChannels = [NotificationChannel::InApp],
        array $mandatoryChannels = [],
        bool $configurable = true,
        string $deduplicationTtl = 'P7D',
        NotificationAccessScope $accessScope = NotificationAccessScope::None,
        ?string $requiredRole = null,
        ?string $toastGroup = null,
        ?string $toastGroupRoute = null,
    ): NotificationDefinition {
        return new NotificationDefinition(
            type: $type,
            category: NotificationCategory::Announcements,
            defaultChannels: $defaultChannels,
            availableChannels: $availableChannels,
            configurable: $configurable,
            mandatoryChannels: $mandatoryChannels,
            accessScope: $accessScope,
            deduplicationTtl: $deduplicationTtl,
            requiredRole: $requiredRole,
            toastGroup: $toastGroup,
            toastGroupRoute: $toastGroupRoute,
        );
    }
}
