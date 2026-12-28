<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Repository;

use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\Domain\Enum\VehicleTypeBasis;
use App\Allocation\Infrastructure\Repository\VehicleRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(VehicleRepository::class)]
final class VehicleRepositoryTest extends DatabaseKernelTestCase
{
    public function testFindsSpellingsByIdAndTheAliasesOfASpelling(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $now = new \DateTimeImmutable('2026-12-18 10:00');
        $canonical = new Vehicle('RTW 1/83-1', VehicleType::RTW, VehicleTypeBasis::PREFIX, $now);
        $alias = new Vehicle('RTW 1-83-1', VehicleType::RTW, VehicleTypeBasis::PREFIX, $now);
        $other = new Vehicle('NEF 1/82-1', VehicleType::NEF, VehicleTypeBasis::PREFIX, $now);
        $alias->linkAsAliasOf($canonical, $now);
        $em->persist($canonical);
        $em->persist($alias);
        $em->persist($other);
        $em->flush();
        $lookup = self::getContainer()->get(VehicleRepository::class);

        self::assertSame($canonical, $lookup->findById((int) $canonical->getId()));
        self::assertSame([], $lookup->findByIds([]));
        self::assertCount(2, $lookup->findByIds([(int) $canonical->getId(), (int) $other->getId()]));
        self::assertSame([$alias], $lookup->findAliasesOf($canonical));
        self::assertSame([], $lookup->findAliasesOf($other));
    }
}
