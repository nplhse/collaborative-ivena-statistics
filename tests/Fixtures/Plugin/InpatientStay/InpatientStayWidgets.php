<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\FigureResult;
use App\Statistics\Contract\Widget\StatisticResult;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The statistics widgets of the test plugin (#2844): a KPI from encounter data (`OwnHospitals`) and a statistics card
 * from allocations (`Shared`; encounter data must not use this policy).
 */
final readonly class InpatientStayWidgets implements StatisticsWidgetProviderInterface
{
    public const string MEAN_LENGTH_OF_STAY = 'inpatient_stay.mean_length_of_stay';

    public const string AGE = 'inpatient_stay.age';

    private const string DOMAIN = 'inpatient_stay_test';

    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public static function pluginKey(): string
    {
        return InpatientStayTestBundle::pluginKey();
    }

    #[\Override]
    public static function widgets(): array
    {
        return [
            new StatisticsWidget(
                key: self::MEAN_LENGTH_OF_STAY,
                label: new TranslatableMessage('inpatient_stay_test.widget.mean_length_of_stay', domain: self::DOMAIN),
                form: WidgetForm::Figure,
                policy: StatisticsPolicy::OwnHospitals,
                unit: new TranslatableMessage('inpatient_stay_test.widget.days', domain: self::DOMAIN),
            ),
            new StatisticsWidget(
                key: self::AGE,
                label: new TranslatableMessage('inpatient_stay_test.widget.age', domain: self::DOMAIN),
                form: WidgetForm::Statistic,
                policy: StatisticsPolicy::Shared,
                unit: new TranslatableMessage('inpatient_stay_test.widget.years', domain: self::DOMAIN),
                template: '@InpatientStayTest/widget_age.html.twig',
            ),
        ];
    }

    #[\Override]
    public function result(string $widgetKey, WidgetQuery $query): ?WidgetResultInterface
    {
        return match ($widgetKey) {
            self::MEAN_LENGTH_OF_STAY => $this->meanLengthOfStay($query),
            self::AGE => $this->age($query),
            default => null,
        };
    }

    private function meanLengthOfStay(WidgetQuery $query): ?FigureResult
    {
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT hospital_id, COUNT(*) AS stays, SUM(EXTRACT(EPOCH FROM discharged_at - admitted_at) / 86400) AS days
            FROM test_inpatient_stay
            WHERE hospital_id IN (:hospitals) AND discharged_at IS NOT NULL
              AND (CAST(:from AS timestamp) IS NULL OR admitted_at >= :from)
              AND (CAST(:to AS timestamp) IS NULL OR admitted_at < :to)
            GROUP BY hospital_id
            SQL, $this->parameters($query), $this->types());
        if ([] === $rows) {
            return null;
        }

        $stays = array_map(intval(...), array_column($rows, 'stays', 'hospital_id'));

        return new FigureResult(array_sum(array_map(floatval(...), array_column($rows, 'days'))) / array_sum($stays), $stays);
    }

    private function age(WidgetQuery $query): StatisticResult
    {
        $condition = <<<'SQL'
            (CAST(:from AS timestamp) IS NULL OR created_at >= :from) AND (CAST(:to AS timestamp) IS NULL OR created_at < :to)
            SQL;
        $scope = $condition;
        if (null !== $query->hospitalIds) {
            $scope .= ' AND hospital_id IN (:hospitals)';
        }
        if (null !== $query->dispatchAreaId) {
            $scope .= ' AND dispatch_area_id = :dispatchArea';
        }

        /** @var array{q1: string|null, median: string|null, q3: string|null} $quartiles */
        $quartiles = $this->connection->fetchAssociative(<<<SQL
            SELECT percentile_cont(0.25) WITHIN GROUP (ORDER BY age) AS q1,
                   percentile_cont(0.5) WITHIN GROUP (ORDER BY age) AS median,
                   percentile_cont(0.75) WITHIN GROUP (ORDER BY age) AS q3
            FROM allocation WHERE {$scope}
            SQL, $this->parameters($query), $this->types());

        return new StatisticResult(
            null === $quartiles['median'] ? null : (float) $quartiles['median'],
            null === $quartiles['q1'] ? null : (float) $quartiles['q1'],
            null === $quartiles['q3'] ? null : (float) $quartiles['q3'],
            $this->allocationsByHospital($scope, $query),
            allObservationsByHospital: $this->allocationsByHospital($condition, $query),
        );
    }

    /**
     * @return array<int, int>
     */
    private function allocationsByHospital(string $condition, WidgetQuery $query): array
    {
        return array_map(intval(...), $this->connection->fetchAllKeyValue(
            "SELECT hospital_id, COUNT(*) FROM allocation WHERE {$condition} GROUP BY hospital_id",
            $this->parameters($query),
            $this->types(),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function parameters(WidgetQuery $query): array
    {
        return ['hospitals' => $query->hospitalIds ?? [], 'dispatchArea' => $query->dispatchAreaId, 'from' => $query->from, 'to' => $query->toExclusive];
    }

    /**
     * @return array<string, ArrayParameterType|string>
     */
    private function types(): array
    {
        return ['hospitals' => ArrayParameterType::INTEGER, 'dispatchArea' => Types::INTEGER, 'from' => Types::DATETIME_IMMUTABLE, 'to' => Types::DATETIME_IMMUTABLE];
    }
}
