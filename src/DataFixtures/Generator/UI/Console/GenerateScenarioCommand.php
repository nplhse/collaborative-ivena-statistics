<?php

declare(strict_types=1);

namespace App\DataFixtures\Generator\UI\Console;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\DataFixtures\FixtureVolumeResolver;
use App\DataFixtures\Generator\Application\Catalog\CatalogMismatchException;
use App\DataFixtures\Generator\Application\GenerationPreflight;
use App\DataFixtures\Generator\Application\Scenario\ScenarioCatalog;
use App\DataFixtures\Generator\Application\Scenario\ScenarioGenerator;
use App\DataFixtures\Pattern\Application\InvalidPatternPackageException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;

#[AsCommand(
    name: 'app:generate:scenario',
    description: 'Development only: lay a scenario (mci, icy-road, flu-wave, heat) over existing synthetic data (ADR 022).',
)]
#[When(env: 'dev')]
#[When(env: 'test')]
final readonly class GenerateScenarioCommand
{
    /** Environments where synthetic data may be written; the demo environment of #791 joins this list. */
    private const array ALLOWED_ENVIRONMENTS = ['dev', 'test'];

    public function __construct(
        private FixtureVolumeResolver $volumeResolver,
        private ScenarioGenerator $generator,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private GenerationPreflight $preflight,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
    ) {
    }

    /**
     * @param list<string> $hospital
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Scenario name; empty lists the scenarios')]
        string $scenario = '',
        #[Option(description: 'ID of the dispatch area whose participating hospitals get the scenario', name: 'dispatch-area')]
        string $dispatchArea = '',
        #[Option(description: 'ID of a hospital instead of a dispatch area (repeatable)')]
        array $hospital = [],
        #[Option(description: 'First day of the scenario (YYYY-MM-DD)')]
        string $at = '',
        #[Option(description: 'Seed instead of the configured one')]
        ?int $seed = null,
        #[Option(description: 'Pattern source instead of FIXTURES_PATTERNS: "defaults" or a package (file name in var/patterns/ or a path)')]
        string $patterns = '',
        #[Option(description: 'Apply (or with --remove: delete) the scenario; without it the command only shows the planned counts')]
        bool $apply = false,
        #[Option(description: 'Scales extra cases, MCI patients and closures (0.5–2.0)')]
        float $intensity = 1.0,
        #[Option(description: 'Delete the imports of the scenario starting on --at instead of applying it')]
        bool $remove = false,
    ): int {
        $dryRun = !$apply;
        if (!\in_array($this->environment, self::ALLOWED_ENVIRONMENTS, true)) {
            $io->error(sprintf('Synthetic data is only generated in %s, not in "%s".', implode(' and ', self::ALLOWED_ENVIRONMENTS), $this->environment));

            return Command::FAILURE;
        }
        if ('' === $scenario) {
            $io->table(['Scenario', 'Description'], array_map(
                static fn (\App\DataFixtures\Generator\Application\Scenario\ScenarioDefinition $definition): array => [$definition->name, $definition->description],
                array_values(ScenarioCatalog::all()),
            ));

            return Command::SUCCESS;
        }

        $startDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $at);
        if ($remove) {
            return $this->remove($io, $scenario, $startDay, $at, $seed, $dryRun);
        }
        if (false === $startDay || $startDay->format('Y-m-d') !== $at || ('' === $dispatchArea) === ([] === $hospital)) {
            $io->error('Pass --at=YYYY-MM-DD and either --dispatch-area=<id> or --hospital=<id>.');

            return Command::INVALID;
        }

        try {
            [$hospitals, $area] = '' !== $dispatchArea ? $this->hospitalsIn($dispatchArea) : $this->hospitalsById($hospital);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }

        try {
            $definition = ScenarioCatalog::get($scenario);
            $volume = $this->volumeResolver->resolve();
            if (null !== $seed) {
                $volume = $volume->withSeed($seed);
            }
            if ('' !== $patterns) {
                $volume = $volume->withPatterns($patterns);
            }
            $this->preflight->check($volume);
            $lastDay = $volume->lastDay($this->clock);

            if ($dryRun) {
                $rows = [];
                foreach ($this->generator->plan($definition, $volume, $hospitals, $startDay, $lastDay, $area, $intensity) as $plan) {
                    $rows[] = [(string) $plan->hospital->getName(), implode(' – ', array_unique([$plan->days[0], $plan->lastDay()])), (string) $plan->allocationCount(), (string) \count($plan->closures), (string) $plan->mciPatients];
                }
                $io->table(['Hospital', 'Days', 'Allocations', 'Closures', 'MCI patients'], $rows);
                $io->success('Dry run: nothing was written. Re-run with --apply to apply the scenario.');

                return Command::SUCCESS;
            }

            $rows = [];
            foreach ($this->generator->apply($definition, $volume, $hospitals, $startDay, $lastDay, $area, $intensity) as $result) {
                $rows[] = [$result->hospital, (string) $result->importId, (string) $result->allocations, (string) $result->closures, (string) $result->mciPatients];
            }
        } catch (\DomainException|\InvalidArgumentException|InvalidPatternPackageException|CatalogMismatchException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->table(['Hospital', 'Import', 'Allocations', 'Closures', 'MCI patients'], $rows);
        $io->success(sprintf('Scenario "%s" applied with seed %d. Remove it with --remove --at=%s --apply.', $scenario, $volume->seed, $at));

        return Command::SUCCESS;
    }

    private function remove(SymfonyStyle $io, string $scenario, \DateTimeImmutable|false $startDay, string $at, ?int $seed, bool $dryRun): int
    {
        if (false === $startDay || $startDay->format('Y-m-d') !== $at) {
            $io->error('Pass --at=YYYY-MM-DD with the first day of the scenario to remove.');

            return Command::INVALID;
        }

        try {
            $seed ??= $this->volumeResolver->resolve()->seed;
            if ($dryRun) {
                $imports = $this->generator->removalPreview(ScenarioCatalog::get($scenario), $seed, $startDay);
                $io->table(['Hospital', 'Imports'], array_map(static fn (string $name, int $count): array => [$name, (string) $count], array_keys($imports), array_values($imports)));
                $io->success(\sprintf('Dry run: nothing was deleted. Re-run with --apply to remove the scenario "%s" of %s (seed %d).', $scenario, $at, $seed));

                return Command::SUCCESS;
            }
            $hospitals = $this->generator->remove(ScenarioCatalog::get($scenario), $seed, $startDay);
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('Scenario "%s" of %s removed with seed %d: %s. Projections, views and KPIs are up to date.', $scenario, $at, $seed, implode(', ', $hospitals)));

        return Command::SUCCESS;
    }

    /**
     * The participating hospitals of the dispatch area and the area key of the random streams: the area name,
     * as before #953, so the same seed still yields the same scenario.
     *
     * @return array{0: list<Hospital>, 1: string}
     */
    private function hospitalsIn(string $dispatchArea): array
    {
        $id = trim($dispatchArea);
        $area = ctype_digit($id) && 0 !== (int) $id ? $this->entityManager->find(DispatchArea::class, (int) $id) : null;
        if (!$area instanceof DispatchArea) {
            throw new \InvalidArgumentException(ctype_digit($id) ? sprintf('No dispatch area found with ID %s.', $id) : sprintf('--dispatch-area expects the ID of a dispatch area, not "%s".', $dispatchArea));
        }

        /** @var list<Hospital> $hospitals */
        $hospitals = $this->entityManager->createQueryBuilder()
            ->select('h')
            ->from(Hospital::class, 'h')
            ->where('h.dispatchArea = :area')
            ->andWhere('h.isParticipating = true')
            ->setParameter('area', (int) $area->getId())
            ->orderBy('h.publicId')
            ->getQuery()
            ->getResult();

        return [$hospitals, (string) $area->getName()];
    }

    /**
     * The hospitals and the area key of the random streams: their public ids, as before #953.
     *
     * @param list<string> $ids
     *
     * @return array{0: list<Hospital>, 1: string}
     */
    private function hospitalsById(array $ids): array
    {
        $hospitals = [];
        foreach ($ids as $id) {
            $hospitals[] = HospitalOption::get($this->entityManager, $id);
        }

        return [$hospitals, implode(',', array_map(static fn (Hospital $hospital): string => (string) $hospital->getPublicId(), $hospitals))];
    }
}
