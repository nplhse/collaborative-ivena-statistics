<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Resolver;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\IndicationKey;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Repository\IndicationRawRepository;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Infrastructure\ImportCreatedById;
use App\Import\Infrastructure\Indication\IndicationCache;
use App\Import\Infrastructure\Resolver\AllocationIndicationResolver;
use App\Import\Infrastructure\Resolver\Strategy\IndicationCreationStrategy;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

final class AllocationIndicationResolverTest extends DatabaseKernelTestCase
{
    public function testWarmLoadsTheCatalogAndApplySetsRawAndNormalizedIndication(): void
    {
        $normalized = $this->normalizedIndication(123, 'Brustschmerz');
        $raw = $this->rawIndication(123, 'Brustschmerz', $normalized);
        $cache = new IndicationCache();
        $resolver = $this->resolver($cache);
        $resolver->warm();
        $dto = new AllocationRowDTO();
        $dto->indicationCode = 123;
        $dto->indication = 'Brustschmerz';
        $allocation = new Allocation();

        $resolver->apply($allocation, $dto);

        self::assertSame($raw->getId(), $allocation->getIndicationRaw()?->getId());
        self::assertSame($normalized->getId(), $allocation->getIndicationNormalized()?->getId());
        self::assertTrue($cache->has(IndicationKey::hashFrom('123', 'Brustschmerz')));
    }

    public function testSetsSecondaryIndicationFromTheCatalogWhenDtoProvidesBoth(): void
    {
        $primaryNormalized = $this->normalizedIndication(123, 'Brustschmerz');
        $primary = $this->rawIndication(123, 'Brustschmerz', $primaryNormalized);
        $secondaryNormalized = $this->normalizedIndication(456, 'Covid');
        $secondary = $this->rawIndication(456, 'Covid', $secondaryNormalized);
        $resolver = $this->resolver(new IndicationCache());
        $resolver->warm();
        $dto = new AllocationRowDTO();
        $dto->indicationCode = 123;
        $dto->indication = 'Brustschmerz';
        $dto->secondaryIndicationCode = 456;
        $dto->secondaryIndication = 'Covid';
        $allocation = new Allocation();

        $resolver->apply($allocation, $dto);

        self::assertSame($primary->getId(), $allocation->getIndicationRaw()?->getId());
        self::assertSame($primaryNormalized->getId(), $allocation->getIndicationNormalized()?->getId());
        self::assertSame($secondary->getId(), $allocation->getSecondaryIndicationRaw()?->getId());
        self::assertSame($secondaryNormalized->getId(), $allocation->getSecondaryIndicationNormalized()?->getId());
    }

    private function resolver(IndicationCache $cache): AllocationIndicationResolver
    {
        $container = self::getContainer();

        return new AllocationIndicationResolver(new IndicationCreationStrategy(
            $container->get(IndicationRawRepository::class),
            $cache,
            $container->get(EntityManagerInterface::class),
            new ImportCreatedById(),
            new MockClock('2026-03-15 10:00:00'),
        ));
    }

    private function normalizedIndication(int $code, string $name): IndicationNormalized
    {
        return IndicationNormalizedFactory::createOne(['code' => $code, 'name' => $name]);
    }

    private function rawIndication(int $code, string $name, IndicationNormalized $normalized): IndicationRaw
    {
        return IndicationRawFactory::createOne([
            'code' => $code,
            'name' => $name,
            'hash' => IndicationKey::hashFrom((string) $code, $name),
            'normalized' => $normalized,
        ]);
    }
}
