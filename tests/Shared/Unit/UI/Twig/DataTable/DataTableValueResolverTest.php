<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\DataTable;

use App\Shared\UI\Twig\DataTable\DataTableColumn;
use App\Shared\UI\Twig\DataTable\DataTableValueResolver;
use App\Tests\Shared\Doubles\HospitalLocationValue;
use App\Tests\Shared\Doubles\StringableValue;
use App\Tests\Shared\Doubles\TimestampedRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Uid\Uuid;

final class DataTableValueResolverTest extends TestCase
{
    public function testReadsObjectPropertyWithFallback(): void
    {
        $row = new TimestampedRow(null, new \DateTimeImmutable('2024-01-02 10:00:00'));
        $column = DataTableColumn::fromArray([
            'key' => 'lastChange',
            'property' => 'updatedAt',
            'fallbackProperty' => 'createdAt',
        ]);

        $value = new DataTableValueResolver()->resolve($row, $column);

        self::assertInstanceOf(\DateTimeImmutable::class, $value);
        self::assertSame('2024-01-02', $value->format('Y-m-d'));
    }

    /**
     * @param object|array<string, mixed> $row
     */
    #[DataProvider('readProvider')]
    public function testReadsArrayKeysAndPaths(object|array $row, string $path, mixed $expected): void
    {
        $resolver = new DataTableValueResolver();

        $value = $resolver->read($row, $path);

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{object|array<string, mixed>, string, mixed}>
     */
    public static function readProvider(): iterable
    {
        yield 'array key' => [['hospital' => 'Kiel', 'hospital_public_id' => 'abc'], 'hospital', 'Kiel'];
        yield 'array key with underscores' => [['hospital' => 'Kiel', 'hospital_public_id' => 'abc'], 'hospital_public_id', 'abc'];
        yield 'property path in brackets' => [['name' => 'Kiel'], '[name]', 'Kiel'];
        yield 'missing object property falls back to null' => [new TimestampedRow(null, new \DateTimeImmutable('2024-01-02')), 'missing', null];
    }

    public function testResolveFallsBackWhenTheValueIsEmpty(): void
    {
        $resolver = new DataTableValueResolver();

        $value = $resolver->resolve(['name' => '', 'alt' => 'fallback'], DataTableColumn::fromArray(['key' => 'name', 'fallbackProperty' => 'alt']));

        self::assertSame('fallback', $value);
    }

    public function testResolveWithoutPropertyReturnsNull(): void
    {
        $resolver = new DataTableValueResolver();

        $value = $resolver->resolve(['name' => 'Kiel'], new DataTableColumn('name', 'Name'));

        self::assertNull($value);
    }

    #[DataProvider('scalarProvider')]
    public function testScalarConvertsCellValuesToStrings(mixed $value, ?string $expected): void
    {
        $resolver = new DataTableValueResolver();

        $scalar = $resolver->scalar($value);

        self::assertSame($expected, $scalar);
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function scalarProvider(): iterable
    {
        yield 'uuid' => [Uuid::fromString('6ba7b810-9dad-11d1-80b4-00c04fd430c8'), '6ba7b810-9dad-11d1-80b4-00c04fd430c8'];
        yield 'backed enum' => [HospitalLocationValue::Urban, 'Urban'];
        yield 'null' => [null, null];
        yield 'true' => [true, '1'];
        yield 'false' => [false, '0'];
        yield 'integer' => [12, '12'];
        yield 'stringable' => [new StringableValue('Urban'), 'Urban'];
        yield 'unknown object' => [new \stdClass(), null];
    }

    #[DataProvider('enumValueProvider')]
    public function testEnumValueUnwrapsBackedEnums(mixed $value, mixed $expected): void
    {
        $resolver = new DataTableValueResolver();

        $unwrapped = $resolver->enumValue($value);

        self::assertSame($expected, $unwrapped);
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function enumValueProvider(): iterable
    {
        yield 'backed enum' => [HospitalLocationValue::Urban, 'Urban'];
        yield 'plain value' => ['plain', 'plain'];
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('accessErrorProvider')]
    public function testReadUsesArrayFallbackWhenPropertyAccessThrows(array $row, ?string $expected): void
    {
        $accessor = $this->createStub(PropertyAccessorInterface::class);
        $accessor->method('getValue')->willThrowException(new AccessException('denied'));
        $resolver = new DataTableValueResolver($accessor);

        $value = $resolver->read($row, 'name');

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string}>
     */
    public static function accessErrorProvider(): iterable
    {
        yield 'key present' => [['name' => 'kept'], 'kept'];
        yield 'key missing' => [['other' => 'x'], null];
    }

    public function testBooleanFalseIsAPresentCellValue(): void
    {
        $column = DataTableColumn::fromArray([
            'key' => 'participating',
            'property' => 'participating',
            'fallbackProperty' => 'name',
        ]);

        $value = new DataTableValueResolver()->resolve(
            ['participating' => false, 'name' => 'fallback'],
            $column,
        );

        self::assertFalse($value);
    }
}
