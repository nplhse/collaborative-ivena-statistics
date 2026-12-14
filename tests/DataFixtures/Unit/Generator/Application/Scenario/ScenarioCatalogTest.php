<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application\Scenario;

use App\Allocation\Infrastructure\Faker\Provider\MedicalSpecialities;
use App\Allocation\Infrastructure\Faker\Provider\PzcCodes;
use App\DataFixtures\Generator\Application\Scenario\ScenarioCatalog;
use App\DataFixtures\Generator\Application\Scenario\ScenarioDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScenarioCatalogTest extends TestCase
{
    #[DataProvider('scenarios')]
    public function testAScenarioIsListedUnderItsName(string $name, ScenarioDefinition $scenario): void
    {
        self::assertSame($name, $scenario->name);
    }

    #[DataProvider('scenarios')]
    public function testTheIndicationSharesOfAScenarioSumToOne(string $name, ScenarioDefinition $scenario): void
    {
        self::assertEqualsWithDelta(1.0, array_sum($scenario->indications), 0.001);
    }

    #[DataProvider('scenarios')]
    public function testAScenarioUsesPzcCodes(string $name, ScenarioDefinition $scenario): void
    {
        $codes = array_map(static fn (int|string $code): string => str_pad((string) $code, 3, '0', \STR_PAD_LEFT), array_keys($scenario->indications));

        self::assertSame([], array_values(array_diff($codes, array_column(PzcCodes::all(), 'code'))));
    }

    #[DataProvider('scenarios')]
    public function testAScenarioClosesCatalogDepartments(string $name, ScenarioDefinition $scenario): void
    {
        self::assertSame([], array_values(array_diff($scenario->closedDepartments, MedicalSpecialities::unitNames())));
    }

    #[DataProvider('scenarios')]
    public function testTheMinimumDaysAreNotAboveTheMaximum(string $name, ScenarioDefinition $scenario): void
    {
        self::assertLessThanOrEqual($scenario->days[1], $scenario->days[0]);
    }

    #[DataProvider('mciScenarios')]
    public function testOnlyTheMassCasualtyIncidentWritesMciPatients(string $name, bool $mci): void
    {
        self::assertSame($mci, ScenarioCatalog::get($name)->isMci());
    }

    public function testAnUnknownScenarioIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ScenarioCatalog::get('volcano');
    }

    /**
     * @return iterable<string, array{string, ScenarioDefinition}>
     */
    public static function scenarios(): iterable
    {
        foreach (ScenarioCatalog::all() as $name => $scenario) {
            yield $name => [$name, $scenario];
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mciScenarios(): iterable
    {
        yield 'mass casualty incident' => ['mci', true];
        yield 'icy road' => ['icy-road', false];
    }
}
