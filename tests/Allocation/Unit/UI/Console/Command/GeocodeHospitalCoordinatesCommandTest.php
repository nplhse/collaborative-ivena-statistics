<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Console\Command;

use App\Allocation\Application\Contracts\DispatchAreaLookupInterface;
use App\Allocation\Application\Contracts\HospitalGeocodeClientInterface;
use App\Allocation\Application\Contracts\HospitalLookupInterface;
use App\Allocation\Application\Contracts\StateLookupInterface;
use App\Allocation\Application\Hospital\DTO\HospitalGeocodeMatch;
use App\Allocation\Application\Hospital\DTO\HospitalGeocodeOutcome;
use App\Allocation\Application\Hospital\HospitalGeocodeService;
use App\Allocation\Application\Hospital\HospitalGeoScopeResolver;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\State;
use App\Allocation\UI\Console\Command\GeocodeHospitalCoordinatesCommand;
use App\Tests\Allocation\Doubles\InMemoryHospitalLocationWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What the command adds to HospitalGeocodeService (see its unit test): warnings, exit codes and the report.
 * The wiring is covered by GeoCommandsWiringTest.
 */
final class GeocodeHospitalCoordinatesCommandTest extends TestCase
{
    private InMemoryHospitalLocationWriter $writer;

    protected function setUp(): void
    {
        $this->writer = new InMemoryHospitalLocationWriter();
    }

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
            'two scopes' => ['options' => ['--hospital-id' => 1, '--state-id' => 1]],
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
        $tester = $this->tester([
            $this->hospital('Mit Koordinaten', 51.31, 9.47),
            $this->hospital('Ohne Koordinaten'),
            $this->hospital('Ohne Adresse', city: ''),
        ]);

        $status = $tester->execute(['--state-id' => 1]);

        $display = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Scope: Hessen', $display);
        self::assertMatchesRegularExpression('/Mit Koordinaten[^\n]* skip /', $display, 'one table row per hospital with its status');
        self::assertMatchesRegularExpression('/Ohne Koordinaten[^\n]* geocode /', $display);
        self::assertMatchesRegularExpression('/Ohne Adresse[^\n]* missing-address /', $display);
        self::assertMatchesRegularExpression('/OpenRouteService requests required +1 /', $display);
        self::assertStringContainsString('Dry run finished.', $display);
        self::assertSame([], $this->writer->writes);
    }

    public function testApplyReportsTheWrittenCoordinates(): void
    {
        $tester = $this->tester([$this->hospital('Ohne Koordinaten')], [$this->match()]);

        $status = $tester->execute(['--state-id' => 1, '--apply' => true, '--delay-ms' => 0]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Wrote 1 coordinate pair(s).', $this->display($tester));
        self::assertSame([['Ohne Koordinaten']], $this->writer->writes);
    }

    public function testApplyWarnsAboutUnusableMatchesAndFailedRequests(): void
    {
        $tester = $this->tester(
            [$this->hospital('Unklar'), $this->hospital('Fehler')],
            [HospitalGeocodeOutcome::unusableMatch(), HospitalGeocodeOutcome::failed()],
        );

        $status = $tester->execute(['--state-id' => 1, '--apply' => true, '--delay-ms' => 0]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Wrote 0 coordinate pair(s); 1 unusable match(es); 1 request(s) failed.', $this->display($tester));
    }

    public function testARateLimitFailsAfterSavingTheCoordinatesFoundSoFar(): void
    {
        $tester = $this->tester(
            [$this->hospital('Erste'), $this->hospital('Zweite')],
            [$this->match(), HospitalGeocodeOutcome::rateLimited(), HospitalGeocodeOutcome::rateLimited()],
        );

        $status = $tester->execute(['--state-id' => 1, '--apply' => true, '--delay-ms' => 0]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('rate limit reached after writing 1 coordinate pair(s)', $this->display($tester));
        self::assertSame([['Erste']], $this->writer->writes);
    }

    /**
     * @param list<Hospital>               $hospitals the hospitals of state 1 (Hessen); hospital 1 is the first
     * @param list<HospitalGeocodeOutcome> $outcomes  answers of OpenRouteService in order
     */
    private function tester(array $hospitals, array $outcomes = []): CommandTester
    {
        $states = $this->createStub(StateLookupInterface::class);
        $states->method('findById')->willReturnCallback(static fn (int $id): ?State => 1 === $id ? new State()->setName('Hessen') : null);
        $lookup = $this->createStub(HospitalLookupInterface::class);
        $lookup->method('findByState')->willReturn($hospitals);
        $lookup->method('findById')->willReturn($hospitals[0] ?? null);
        $client = $this->createStub(HospitalGeocodeClientInterface::class);
        $client->method('hasApiKey')->willReturn(true);
        $client->method('geocodeAddress')->willReturnOnConsecutiveCalls(...$outcomes);

        return new CommandTester(new GeocodeHospitalCoordinatesCommand(new HospitalGeocodeService(
            new HospitalGeoScopeResolver($lookup, $this->createStub(DispatchAreaLookupInterface::class), $states),
            $client,
            $this->writer,
        )));
    }

    private function hospital(string $name, ?float $latitude = null, ?float $longitude = null, string $city = 'Kassel'): Hospital
    {
        $hospital = new Hospital()->setName($name)->setLatitude($latitude)->setLongitude($longitude);
        $hospital->getAddress()
            ->setStreet('' === $city ? '' : 'Mönchebergstraße 41')
            ->setPostalCode('' === $city ? '' : '34125')
            ->setCity($city)
            ->setCountry('Deutschland');

        return $hospital;
    }

    private function match(): HospitalGeocodeOutcome
    {
        return HospitalGeocodeOutcome::match(new HospitalGeocodeMatch(latitude: 51.3224, longitude: 9.5081, label: 'Mönchebergstraße 41, 34125 Kassel', layer: 'address'));
    }

    /** The display with the line breaks of SymfonyStyle's boxes removed. */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
