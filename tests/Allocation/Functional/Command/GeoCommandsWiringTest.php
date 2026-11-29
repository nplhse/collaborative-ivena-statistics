<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\AddressFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The geo commands as the container builds them, against the database and without network access
 * (dry runs). Their behaviour is covered by the unit tests of the commands and services.
 */
#[ResetDatabase]
final class GeoCommandsWiringTest extends KernelTestCase
{
    use Factories;

    public function testGeocodeHospitalsReadsTheHospitalsOfTheState(): void
    {
        $hospital = $this->hospital(latitude: null, longitude: null);

        $tester = $this->tester('app:geo:geocode-hospitals');
        $status = $tester->execute(['--state-id' => $hospital->getState()?->getId()]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertMatchesRegularExpression('/Synthetische Klinik[^\n]* geocode /', $tester->getDisplay());
    }

    public function testFetchIsochronesReadsTheHospitalsOfTheState(): void
    {
        $hospital = $this->hospital(latitude: 50.5, longitude: 8.25);

        $tester = $this->tester('app:geo:fetch-isochrones');
        $status = $tester->execute(['--state-id' => $hospital->getState()?->getId()]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertMatchesRegularExpression('/Synthetische Klinik[^\n]* fetch /', $tester->getDisplay());
    }

    public function testApplyPreparedLocationLooksUpTheHospitalAndTheStore(): void
    {
        $hospital = $this->hospital(latitude: null, longitude: null);

        $tester = $this->tester('app:geo:apply-prepared-location');
        $status = $tester->execute(['slug' => 'unbekannt', '--hospital-id' => $hospital->getId()]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Unknown or unreadable prepared location "unbekannt"', $tester->getDisplay());
    }

    private function hospital(?float $latitude, ?float $longitude): Hospital
    {
        $state = StateFactory::createOne(['name' => 'Hessen']);

        return HospitalFactory::createOne([
            'name' => 'Synthetische Klinik',
            'owner' => null,
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'address' => AddressFactory::new(['street' => 'Musterstraße 1', 'postalCode' => '12345', 'city' => 'Musterstadt', 'country' => 'Deutschland']),
        ]);
    }

    private function tester(string $name): CommandTester
    {
        return new CommandTester(new Application(self::bootKernel())->find($name));
    }
}
