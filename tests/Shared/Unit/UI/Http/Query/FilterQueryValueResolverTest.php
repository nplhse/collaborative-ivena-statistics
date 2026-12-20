<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Http\Query;

use App\Shared\UI\Http\Query\FilterQueryValueResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

final class FilterQueryValueResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, string>, int, ?int, string}>
     */
    public static function queries(): iterable
    {
        yield 'valid values are kept' => [['page' => '3', 'flag' => '0', 'sort' => 'name'], 3, 0, 'name'];
        yield 'no query gives the defaults' => [[], 1, null, 'date'];
        yield 'a type error drops only that value' => [['page' => 'abc', 'flag' => '1'], 1, 1, 'date'];
        yield 'a violated constraint drops only that value' => [['page' => '0', 'flag' => '2', 'sort' => 'name'], 1, null, 'name'];
        yield 'an unknown choice falls back to the default' => [['sort' => 'secret'], 1, null, 'date'];
        yield 'unknown keys are ignored' => [['page' => '2', 'other' => 'x'], 2, null, 'date'];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('queries')]
    public function testInvalidValuesAreDroppedSilently(array $query, int $page, ?int $flag, string $sort): void
    {
        $dto = $this->resolve($query);

        self::assertSame($page, $dto->page);
        self::assertSame($flag, $dto->flag);
        self::assertSame($sort, $dto->sort);
    }

    public function testAnArrayWhereAScalarIsExpectedIsDropped(): void
    {
        $request = new Request(['page' => ['x' => '2'], 'flag' => '1']);

        $dto = $this->resolveRequest($request);

        self::assertSame(1, $dto->page);
        self::assertSame(1, $dto->flag);
    }

    /**
     * @param array<string, string> $query
     */
    private function resolve(array $query): FilterQueryTestDto
    {
        return $this->resolveRequest(new Request($query));
    }

    private function resolveRequest(Request $request): FilterQueryTestDto
    {
        $resolver = new FilterQueryValueResolver(
            new Serializer([new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor())]),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
        );

        $values = [...$resolver->resolve($request, new ArgumentMetadata('query', FilterQueryTestDto::class, false, false, null))];
        self::assertCount(1, $values);
        self::assertInstanceOf(FilterQueryTestDto::class, $values[0]);

        return $values[0];
    }
}

final readonly class FilterQueryTestDto
{
    public function __construct(
        #[Assert\GreaterThan(0)]
        public int $page = 1,
        #[Assert\Choice(choices: [0, 1])]
        public ?int $flag = null,
        #[Assert\Choice(choices: ['date', 'name'])]
        public string $sort = 'date',
    ) {
    }
}
