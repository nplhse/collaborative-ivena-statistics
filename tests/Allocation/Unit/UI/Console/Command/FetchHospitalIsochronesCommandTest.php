<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Console\Command;

use App\Allocation\Application\Contracts\DispatchAreaLookupInterface;
use App\Allocation\Application\Contracts\HospitalIsochroneClientInterface;
use App\Allocation\Application\Contracts\HospitalIsochroneStoreInterface;
use App\Allocation\Application\Contracts\HospitalLookupInterface;
use App\Allocation\Application\Contracts\StateLookupInterface;
use App\Allocation\Application\Hospital\DTO\HospitalIsochroneFetchOutcome;
use App\Allocation\Application\Hospital\HospitalGeoScopeResolver;
use App\Allocation\Application\Hospital\HospitalIsochroneFetchService;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\State;
use App\Allocation\UI\Console\Command\FetchHospitalIsochronesCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What the command adds to HospitalIsochroneFetchService (see its unit test): warnings, exit codes and the report.
 * The wiring is covered by GeoCommandsWiringTest.
 */
final class FetchHospitalIsochronesCommandTest extends TestCase
{
    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('scopeErrorProvider')]
    public function testWithoutExactlyOneScopeTheCommandFails(array $options): void
    {
        $tester = $this->tester([]);

        $status = $tester->execute($options);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Specify exactly one of', $tester->getDisplay());
    }

    /**
     * @return array<string, array{options: array<string, mixed>}>
     */
    public static function scopeErrorProvider(): array
    {
        return [
            'no scope' => ['options' => []],
            'two scopes' => ['options' => ['--hospital-id' => 1, '--dispatch-area-id' => 1]],
        ];
    }

    public function testApplyWinsOverDryRun(): void
    {
        $tester = $this->tester([]);

        $tester->execute(['--state-id' => 1, '--apply' => true, '--dry-run' => true, '--delay-ms' => 0]);

        self::assertStringContainsString('Both --apply and --dry-run were passed; --apply takes precedence.', $this->display($tester));
    }

    public function testParticipatingOnlyIsIgnoredForOneHospital(): void
    {
        $tester = $this->tester([$this->hospital('Klinik')]);

        $tester->execute(['--hospital-id' => 1, '--participating-only' => true]);

        self::assertStringContainsString('--participating-only is ignored when --hospital-id is set.', $this->display($tester));
    }

    public function testAnUnknownScopeFails(): void
    {
        $tester = $this->tester([]);

        $status = $tester->execute(['--state-id' => 2]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Unknown federal state', $tester->getDisplay());
    }

    public function testADryRunListsTheHospitalsAndTheRequestsItWouldNeed(): void
    {
        $tester = $this->tester([$this->hospital('Mit Koordinaten'), $this->hospital('Ohne Koordinaten', null, null)]);

        $status = $tester->execute(['--state-id' => 1]);

        $display = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Scope: Hessen', $display);
        self::assertMatchesRegularExpression('/Mit Koordinaten[^\n]* fetch /', $display, 'one table row per hospital with its status');
        self::assertMatchesRegularExpression('/Ohne Koordinaten[^\n]* missing-coords /', $display);
        self::assertMatchesRegularExpression('/OpenRouteService requests required +1 /', $display);
        self::assertStringContainsString('Dry run finished.', $display);
    }

    public function testApplyReportsTheWrittenFiles(): void
    {
        $tester = $this->tester([$this->hospital('Klinik')], [HospitalIsochroneFetchOutcome::success($this->geojson())]);

        $status = $tester->execute(['--state-id' => 1, '--apply' => true, '--delay-ms' => 0]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Wrote 1 isochrone file(s).', $this->display($tester));
    }

    public function testApplyWarnsAboutFailedRequests(): void
    {
        $tester = $this->tester(
            [$this->hospital('Erste'), $this->hospital('Zweite')],
            [HospitalIsochroneFetchOutcome::success($this->geojson()), HospitalIsochroneFetchOutcome::failed()],
        );

        $status = $tester->execute(['--state-id' => 1, '--apply' => true, '--delay-ms' => 0]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Wrote 1 file(s); 1 request(s) failed.', $this->display($tester));
    }

    public function testARateLimitFails(): void
    {
        $tester = $this->tester(
            [$this->hospital('Erste'), $this->hospital('Zweite')],
            [HospitalIsochroneFetchOutcome::success($this->geojson()), HospitalIsochroneFetchOutcome::rateLimited(), HospitalIsochroneFetchOutcome::rateLimited()],
        );

        $status = $tester->execute(['--state-id' => 1, '--apply' => true, '--delay-ms' => 0]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('rate limit reached after writing 1 file(s)', $this->display($tester));
    }

    /**
     * @param list<Hospital>                      $hospitals the hospitals of state 1 (Hessen); hospital 1 is the first
     * @param list<HospitalIsochroneFetchOutcome> $outcomes  answers of OpenRouteService in order
     */
    private function tester(array $hospitals, array $outcomes = []): CommandTester
    {
        $states = $this->createStub(StateLookupInterface::class);
        $states->method('findById')->willReturnCallback(static fn (int $id): ?State => 1 === $id ? new State()->setName('Hessen') : null);
        $lookup = $this->createStub(HospitalLookupInterface::class);
        $lookup->method('findByState')->willReturn($hospitals);
        $lookup->method('findById')->willReturn($hospitals[0] ?? null);
        $client = $this->createStub(HospitalIsochroneClientInterface::class);
        $client->method('hasApiKey')->willReturn(true);
        $client->method('fetchDestinationIsochrones')->willReturnOnConsecutiveCalls(...$outcomes);
        $store = $this->createStub(HospitalIsochroneStoreInterface::class);
        $store->method('existsForHospital')->willReturn(false);

        return new CommandTester(new FetchHospitalIsochronesCommand(new HospitalIsochroneFetchService(
            new HospitalGeoScopeResolver($lookup, $this->createStub(DispatchAreaLookupInterface::class), $states),
            $client,
            $store,
        )));
    }

    private function hospital(string $name, ?float $latitude = 50.1109, ?float $longitude = 8.6821): Hospital
    {
        return new Hospital()->setName($name)->setLatitude($latitude)->setLongitude($longitude);
    }

    /**
     * @return array{type: string, features: list<array<string, mixed>>}
     */
    private function geojson(): array
    {
        return ['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['value' => 600], 'geometry' => ['type' => 'Polygon', 'coordinates' => []]]]];
    }

    /** The display with the line breaks of SymfonyStyle's boxes removed. */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
