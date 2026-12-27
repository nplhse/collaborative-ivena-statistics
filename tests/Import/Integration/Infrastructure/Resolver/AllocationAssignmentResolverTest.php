<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Resolver;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\AssignmentAlias;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Application\Exception\ReferenceNotFoundException;
use App\Import\Infrastructure\Resolver\AllocationAssignmentResolver;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;

final class AllocationAssignmentResolverTest extends DatabaseKernelTestCase
{
    private AllocationAssignmentResolver $resolver;

    private AssignmentAlias $alias;

    protected function setUp(): void
    {
        self::bootKernel();

        UserFactory::createOne();
        $this->alias = new AssignmentAlias(AssignmentFactory::createOne(['name' => 'RD']), 'Notarzt / RD', 'unambiguous_alias', 'admin');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($this->alias);
        $em->flush();

        $this->resolver = self::getContainer()->get(AllocationAssignmentResolver::class);
        $this->resolver->warm();
    }

    #[TestWith(['RD'])]
    #[TestWith(['Notarzt / RD'])]
    #[TestWith([' notarzt  / rd'])]
    public function testResolvesTheNameAndItsAlias(string $value): void
    {
        self::assertSame('RD', $this->resolve($value)->getAssignment()?->getName());
    }

    public function testADeletedAliasNoLongerResolvesInTheNextImport(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->remove($this->alias);
        $em->flush();
        $this->resolver->warm();

        $this->expectException(ReferenceNotFoundException::class);

        $this->resolve('Notarzt / RD');
    }

    private function resolve(string $value): Allocation
    {
        $allocation = new Allocation();
        $dto = new AllocationRowDTO();
        $dto->assignment = $value;
        $this->resolver->apply($allocation, $dto);

        return $allocation;
    }
}
