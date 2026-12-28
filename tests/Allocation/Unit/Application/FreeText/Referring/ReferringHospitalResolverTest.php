<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Referring;

use App\Allocation\Application\FreeText\Referring\CatalogNameStrategy;
use App\Allocation\Application\FreeText\Referring\CatalogPlaceStrategy;
use App\Allocation\Application\FreeText\Referring\DecisionStrategy;
use App\Allocation\Application\FreeText\Referring\PlaceWithoutReceivingStrategy;
use App\Allocation\Application\FreeText\Referring\ReferringHospitalResolver;
use App\Allocation\Application\FreeText\Referring\ReferringStrategyResult;
use App\Allocation\Application\FreeText\Referring\ReferringTermState;
use App\Allocation\Domain\Enum\ReferringResolution;
use App\Allocation\Domain\Enum\ReferringTermDecision;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The strategy chain of ADR 054, section 7, on the invented catalog of `ReferringCatalogFixture`.
 */
final class ReferringHospitalResolverTest extends TestCase
{
    #[DataProvider('cases')]
    public function testResolvesATermByTheFirstStrategyThatSettlesIt(
        ReferringTermState $term,
        ?int $receivingHospitalId,
        ?int $expectedHospitalId,
        ?ReferringResolution $expectedResolution,
    ): void {
        $result = $this->resolver()->resolve($term, $receivingHospitalId, ReferringCatalogFixture::catalog());

        self::assertSame($expectedHospitalId, $result?->hospitalId);
        self::assertSame($expectedResolution, $result?->resolvedBy);
    }

    /**
     * @return iterable<string, array{ReferringTermState, int|null, int|null, ReferringResolution|null}>
     */
    public static function cases(): iterable
    {
        $doppelstadt = ReferringCatalogFixture::DOPPELSTADT_KLINIKUM;

        yield '2 catalog name' => [self::open('musterstadt'), $doppelstadt, ReferringCatalogFixture::MUSTERSTADT, ReferringResolution::CATALOG_NAME];
        yield '3 catalog place' => [self::open('einzelort'), $doppelstadt, ReferringCatalogFixture::SONNENHANG, ReferringResolution::CATALOG_PLACE];
        yield '4 place without the receiving hospital' => [self::open('doppelstadt'), $doppelstadt, ReferringCatalogFixture::DOPPELSTADT_ST_BEISPIEL, ReferringResolution::PLACE_WITHOUT_RECEIVING];
        yield '4 two hospitals left' => [self::open('doppelstadt'), ReferringCatalogFixture::MUSTERSTADT, null, null];
        yield '4 receiving hospital unknown' => [self::open('doppelstadt'), null, null, null];
        yield 'receiving hospital itself counts as none' => [self::open('musterstadt'), ReferringCatalogFixture::MUSTERSTADT, null, null];
        yield 'nothing matches' => [self::open('irgendwo'), $doppelstadt, null, null];
        yield '1 assigned hospital wins over the name' => [
            new ReferringTermState(1, 'musterstadt', ReferringTermDecision::HOSPITAL, ReferringCatalogFixture::NORDTAL),
            $doppelstadt, ReferringCatalogFixture::NORDTAL, ReferringResolution::DECISION,
        ];
        yield '1 rejected term resolves to nothing' => [
            new ReferringTermState(1, 'musterstadt', ReferringTermDecision::REJECTED),
            $doppelstadt, null, null,
        ];
        yield '1 place goes on with the place' => [
            new ReferringTermState(1, 'mst', ReferringTermDecision::PLACE, place: 'Doppelstadt'),
            ReferringCatalogFixture::DOPPELSTADT_ST_BEISPIEL, $doppelstadt, ReferringResolution::DECISION,
        ];
        yield '1 place with two hospitals left resolves to nothing' => [
            new ReferringTermState(1, 'doppelstadt', ReferringTermDecision::PLACE, place: 'Doppelstadt'),
            ReferringCatalogFixture::MUSTERSTADT, null, null,
        ];
        yield '1 place with one hospital' => [
            new ReferringTermState(1, 'mst', ReferringTermDecision::PLACE, place: 'Einzelort'),
            $doppelstadt, ReferringCatalogFixture::SONNENHANG, ReferringResolution::DECISION,
        ];
    }

    public function testAsksTheStrategiesInTheGivenOrder(): void
    {
        $resolver = new ReferringHospitalResolver([new CatalogPlaceStrategy(), new CatalogNameStrategy()]);

        $result = $resolver->resolve(self::open('sonnenhang einzelort'), null, ReferringCatalogFixture::catalog());

        self::assertInstanceOf(ReferringStrategyResult::class, $result);
        self::assertSame(ReferringResolution::CATALOG_PLACE, $result->resolvedBy);
    }

    private function resolver(): ReferringHospitalResolver
    {
        return new ReferringHospitalResolver([
            new DecisionStrategy(),
            new CatalogNameStrategy(),
            new CatalogPlaceStrategy(),
            new PlaceWithoutReceivingStrategy(),
        ]);
    }

    private static function open(string $term): ReferringTermState
    {
        return new ReferringTermState(1, $term);
    }
}
