<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\UI\Http\Controller\StatisticsFilterDrawerStateFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsFilterDrawerStateFactoryTest extends TestCase
{
    public function testCountsKnownAgeGroupAsActiveFilter(): void
    {
        $state = new StatisticsFilterDrawerStateFactory()->fromRequest(Request::create('/', 'GET', ['age_group' => 'adults']));

        self::assertSame('adults', $state['values']['age_group']);
        self::assertSame(1, $state['activeCount']);
    }

    public function testUnknownAgeGroupIsNoActiveFilter(): void
    {
        $state = new StatisticsFilterDrawerStateFactory()->fromRequest(Request::create('/', 'GET', ['age_group' => '0_18']));

        self::assertSame('', $state['values']['age_group']);
        self::assertSame(0, $state['activeCount']);
    }

    public function testFlagsShowAsOneOrZeroAndUnknownValuesAsNoFilter(): void
    {
        $state = new StatisticsFilterDrawerStateFactory()->fromRequest(Request::create('/', 'GET', [
            'requiresResus' => 'true',
            'isShock' => '0',
            'isCPR' => 'abc',
        ]));

        self::assertSame(['1', '0', ''], [$state['values']['requiresResus'], $state['values']['isShock'], $state['values']['isCPR']]);
        self::assertSame(2, $state['activeCount']);
    }

    public function testValuesThatSetNoFilterAreNotShown(): void
    {
        $state = new StatisticsFilterDrawerStateFactory()->fromRequest(Request::create('/', 'GET', [
            'gender' => '9',
            'urgency' => 'abc',
            'department' => '99999999999',
            'speciality' => '34',
            'infection' => 'none',
        ]));

        self::assertSame(['speciality' => '34', 'infection' => 'none'], array_filter($state['values'], static fn (string $value): bool => '' !== $value));
        self::assertSame(2, $state['activeCount']);
    }
}
