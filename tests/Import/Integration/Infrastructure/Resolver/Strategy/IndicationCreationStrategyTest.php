<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Domain\IndicationKey;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Repository\IndicationRawRepository;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Application\DTO\MciCaseRowDTO;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\ImportCreatedById;
use App\Import\Infrastructure\Indication\IndicationCache;
use App\Import\Infrastructure\Resolver\Strategy\IndicationCreationStrategy;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

final class IndicationCreationStrategyTest extends DatabaseKernelTestCase
{
    public function testSetsRawAndNormalizedIndicationOfAnMciCaseFromTheCatalog(): void
    {
        $normalized = $this->normalizedIndication(123, 'Brustschmerz');
        $raw = $this->rawIndication(123, 'Brustschmerz', $normalized);
        $strategy = $this->warmedStrategy();
        $dto = new MciCaseRowDTO();
        $dto->indicationCode = 123;
        $dto->indication = 'Brustschmerz';
        $mciCase = new MciCase();

        $strategy->apply($mciCase, $dto);

        self::assertSame($raw->getId(), $mciCase->getIndicationRaw()?->getId());
        self::assertSame($normalized->getId(), $mciCase->getIndicationNormalized()?->getId());
        $this->assertIndicationRawRows(1);
    }

    public function testSkipsWhenIndicationCodeOrTextMissing(): void
    {
        $strategy = $this->warmedStrategy($this->createdByUser());
        $allocation = new Allocation();

        $strategy->apply($allocation, new AllocationRowDTO());

        self::assertNull($allocation->getIndicationRaw());
        $this->assertIndicationRawRows(0);
    }

    public function testSkipsSecondaryWhenOnlySecondaryCodeProvided(): void
    {
        $this->rawIndication(123, 'Brustschmerz', $this->normalizedIndication(123, 'Brustschmerz'));
        $strategy = $this->warmedStrategy($this->createdByUser());
        $dto = $this->allocationDto(secondaryCode: 456, secondaryText: null);
        $allocation = new Allocation();

        $strategy->apply($allocation, $dto);

        self::assertNull($allocation->getSecondaryIndicationRaw());
        $this->assertIndicationRawRows(1);
    }

    public function testSkipsSecondaryWhenSecondaryTextIsWhitespaceOnly(): void
    {
        $this->rawIndication(123, 'Brustschmerz', $this->normalizedIndication(123, 'Brustschmerz'));
        $strategy = $this->warmedStrategy($this->createdByUser());
        $dto = $this->allocationDto(secondaryCode: 456, secondaryText: '   ');
        $allocation = new Allocation();

        $strategy->apply($allocation, $dto);

        self::assertNull($allocation->getSecondaryIndicationRaw());
        $this->assertIndicationRawRows(1);
    }

    public function testPersistsSecondaryIndicationWhenNotInCatalog(): void
    {
        $primary = $this->rawIndication(123, 'Brustschmerz', $this->normalizedIndication(123, 'Brustschmerz'));
        $user = UserFactory::createOne();
        $strategy = $this->warmedStrategy($this->createdByUser($user));
        $dto = $this->allocationDto(secondaryCode: 456, secondaryText: 'Covid');
        $allocation = new Allocation();

        $strategy->apply($allocation, $dto);

        self::assertSame($primary->getId(), $allocation->getIndicationRaw()?->getId());
        $this->assertIndicationRawRows(2);
        $secondary = $this->findRawIndication(456, 'Covid');
        self::assertSame($secondary->getId(), $allocation->getSecondaryIndicationRaw()?->getId());
        self::assertSame($user->getId(), $secondary->getCreatedBy()?->getId());
    }

    public function testDoesNotPersistSecondaryWhenCreatedByIdIsMissing(): void
    {
        $this->rawIndication(123, 'Brustschmerz', null);
        $strategy = $this->warmedStrategy();
        $dto = $this->allocationDto(secondaryCode: 456, secondaryText: 'Covid');
        $allocation = new Allocation();

        $strategy->apply($allocation, $dto);

        self::assertNull($allocation->getSecondaryIndicationRaw());
        $this->assertIndicationRawRows(1);
    }

    public function testDoesNotPersistPrimaryWhenCreatedByIdIsMissing(): void
    {
        $strategy = $this->warmedStrategy();
        $dto = new AllocationRowDTO();
        $dto->indicationCode = 559;
        $dto->indication = 'Hüft-/Schenkelhalsfraktur';
        $allocation = new Allocation();

        $strategy->apply($allocation, $dto);

        self::assertNull($allocation->getIndicationRaw());
        $this->assertIndicationRawRows(0);
    }

