<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\UI\Http\Navigation;

use App\Statistics\Application\StatisticsQueryValue;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * The filters of the analysis library.
 */
final readonly class ExplorerLibraryFilter
{
    public const string TAB_ALL = 'all';

    public const string TAB_FAVORITES = 'favorites';

    public const string TAB_MY_VIEWS = 'my_views';

    public const string ORIGIN_ALL = 'all';

    public const string ORIGIN_SYSTEM = 'system';

    public const string ORIGIN_PUBLIC = 'public';

    private function __construct(
        public string $tab,
        public string $origin,
        public ?string $category,
        public ?string $dimension,
        public ?string $chart,
        public ?string $grain,
        public ?string $search,
        public ?string $user,
        public int $page,
    ) {
    }

    /**
     * @template T of string|int|float|bool|null
     *
     * @param InputBag<T> $query
     */
    public static function fromQuery(InputBag $query): self
    {
        return new self(
            StatisticsQueryValue::oneOf($query, ExplorerLibraryQueryKeys::TAB, [self::TAB_ALL, self::TAB_FAVORITES, self::TAB_MY_VIEWS], self::TAB_ALL),
            StatisticsQueryValue::oneOf($query, ExplorerLibraryQueryKeys::ORIGIN, [self::ORIGIN_ALL, self::ORIGIN_SYSTEM, self::ORIGIN_PUBLIC], self::ORIGIN_ALL),
            self::optionalText($query, ExplorerLibraryQueryKeys::CATEGORY),
            self::optionalText($query, ExplorerLibraryQueryKeys::DIMENSION),
            self::optionalText($query, ExplorerLibraryQueryKeys::CHART),
            self::optionalText($query, ExplorerLibraryQueryKeys::GRAIN),
            self::optionalText($query, ExplorerLibraryQueryKeys::SEARCH),
            self::optionalText($query, ExplorerLibraryQueryKeys::USER),
            StatisticsQueryValue::positiveInt($query, ExplorerLibraryQueryKeys::PAGE) ?? 1,
        );
    }

    /**
     * @template T of string|int|float|bool|null
     *
     * @param InputBag<T> $query
     */
    private static function optionalText(InputBag $query, string $key): ?string
    {
        $value = StatisticsQueryValue::text($query, $key);

        return '' === $value ? null : $value;
    }
}
