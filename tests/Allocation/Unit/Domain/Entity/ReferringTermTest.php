<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\AllocationReferringTerm;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\ReferringTerm;
use App\Allocation\Domain\Enum\ReferringResolution;
use App\Allocation\Domain\Enum\ReferringTermDecision;
use PHPUnit\Framework\TestCase;

/**
 * The referring term entities of ADR 054, section 7.
 */
final class ReferringTermTest extends TestCase
{
    public function testANewTermIsOpen(): void
    {
        $createdAt = new \DateTimeImmutable('2026-12-16 10:00:00');
        $term = new ReferringTerm('musterstadt', $createdAt);

        self::assertNull($term->getId());
        self::assertSame('musterstadt', $term->getTerm());
        self::assertNull($term->getDecision());
        self::assertNull($term->getHospital());
        self::assertNull($term->getPlace());
        self::assertSame($createdAt, $term->getCreatedAt());
    }

    public function testDecisionsReplaceEachOtherAndReopenClearsThem(): void
    {
        $term = new ReferringTerm('musterstadt', new \DateTimeImmutable('2026-12-16 10:00:00'));
        $hospital = new Hospital();

        $term->assignHospital($hospital);
        self::assertSame(ReferringTermDecision::HOSPITAL, $term->getDecision());
        self::assertSame($hospital, $term->getHospital());
        self::assertNull($term->getPlace());

        $term->markAsPlace(' Musterstadt ');
        self::assertSame(ReferringTermDecision::PLACE, $term->getDecision());
        self::assertNull($term->getHospital());
        self::assertSame('Musterstadt', $term->getPlace());

        $term->reject();
        self::assertSame(ReferringTermDecision::REJECTED, $term->getDecision());
        self::assertNull($term->getPlace());

        $term->reopen();
        self::assertNull($term->getDecision());
        self::assertNull($term->getHospital());
        self::assertNull($term->getPlace());
    }

    public function testAPlaceDecisionNeedsAPlace(): void
    {
        $term = new ReferringTerm('musterstadt', new \DateTimeImmutable('2026-12-16 10:00:00'));

        $this->expectException(\DomainException::class);
        $term->markAsPlace('  ');
    }

    public function testALinkKeepsTheStrategyOnlyWithAHospital(): void
    {
        $allocation = new Allocation();
        $term = new ReferringTerm('musterstadt', new \DateTimeImmutable('2026-12-16 10:00:00'));
        $hospital = new Hospital();

        $resolved = new AllocationReferringTerm($allocation, $term, $hospital, ReferringResolution::CATALOG_NAME);
        $open = new AllocationReferringTerm($allocation, $term, null, ReferringResolution::CATALOG_NAME);

        self::assertNull($resolved->getId());
        self::assertSame($allocation, $resolved->getAllocation());
        self::assertSame($term, $resolved->getReferringTerm());
        self::assertSame($hospital, $resolved->getResolvedHospital());
        self::assertSame(ReferringResolution::CATALOG_NAME, $resolved->getResolvedBy());
        self::assertNull($open->getResolvedHospital());
        self::assertNull($open->getResolvedBy());
    }

    public function testTheAllocationCollectsItsTermsOnce(): void
    {
        $allocation = new Allocation();
        $link = new AllocationReferringTerm($allocation, new ReferringTerm('musterstadt', new \DateTimeImmutable('2026-12-16 10:00:00')), null, null);

        $allocation->addReferringTerm($link)->addReferringTerm($link);

        self::assertSame([$link], $allocation->getReferringTerms()->toArray());
    }
}