    public function testPersistsPrimaryIndicationCreatedByTheImportingUser(): void
    {
        $user = UserFactory::createOne();
        $strategy = $this->warmedStrategy($this->createdByUser($user));
        $dto = new AllocationRowDTO();
        $dto->indicationCode = 559;
        $dto->indication = 'Hüft-/Schenkelhalsfraktur';
        $allocation = new Allocation();

        $strategy->apply($allocation, $dto);

        $this->assertIndicationRawRows(1);
        $raw = $this->findRawIndication(559, 'Hüft-/Schenkelhalsfraktur');
        self::assertSame($raw->getId(), $allocation->getIndicationRaw()?->getId());
        self::assertSame($user->getId(), $raw->getCreatedBy()?->getId());
    }

    public function testKeepsSecondaryNormalizedIndicationAlreadySetOnTheAllocation(): void
    {
        $this->rawIndication(123, 'Brustschmerz', $this->normalizedIndication(123, 'Brustschmerz'));
        $secondary = $this->rawIndication(456, 'Covid', $this->normalizedIndication(456, 'Covid'));
        $preset = $this->normalizedIndication(999, 'Vorbelegt');
        $strategy = $this->warmedStrategy();
        $dto = $this->allocationDto(secondaryCode: 456, secondaryText: 'Covid');
        $allocation = new Allocation();
        $allocation->setSecondaryIndicationNormalized($preset);

        $strategy->apply($allocation, $dto);

        self::assertSame($secondary->getId(), $allocation->getSecondaryIndicationRaw()?->getId());
        self::assertSame($preset->getId(), $allocation->getSecondaryIndicationNormalized()?->getId());
        $this->assertIndicationRawRows(2);
    }

    public function testSetsSecondaryNormalizedIndicationFromTheCatalog(): void
    {
        $this->rawIndication(123, 'Brustschmerz', $this->normalizedIndication(123, 'Brustschmerz'));
        $secondaryNormalized = $this->normalizedIndication(456, 'Covid');
        $this->rawIndication(456, 'Covid', $secondaryNormalized);
        $strategy = $this->warmedStrategy();
        $dto = $this->allocationDto(secondaryCode: 456, secondaryText: 'Covid');
        $allocation = new Allocation();

        $strategy->apply($allocation, $dto);

        self::assertSame($secondaryNormalized->getId(), $allocation->getSecondaryIndicationNormalized()?->getId());
        $this->assertIndicationRawRows(2);
    }

    public function testKeepsPrimaryNormalizedIndicationAlreadySetOnTheAllocation(): void
    {
        $raw = $this->rawIndication(123, 'Brustschmerz', $this->normalizedIndication(123, 'Brustschmerz'));
        $preset = $this->normalizedIndication(999, 'Vorbelegt');
        $strategy = $this->warmedStrategy();
        $dto = $this->allocationDto();
        $allocation = new Allocation();
        $allocation->setIndicationNormalized($preset);

        $strategy->apply($allocation, $dto);

        self::assertSame($raw->getId(), $allocation->getIndicationRaw()?->getId());
        self::assertSame($preset->getId(), $allocation->getIndicationNormalized()?->getId());
        $this->assertIndicationRawRows(1);
    }

    private function warmedStrategy(?ImportCreatedById $createdBy = null): IndicationCreationStrategy
    {
        $container = self::getContainer();
        $strategy = new IndicationCreationStrategy(
            $container->get(IndicationRawRepository::class),
            new IndicationCache(),
            $container->get(EntityManagerInterface::class),
            $createdBy ?? new ImportCreatedById(),
            new MockClock('2026-03-15 10:00:00'),
        );
        $strategy->warm();

        return $strategy;
    }

    private function createdByUser(?User $user = null): ImportCreatedById
    {
        $holder = new ImportCreatedById();
        $holder->captureFrom(new Import()->setCreatedBy($user ?? UserFactory::createOne()));

        return $holder;
    }

    private function allocationDto(?int $secondaryCode = null, ?string $secondaryText = null): AllocationRowDTO
    {
        $dto = new AllocationRowDTO();
        $dto->indicationCode = 123;
        $dto->indication = 'Brustschmerz';
        $dto->secondaryIndicationCode = $secondaryCode;
        $dto->secondaryIndication = $secondaryText;

        return $dto;
    }

    private function normalizedIndication(int $code, string $name): IndicationNormalized
    {
        return IndicationNormalizedFactory::createOne(['code' => $code, 'name' => $name]);
    }

    private function rawIndication(int $code, string $name, ?IndicationNormalized $normalized): IndicationRaw
    {
        return IndicationRawFactory::createOne([
            'code' => $code,
            'name' => $name,
            'hash' => IndicationKey::hashFrom((string) $code, $name),
            'normalized' => $normalized,
        ]);
    }

    private function findRawIndication(int $code, string $name): IndicationRaw
    {
        $raw = self::getContainer()->get(IndicationRawRepository::class)->findOneBy(['code' => $code, 'name' => $name]);
        self::assertInstanceOf(IndicationRaw::class, $raw);

        return $raw;
    }

    private function assertIndicationRawRows(int $expected): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame($expected, IndicationRawFactory::count());
    }
}
