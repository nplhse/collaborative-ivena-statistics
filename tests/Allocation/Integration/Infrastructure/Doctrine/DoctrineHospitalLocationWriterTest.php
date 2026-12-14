<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Doctrine;

use App\Allocation\Application\Contracts\HospitalLocationWriterInterface;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Doctrine\DoctrineHospitalLocationWriter;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Tests\Allocation\Contract\HospitalLocationWriterContract;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[CoversClass(DoctrineHospitalLocationWriter::class)]
#[ResetDatabase]
final class DoctrineHospitalLocationWriterTest extends KernelTestCase
{
    use HospitalLocationWriterContract;

    use Factories;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[\Override]
    protected function writer(): HospitalLocationWriterInterface
    {
        return self::getContainer()->get(HospitalLocationWriterInterface::class);
    }

    #[\Override]
    protected function hospital(string $name, float $latitude, float $longitude, string $city): Hospital
    {
        $state = StateFactory::findOrCreate(['name' => 'Hessen']);
        $hospital = HospitalFactory::createOne([
            'name' => $name,
            'owner' => null,
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]);
        $hospital->getAddress()->setCity($city);
        \Zenstruck\Foundry\Persistence\save($hospital);

        return $hospital;
    }

    #[\Override]
    protected function storedLocation(Hospital $hospital): ?array
    {
        /** @var array{latitude: float|string|null, longitude: float|string|null, address_city: string}|false $row */
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT latitude, longitude, address_city FROM hospital WHERE id = :id',
            ['id' => $hospital->getId()],
        );

        return false === $row ? null : [
            null === $row['latitude'] ? null : (float) $row['latitude'],
            null === $row['longitude'] ? null : (float) $row['longitude'],
            $row['address_city'],
        ];
    }
}
