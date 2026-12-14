<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Domain;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\Encounter;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationItem;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationSample;
use Cois\Plugin\EdVisit\Domain\Entity\PlausibilitySnapshot;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Cois\Plugin\EdVisit\Domain\Enum\ValidationStratum;
use Cois\Plugin\EdVisit\Domain\Enum\ValidationVerdict;
use PHPUnit\Framework\TestCase;

final class MatchValidationItemTest extends TestCase
{
    public function testPairItemTakesPairVerdictsOnly(): void
    {
        $item = new MatchValidationItem($this->sample(), 1, ValidationStratum::Automatic, $this->createStub(Allocation::class), $this->createStub(Encounter::class), '0.90–0.99', MatchStatus::AutoAccepted, 0.9697, 9, 1, '1.0.0');
        $user = $this->createStub(User::class);
        $at = new \DateTimeImmutable('2026-11-12 10:00');

        $item->record(ValidationVerdict::Wrong, $user, $at);
        self::assertSame([ValidationVerdict::Wrong, $at], [$item->getVerdict(), $item->getDecidedAt()]);

        $this->expectException(\InvalidArgumentException::class);
        $item->record(ValidationVerdict::Missed, $user, $at);
    }

    public function testReplacementGoesWithWrongOnly(): void
    {
        $item = new MatchValidationItem($this->sample(), 1, ValidationStratum::Automatic, $this->createStub(Allocation::class), $this->createStub(Encounter::class), '0.90–0.99', MatchStatus::AutoAccepted, 0.9697, 9, 1, '1.0.0');
        $user = $this->createStub(User::class);
        $at = new \DateTimeImmutable('2026-11-12 10:00');
        $other = $this->createStub(Encounter::class);

        $item->record(ValidationVerdict::Wrong, $user, $at, $other);
        self::assertSame($other, $item->getReplacementEncounter());

        // A later verdict without replacement clears it.
        $item->record(ValidationVerdict::Correct, $user, $at);
        self::assertNull($item->getReplacementEncounter());

        $this->expectException(\InvalidArgumentException::class);
        $item->record(ValidationVerdict::Correct, $user, $at, $other);
    }

    public function testUnlinkedVisitHasNoAllocation(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MatchValidationItem($this->sample(), 1, ValidationStratum::UnlinkedVisit, $this->createStub(Allocation::class), $this->createStub(Encounter::class));
    }

    public function testOnlyPairItemsRecordAPlausibilityBonus(): void
    {
        $pair = new MatchValidationItem($this->sample(), 1, ValidationStratum::Automatic, $this->createStub(Allocation::class), $this->createStub(Encounter::class), '0.90–0.99', MatchStatus::AutoAccepted, 0.9412, 8, 2, '1.2.0', $this->createStub(PlausibilitySnapshot::class), true);
        self::assertTrue($pair->isPlausibilityDecisive());

        $this->expectException(\InvalidArgumentException::class);
        new MatchValidationItem($this->sample(), 1, ValidationStratum::UnlinkedAllocation, $this->createStub(Allocation::class), null, plausibilityDecisive: true);
    }

    public function testACarriedOverItemKeepsItsVerdictAndAnUnrecordedPlausibilityFlag(): void
    {
        $item = new MatchValidationItem($this->sample(), 3, ValidationStratum::Automatic, $this->createStub(Allocation::class), $this->createStub(Encounter::class), '0.90–0.99', MatchStatus::AutoAccepted);
        $replacement = $this->createStub(Encounter::class);

        $item->carryOver(null, ValidationVerdict::Wrong, $replacement, null, new \DateTimeImmutable('2026-11-13 10:00'));

        self::assertNull($item->isPlausibilityDecisive(), 'Drawn before the flag was recorded.');
        self::assertSame(ValidationVerdict::Wrong, $item->getVerdict());
        self::assertSame($replacement, $item->getReplacementEncounter());
        self::assertNull($item->getDecidedBy(), 'The person is gone.');
        self::assertEquals(new \DateTimeImmutable('2026-11-13 10:00'), $item->getDecidedAt());
    }

    public function testAnOpenItemIsCarriedOverWithoutVerdictOrReplacement(): void
    {
        $item = new MatchValidationItem($this->sample(), 1, ValidationStratum::UnlinkedAllocation, $this->createStub(Allocation::class), null);

        $item->carryOver(true, null, $this->createStub(Encounter::class), new User(), new \DateTimeImmutable());

        self::assertNull($item->getVerdict());
        self::assertNull($item->getReplacementEncounter());
        self::assertNull($item->getDecidedAt());
        self::assertNull($item->isPlausibilityDecisive(), 'Only pair items record the flag.');
    }

    public function testACarriedOverVerdictMustFitTheStratum(): void
    {
        $item = new MatchValidationItem($this->sample(), 1, ValidationStratum::UnlinkedAllocation, $this->createStub(Allocation::class), null);

        $this->expectException(\InvalidArgumentException::class);
        $item->carryOver(null, ValidationVerdict::Correct, null, null, new \DateTimeImmutable());
    }

    private function sample(): MatchValidationSample
    {
        return new MatchValidationSample($this->createStub(Hospital::class), new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-31'), 20, 1, '1.0.0', [0.5, 0.7, 0.9, 0.99], [], null, new \DateTimeImmutable('2026-11-12'));
    }
}
