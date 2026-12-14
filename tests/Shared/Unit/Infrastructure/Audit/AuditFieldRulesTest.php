<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Audit;

use App\Allocation\Domain\Entity\State;
use App\Shared\Infrastructure\Audit\AuditFieldRules;
use App\Tests\Shared\Doubles\NonAuditedDummy;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuditFieldRulesTest extends TestCase
{
    private AuditFieldRules $rules;

    #[\Override]
    protected function setUp(): void
    {
        $this->rules = new AuditFieldRules();
    }

    #[DataProvider('auditedClasses')]
    public function testIsClassAudited(string $class, bool $expected): void
    {
        $audited = $this->rules->isClassAudited($class);

        self::assertSame($expected, $audited);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function auditedClasses(): iterable
    {
        yield 'user entity' => [User::class, true];
        yield 'state entity' => [State::class, true];
        yield 'class without attribute' => [NonAuditedDummy::class, false];
        yield 'non-existing class' => ['NonExistingClass', false];
    }

    #[DataProvider('automaticMetadataFields')]
    public function testShouldSkipAutomaticMetadataFields(string $field): void
    {
        $skip = $this->rules->shouldSkipField(User::class, $field);

        self::assertTrue($skip);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function automaticMetadataFields(): iterable
    {
        yield 'createdAt' => ['createdAt'];
        yield 'updatedBy' => ['updatedBy'];
    }

    #[DataProvider('sensitiveUserFields')]
    public function testIsSensitiveFieldForUser(string $field, bool $expected): void
    {
        $sensitive = $this->rules->isSensitiveField(User::class, $field);

        self::assertSame($expected, $sensitive);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function sensitiveUserFields(): iterable
    {
        yield 'password' => ['password', true];
        yield 'email' => ['email', false];
    }
}
