<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\DataPrep;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Contract\DataPrep\DataPrepContributionInterface;
use App\Encounter\UI\DataPrep\DataPrepContributions;
use App\Encounter\UI\DataPrep\HideDataPrepWithoutContributionsListener;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDataPrepContribution;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Without contributions the pages of the data preparation tool are gone (#1301); the public update check stays.
 */
final class HideDataPrepWithoutContributionsListenerTest extends TestCase
{
    #[DataProvider('toolRoutes')]
    public function testWithoutContributionsTheToolPagesAreGone(string $route): void
    {
        $listener = new HideDataPrepWithoutContributionsListener($this->registry([]));

        $this->expectException(NotFoundHttpException::class);

        $listener($this->request($route));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function toolRoutes(): iterable
    {
        foreach (HideDataPrepWithoutContributionsListener::ROUTES as $route) {
            yield $route => [$route];
        }
    }

    #[DoesNotPerformAssertions]
    public function testWithoutContributionsThePublicUpdateCheckStays(): void
    {
        // The public update check stays for tools already downloaded.
        $listener = new HideDataPrepWithoutContributionsListener($this->registry([]));

        $listener($this->request('app_encounter_data_prep_latest'));
    }

    #[DoesNotPerformAssertions]
    public function testAToolWithContributionsStaysReachable(): void
    {
        $listener = new HideDataPrepWithoutContributionsListener($this->registry([new InpatientStayDataPrepContribution()]));

        $listener($this->request('app_tools_data_prep'));
    }

    /**
     * @param list<DataPrepContributionInterface> $contributions
     */
    private function registry(array $contributions): DataPrepContributions
    {
        return new DataPrepContributions($contributions, new EncounterDimensionRegistry([new InpatientStayDimension()]));
    }

    private function request(string $route): RequestEvent
    {
        $request = new Request();
        $request->attributes->set('_route', $route);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
