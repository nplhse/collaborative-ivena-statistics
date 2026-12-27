<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\InfectionAlias;
use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Domain\Entity\OccasionAlias;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Import\Infrastructure\Resolver\Strategy\InfectionReferenceStrategy;
use App\Import\Infrastructure\Resolver\Strategy\OccasionReferenceStrategy;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;

final class OccasionAndInfectionReferenceStrategyTest extends DatabaseKernelTestCase
{
    private OccasionReferenceStrategy $occasions;

    private InfectionReferenceStrategy $infections;

    protected function setUp(): void
    {
        self::bootKernel();

        UserFactory::createOne();
        $this->occasions = self::getContainer()->get(OccasionReferenceStrategy::class);
        $this->infections = self::getContainer()->get(InfectionReferenceStrategy::class);
        $occasion = OccasionFactory::createOne(['name' => 'Aus Altenheim']);
        $infection = InfectionFactory::createOne(['name' => 'MRSA']);
        // An earlier import in the same worker, before the aliases exist.
        $this->occasions->warm();
        $this->infections->warm();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new OccasionAlias($occasion, 'aus Pflegeheim', 'unambiguous_alias', 'admin'));
        $em->persist(new InfectionAlias($infection, 'ITK A', 'unambiguous_alias', 'admin'));
        $em->flush();
        $this->occasions->warm();
        $this->infections->warm();
    }

    #[TestWith(['Aus Altenheim', 'MRSA'])]
    #[TestWith(['aus  PFLEGEHEIM', ' itk a'])]
    public function testNamesAndAliasesAddedSinceTheLastImportResolve(string $occasion, string $infection): void
    {
        foreach ([new Allocation(), new MciCase()] as $case) {
            $this->occasions->apply($case, $occasion);
            $this->infections->apply($case, $infection);

            self::assertSame('Aus Altenheim', $case->getOccasion()?->getName());
            self::assertSame('MRSA', $case->getInfection()?->getName());
        }
    }

    #[TestWith([null])]
    #[TestWith(['Something else'])]
    public function testAnEmptyOrUnknownValueStaysEmpty(?string $value): void
    {
        $allocation = new Allocation();

        $this->occasions->apply($allocation, $value);
        $this->infections->apply($allocation, $value);

        self::assertNull($allocation->getOccasion());
        self::assertNull($allocation->getInfection());
    }
}
