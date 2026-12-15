<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Application\FreeText\Extraction\CallSignForm;
use App\Allocation\Application\FreeText\Extraction\CallSignOccurrence;
use App\Allocation\Application\FreeText\Extraction\VehicleKey;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\VehicleRegistry;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class VehicleRegistryTest extends KernelTestCase
{
    use Factories;

    /**
     * Keys: MTK|3-83-1, MTK|3-83-1 again, area A|3-83-1, area B|3-83-1, MTK|3-83-1 from a second registry instance.
     * Expected: 3 rows (the coded one, and one per assumed area); the repeat and the second instance get the existing
     * id; the first registry created 3 rows, the second none.
     */
    public function testCreatesOneRowPerSpelling(): void
    {
        self::bootKernel();
        $state = StateFactory::createOne();
        $areaA = (int) DispatchAreaFactory::createOne(['state' => $state])->getId();
        $areaB = (int) DispatchAreaFactory::createOne(['state' => $state])->getId();

        $registry = $this->registry();
        $coded = $registry->idFor($this->key('MTK', $areaA));
        $codedAgain = $registry->idFor($this->key('MTK', $areaB));
        $inA = $registry->idFor($this->key(null, $areaA));
        $inB = $registry->idFor($this->key(null, $areaB));

        $second = $this->registry();
        $codedFromSecond = $second->idFor($this->key('MTK', $areaA));

        self::assertSame($coded, $codedAgain);
        self::assertSame($coded, $codedFromSecond);
        self::assertNotSame($inA, $inB);
        self::assertSame(3, $registry->createdCount());
        self::assertSame(0, $second->createdCount());
        self::assertSame(
            [
                ['region_code' => null, 'dispatch_area_id' => $areaA, 'dispatch_area_basis' => 'assumed', 'type' => 'rtw', 'type_basis' => 'middle_group'],
                ['region_code' => null, 'dispatch_area_id' => $areaB, 'dispatch_area_basis' => 'assumed', 'type' => 'rtw', 'type_basis' => 'middle_group'],
                ['region_code' => 'MTK', 'dispatch_area_id' => null, 'dispatch_area_basis' => null, 'type' => 'rtw', 'type_basis' => 'middle_group'],
            ],
            $this->connection()->fetchAllAssociative('SELECT region_code, dispatch_area_id, dispatch_area_basis, type, type_basis FROM vehicle ORDER BY region_code NULLS FIRST, dispatch_area_id'),
        );
    }

    private function key(?string $regionCode, int $dispatchAreaId): VehicleKey
    {
        return VehicleKey::forOccurrence(new CallSignOccurrence($regionCode, '3-83-1', CallSignForm::FULL, null), $dispatchAreaId);
    }

    private function registry(): VehicleRegistry
    {
        /** @var ClockInterface $clock */
        $clock = self::getContainer()->get(ClockInterface::class);

        return new VehicleRegistry($this->connection(), $clock);
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
