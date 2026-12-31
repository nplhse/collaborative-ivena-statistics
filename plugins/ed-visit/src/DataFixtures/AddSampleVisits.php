<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\DataFixtures;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalSize;
use App\DataFixtures\Generator\Application\ImportBatchPlanner;
use App\DataFixtures\SampleData\Application\Event\SampleDataGenerated;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Cois\Plugin\EdVisit\Application\Contract\EncounterMatcherInterface;
use Cois\Plugin\EdVisit\Application\Matching\MatchScope;
use Cois\Plugin\EdVisit\DataFixtures\Infrastructure\SyntheticEncounterLoader;
use Cois\Plugin\EdVisit\DataFixtures\Infrastructure\SyntheticEncounterWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Adds the ED visits to the sample data of the application (ADR 061): one to three hospitals of different sizes,
 * depending on the fixture profile and starting with the one of the demo user `foo`, for the last twelve months of the
 * event, matched with the allocations. The ED statistics show one hospital at a time, so more hospitals would only cost
 * time.
 *
 * It can run again. A month is written completely or not at all, and a month that exists is left out. The matcher runs
 * for every month each time, because an earlier run may have stopped before it; it keeps links and decisions.
 *
 * `foo` gets the pilot role and an encounter grant for its own hospital (ADR 028). Administrators see all of them.
 */
#[AsEventListener]
final readonly class AddSampleVisits
{
    private const string DEMO_USER = 'foo';

    /** The other profiles get one hospital of each size. */
    private const array HOSPITALS_BY_PROFILE = ['single' => 1, 'minimal' => 1, 'medium' => 2];

    /** Calendar months, counted back from the last one of the event. */
    private const int MONTHS = 12;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SyntheticEncounterLoader $loader,
        private EncounterMatcherInterface $matcher,
    ) {
    }

    public function __invoke(SampleDataGenerated $event): void
    {
        $months = \array_slice(ImportBatchPlanner::months($event->firstDay, $event->lastDay), -self::MONTHS);

        foreach ($this->hospitals($event) as $hospitalId => $name) {
            $this->grantAccessToDemoUser($hospitalId);

            $visits = 0;
            foreach ($months as $month) {
                $visits += $this->addMonth($hospitalId, $month, $event);
            }

            $links = 0;
            foreach ($months as $month) {
                $firstDay = ImportBatchPlanner::firstDay($month);
                $links += $this->matcher->run(MatchScope::forPeriod($hospitalId, $firstDay, $firstDay->modify('last day of this month')))->autoAccepted;
                $this->entityManager->clear();
            }

            $event->output->writeln(sprintf('ED visits of %s: %d created, %d linked with an allocation.', $name, $visits, $links));
        }
    }

    /**
     * The hospital of the demo user, then the first hospital of each other size, small ones first. A larger profile
     * keeps the hospitals of a smaller one and adds to them.
     *
     * @return array<int, string> name by id
     */
    private function hospitals(SampleDataGenerated $event): array
    {
        $hospitals = $this->entityManager->getRepository(Hospital::class)->findBy(['id' => $event->hospitalIds], ['id' => 'ASC']);
        usort($hospitals, static fn (Hospital $a, Hospital $b): int => self::isOwnedByDemoUser($b) <=> self::isOwnedByDemoUser($a));

        $chosen = [];
        foreach ([($hospitals[0] ?? null)?->getSize(), ...HospitalSize::cases()] as $size) {
            $hospital = array_find($hospitals, static fn (Hospital $hospital): bool => $size === $hospital->getSize());
            if ($hospital instanceof Hospital) {
                $chosen[(int) $hospital->getId()] = (string) $hospital->getName();
            }
        }

        return \array_slice($chosen, 0, self::HOSPITALS_BY_PROFILE[$event->profile] ?? \count(HospitalSize::cases()), true);
    }

    private static function isOwnedByDemoUser(Hospital $hospital): bool
    {
        return self::DEMO_USER === $hospital->getOwner()?->getUserIdentifier();
    }

    private function grantAccessToDemoUser(int $hospitalId): void
    {
        $hospital = $this->hospital($hospitalId);
        $owner = $hospital->getOwner();
        if (!$owner instanceof User || !self::isOwnedByDemoUser($hospital)) {
            return;
        }

        $owner->setRoles(array_values(array_unique([...$owner->getRoles(), UserRole::ENCOUNTER_BETA])));
        if (null === $this->entityManager->getRepository(EncounterAccessGrant::class)->findOneBy(['hospital' => $hospital, 'user' => $owner, 'pluginKey' => null])) {
            $this->entityManager->persist(new EncounterAccessGrant($hospital, $owner, [EncounterGrantAction::Upload, EncounterGrantAction::Review, EncounterGrantAction::ViewCases]));
        }
        $this->entityManager->flush();
    }

    /**
     * @return int number of new visits
     */
    private function addMonth(int $hospitalId, string $month, SampleDataGenerated $event): int
    {
        $hospital = $this->hospital($hospitalId);
        $imports = $this->entityManager->getRepository(Import::class);
        if (null !== $imports->findOneBy(['filePath' => SyntheticEncounterWriter::path($event->seed, (string) $hospital->getPublicId(), $month)])) {
            return 0;
        }

        // Every hospital of the event has an import with synthetic allocations; the same user uploads the visits.
        $uploader = $imports->findOneBy(['hospital' => $hospital], ['id' => 'ASC'])?->getCreatedBy()
            ?? throw new \LogicException(sprintf('Hospital %d has no import with an uploader.', $hospitalId));
        $uploadedAt = min(ImportBatchPlanner::firstDay($month)->modify('last day of this month'), $event->lastDay)->modify('+1 day')->setTime(10, 0);

        $visits = $this->entityManager->wrapInTransaction(
            fn (): int => \count($this->loader->load($hospital, $event->seed, $month, $event->lastDay, $uploader, $uploadedAt)),
        );
        $this->entityManager->clear();

        return $visits;
    }

    private function hospital(int $id): Hospital
    {
        return $this->entityManager->find(Hospital::class, $id) ?? throw new \LogicException(sprintf('Hospital %d does not exist.', $id));
    }
}
