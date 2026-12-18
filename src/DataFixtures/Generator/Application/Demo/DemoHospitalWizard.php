<?php

declare(strict_types=1);

namespace App\DataFixtures\Generator\Application\Demo;

use App\Allocation\Application\Contracts\HospitalGeocodeClientInterface;
use App\Allocation\Application\Contracts\HospitalIsochroneClientInterface;
use App\Allocation\Application\Contracts\HospitalIsochroneStoreInterface;
use App\Allocation\Application\Contracts\PreparedLocationStoreInterface;
use App\Allocation\Application\Hospital\HospitalGeocodeService;
use App\Allocation\Application\Hospital\HospitalGeoScope;
use App\Allocation\Application\Hospital\HospitalIsochroneFetchService;
use App\Allocation\Application\Hospital\PreparedLocation\PreparedLocation;
use App\Allocation\Application\Hospital\PreparedLocation\PreparedLocationApplier;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Repository\DispatchAreaRepository;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\DataFixtures\Generator\Application\Dataset\DatasetGenerator;
use App\DataFixtures\Generator\Application\Dataset\DatasetPeriod;
use App\DataFixtures\Generator\Application\Dataset\DatasetProgress;
use App\DataFixtures\Generator\Application\Dataset\DatasetRequest;
use App\DataFixtures\Generator\Application\Dataset\DatasetResult;
use App\DataFixtures\Generator\Application\ProfileSelection;
use App\DataFixtures\Generator\Application\Run\GenerationRunScope;
use App\DataFixtures\Generator\Application\Run\GenerationRunTrigger;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The demo wizard (#791 step 4) without its console: sets up a hospital for the presentation and generates its
 * synthetic dataset through the engine of #877. Two entry points, one path:
 *
 * 1. provision(): in one transaction the participant account, the new hospital (or what an existing one lacks)
 *    and the dataset plan. A plan that cannot run rolls everything back, so a refused wizard leaves no account.
 * 2. ensureLocation(): geodata for the maps after the hospital exists: kept when present, else the prepared location
 *    (offline) or OpenRouteService (with a key); never forced over coordinates and never a reason to stop.
 * 3. start() and generate(): the generation run (trigger wizard, owner notified); the projections continue in the
 *    Messenger worker.
 */
final readonly class DemoHospitalWizard
{
    public function __construct(
        private DemoHospitalSetup $setup,
        private DatasetGenerator $datasets,
        private PreparedLocationStoreInterface $locations,
        private PreparedLocationApplier $applier,
        private HospitalIsochroneStoreInterface $isochrones,
        private HospitalGeocodeClientInterface $geocodeClient,
        private HospitalIsochroneClientInterface $isochroneClient,
        private HospitalGeocodeService $geocoding,
        private HospitalIsochroneFetchService $isochroneFetch,
        private EntityManagerInterface $entityManager,
        private HospitalRepository $hospitals,
        private DispatchAreaRepository $dispatchAreas,
        private UserRepository $users,
        private Connection $connection,
        private ClockInterface $clock,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
    ) {
    }

    /**
     * The demo window: whole months up to the month before last, so the last complete month stays for the CSV upload.
     */
    public function period(int $months): DatasetPeriod
    {
        return DatasetPeriod::demoDefault($this->clock, $months);
    }

    /**
     * @return list<Hospital> hospitals of the demo database, by name
     */
    public function existingHospitals(): array
    {
        return $this->hospitals->findBy([], ['name' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<DispatchArea>
     */
    public function dispatchAreas(): array
    {
        return $this->dispatchAreas->findBy([], ['name' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<PreparedLocation>
     */
    public function preparedLocations(): array
    {
        return $this->locations->all();
    }

    /**
     * Login the next participant account gets, for the summary.
     */
    public function nextParticipantUsername(): string
    {
        return $this->setup->nextUsername();
    }

    public function hospitalNameTaken(string $name): bool
    {
        return $this->setup->nameTaken($name);
    }

    /**
     * @throws DemoWizardRefused when the dataset cannot be generated; nothing is written then
     */
    public function provision(DemoHospitalRequest $request): DemoProvisioning
    {
        if (!\in_array($this->environment, DatasetGenerator::ALLOWED_ENVIRONMENTS, true)) {
            throw new DemoWizardRefused([\sprintf('The demo wizard runs only in %s, not in "%s".', implode(', ', DatasetGenerator::ALLOWED_ENVIRONMENTS), $this->environment)]);
        }
        if (null !== $request->preparedLocation && !$this->locations->exists($request->preparedLocation)) {
            throw new DemoWizardRefused([\sprintf('Unknown prepared location "%s". List them with app:geo:list-prepared-locations.', $request->preparedLocation)]);
        }
        $period = $this->period($request->months);

        $this->connection->beginTransaction();
        try {
            $existing = null;
            if (null !== $request->existingHospitalId) {
                $existing = $this->hospitals->find($request->existingHospitalId)
                    ?? throw new DemoWizardRefused([\sprintf('Unknown hospital #%d.', $request->existingHospitalId)]);
            }
            $participant = $this->setup->createParticipant();
            $user = $this->users->find($participant->userId) ?? throw new \LogicException('The participant was not stored.');
            $changes = [];
            if ($request->newHospital instanceof NewDemoHospital) {
                $hospital = $this->setup->createHospital($request->newHospital, $user, $period->firstDay());
            } else {
                $hospital = $existing ?? throw new \LogicException('No hospital chosen.');
                $changes = $this->setup->prepareExisting($hospital, $user, $period->firstDay());
            }
            $this->entityManager->flush();

            $hospitalId = (int) $hospital->getId();
            $owner = $hospital->getOwner();
            $provisioning = new DemoProvisioning(
                request: $request,
                participant: $participant,
                hospitalId: $hospitalId,
                hospitalName: (string) $hospital->getName(),
                ownerName: $owner?->getUserIdentifier(),
                changes: $changes,
                plan: $this->datasets->prepare(new DatasetRequest(
                    scope: GenerationRunScope::One,
                    hospitalIds: [$hospitalId],
                    period: $period,
                    existing: $request->existing,
                    selections: [$hospitalId => new ProfileSelection(annualVolume: $request->annualVolume, closureShare: $request->closureShare)],
                    trigger: GenerationRunTrigger::Wizard,
                    notify: true,
                    initiatedById: $participant->userId,
                    // The owner of an existing hospital stays; the presenter's account is told as well.
                    notifyUserIds: [$participant->userId],
                )),
            );

            $blockers = $provisioning->plan->runBlockers();
            if ([] !== $blockers) {
                throw new DemoWizardRefused($blockers);
            }
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->entityManager->clear();

            throw $exception;
        }
        $this->entityManager->clear();

        return $provisioning;
    }

    /**
     * Geodata for the maps: a hospital with coordinates and isochrones keeps them. Otherwise the prepared location
     * of the request, then OpenRouteService when a key is set (geocoding needs an address, isochrones coordinates).
     * Nothing here fails the wizard; the outcome says what the maps will show.
     */
    public function ensureLocation(DemoProvisioning $provisioning): DemoLocationOutcome
    {
        $slug = $provisioning->request->preparedLocation;
        if ($this->hasGeodata($this->hospital($provisioning))) {
            return new DemoLocationOutcome(DemoLocationOutcome::COMPLETE, null === $slug ? 'coordinates and isochrones already present' : \sprintf('coordinates and isochrones already present, "%s" not needed', $slug));
        }

        $notes = [];
        if (null !== $slug) {
            $report = $this->applier->run($slug, $this->hospital($provisioning), apply: true, force: false);
            $this->entityManager->clear();
            if ($report->success && $this->hasGeodata($this->hospital($provisioning))) {
                return new DemoLocationOutcome(DemoLocationOutcome::COMPLETE, \sprintf('"%s": coordinates and isochrones (offline)', $slug));
            }
            $notes[] = \sprintf('"%s": %s', $slug, $report->error ?? 'not applied');
        }

        if (!$this->geocodeClient->hasApiKey() || !$this->isochroneClient->hasApiKey()) {
            $notes[] = 'no OpenRouteService key, so nothing is fetched online';
        } else {
            $notes = [...$notes, ...$this->fetchOnline($provisioning)];
        }

        $hospital = $this->hospital($provisioning);
        if ($this->hasGeodata($hospital)) {
            return new DemoLocationOutcome(DemoLocationOutcome::COMPLETE, 'coordinates and isochrones fetched online');
        }
        $coordinates = null !== $hospital->getLatitude() && null !== $hospital->getLongitude();

        return new DemoLocationOutcome(
            $coordinates ? DemoLocationOutcome::PARTIAL : DemoLocationOutcome::NONE,
            ($coordinates ? 'map pin without isochrones: ' : 'no map pin: ').implode('; ', $notes),
        );
    }

    /**
     * Coordinates and an isochrone file that belongs to them. Reads the current state, which applying or fetching
     * geodata changes.
     *
     * @phpstan-impure
     */
    public function hasGeodata(Hospital $hospital): bool
    {
        return null !== $hospital->getLatitude() && null !== $hospital->getLongitude() && $this->isochrones->existsForHospital($hospital);
    }

    /**
     * Records the generation run; its id is known before the long part starts.
     */
    public function start(DemoProvisioning $provisioning): string
    {
        return $this->datasets->start($provisioning->plan);
    }

    public function generate(string $runId, ?DatasetProgress $progress = null): DatasetResult
    {
        return $this->datasets->generate($runId, $progress);
    }

    /**
     * @return list<string> what did not work, for the outcome
     */
    private function fetchOnline(DemoProvisioning $provisioning): array
    {
        $scope = HospitalGeoScope::hospital($provisioning->hospitalId);
        $notes = [];
        try {
            $hospital = $this->hospital($provisioning);
            if (null === $hospital->getLatitude() || null === $hospital->getLongitude()) {
                $geocode = $this->geocoding->run($scope, apply: true, force: false, delayMs: 0);
                $this->entityManager->clear();
                if (!$geocode->success || 0 === $geocode->written) {
                    $notes[] = 'online geocoding found no coordinates'.(null === $geocode->error ? ($geocode->missingAddress > 0 ? ' (the hospital has no address)' : '') : ': '.$geocode->error);
                }
            }
            $hospital = $this->hospital($provisioning);
            if (null !== $hospital->getLatitude() && null !== $hospital->getLongitude()) {
                $isochrones = $this->isochroneFetch->run($scope, apply: true, force: false, delayMs: 0);
                $this->entityManager->clear();
                if (!$isochrones->success || 0 === $isochrones->written) {
                    $notes[] = 'online isochrones failed'.(null === $isochrones->error ? '' : ': '.$isochrones->error);
                }
            }
        } catch (\Throwable $exception) {
            // Offline or a service error: the demo goes on without these maps.
            $this->entityManager->clear();
            $notes[] = 'online request failed: '.$exception->getMessage();
        }

        return $notes;
    }

    private function hospital(DemoProvisioning $provisioning): Hospital
    {
        return $this->hospitals->find($provisioning->hospitalId) ?? throw new \DomainException('The hospital was deleted.');
    }
}
