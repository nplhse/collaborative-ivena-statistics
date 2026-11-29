<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\Navigation;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Contract\DataPrep\DataPrepContributionInterface;
use App\Encounter\UI\DataPrep\DataPrepContributions;
use App\Encounter\UI\Navigation\DataPrepToolProvider;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDataPrepContribution;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The tools entry of the data preparation tool exists only with a schema contribution (#1301).
 */
final class DataPrepToolProviderTest extends TestCase
{
    public function testWithoutContributionsTheToolEntryIsGone(): void
    {
        $provider = new DataPrepToolProvider($this->grantingChecker(), $this->registry([]));

        $tools = $provider->tools();

        self::assertSame([], $tools);
    }

    public function testWithAContributionTheToolHasOneEntry(): void
    {
        $provider = new DataPrepToolProvider($this->grantingChecker(), $this->registry([new InpatientStayDataPrepContribution()]));

        $tools = $provider->tools();

        self::assertCount(1, $tools);
    }

    private function grantingChecker(): AuthorizationCheckerInterface
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(true);

        return $checker;
    }

    /**
     * @param list<DataPrepContributionInterface> $contributions
     */
    private function registry(array $contributions): DataPrepContributions
    {
        return new DataPrepContributions($contributions, new EncounterDimensionRegistry([new InpatientStayDimension()]));
    }
}
