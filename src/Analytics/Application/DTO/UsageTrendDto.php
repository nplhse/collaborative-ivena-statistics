<?php

declare(strict_types=1);

namespace App\Analytics\Application\DTO;

/**
 * Users for the admin usage trend (#1322, #2656), per day, calendar week or calendar month. Per day: DAU, WAU and MAU.
 * Per week: the average DAU and the distinct users of the week (`wau`). Per month: the average DAU and the distinct
 * users of the month (`mau`, not counted yet, #2695). A series that the grouping does not have is null; a null value
 * marks a point that cannot be shown.
 */
final readonly class UsageTrendDto
{
    /**
     * @param list<string>         $labels
     * @param list<int|float|null> $dau    a float for the average of a week or month
     * @param list<int|null>|null  $wau
     * @param list<int|null>|null  $mau
     */
    public function __construct(
        public array $labels,
        public array $dau,
        public ?array $wau,
        public ?array $mau,
    ) {
    }

    /**
     * Whether a monthly value exists for a day before today, i.e. the rolling history has started.
     */
    public function hasMonthlyHistory(): bool
    {
        return [] !== array_filter(\array_slice($this->mau ?? [], 0, -1), static fn (?int $value): bool => null !== $value);
    }

    /**
     * The series of the grouping only, so the chart draws no empty series for the others.
     *
     * @return array{labels: list<string>, dau: list<int|float|null>, wau?: list<int|null>, mau?: list<int|null>}
     */
    public function toChartValue(): array
    {
        $value = ['labels' => $this->labels, 'dau' => $this->dau];
        if (null !== $this->wau) {
            $value['wau'] = $this->wau;
        }

        if (null !== $this->mau) {
            $value['mau'] = $this->mau;
        }

        return $value;
    }
}
