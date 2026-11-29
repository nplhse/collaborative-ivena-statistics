<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Doctrine;

use App\Allocation\Application\Contracts\HospitalLocationWriterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The hospitals are managed entities, so one flush writes their changed locations.
 *
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for HospitalLocationWriterInterface.
 */
#[AsAlias(HospitalLocationWriterInterface::class)]
final readonly class DoctrineHospitalLocationWriter implements HospitalLocationWriterInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function saveLocations(array $hospitals): void
    {
        if ([] === $hospitals) {
            return;
        }

        $this->entityManager->flush();
    }
}
