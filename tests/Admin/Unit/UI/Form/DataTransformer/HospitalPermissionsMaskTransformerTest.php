<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\UI\Form\DataTransformer;

use App\Admin\UI\Form\DataTransformer\HospitalPermissionsMaskTransformer;
use App\Allocation\Domain\Enum\HospitalPermission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Turns the stored permission mask into the checkboxes of the grant form and back.
 */
final class HospitalPermissionsMaskTransformerTest extends TestCase
{
    /**
     * @param list<HospitalPermission> $expected
     */
    #[DataProvider('storedMasks')]
    public function testTheStoredMaskBecomesTheCheckedPermissions(?int $mask, array $expected): void
    {
        self::assertSame($expected, new HospitalPermissionsMaskTransformer()->transform($mask));
    }

    /**
     * @return iterable<string, array{?int, list<HospitalPermission>}>
     */
    public static function storedMasks(): iterable
    {
        yield 'new grant' => [null, []];
        yield 'no permission' => [0, []];
        yield 'view and statistics' => [3, [HospitalPermission::View, HospitalPermission::Statistics]];
        yield 'statistics without view' => [2, []];
    }

    /**
     * @param list<mixed>|string|null $submitted
     */
    #[DataProvider('submittedPermissions')]
    public function testTheCheckedPermissionsBecomeANormalizedMask(array|string|null $submitted, int $expected): void
    {
        self::assertSame($expected, new HospitalPermissionsMaskTransformer()->reverseTransform($submitted));
    }

    /**
     * @return iterable<string, array{list<mixed>|string|null, int}>
     */
    public static function submittedPermissions(): iterable
    {
        yield 'nothing submitted' => [null, 0];
        yield 'no list' => ['View', 0];
        yield 'nothing checked' => [[], 0];
        yield 'view and export' => [[HospitalPermission::View, HospitalPermission::Export], 9];
        yield 'statistics adds view' => [[HospitalPermission::Statistics], 3];
        yield 'other values are ignored' => [[HospitalPermission::View, 'Import', 4], 1];
    }
}
