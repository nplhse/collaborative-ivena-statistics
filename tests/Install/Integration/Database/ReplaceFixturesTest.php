<?php

declare(strict_types=1);

namespace App\Tests\Install\Integration\Database;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Install\Infrastructure\Query\ExistingInstallationQuery;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Fixtures never replace real imports (ADR 061), also when `doctrine:fixtures:load` is called directly.
 */
#[ResetDatabase]
final class ReplaceFixturesTest extends KernelTestCase
{
    public function testOnlyImportsOfTheGeneratorsMayBeReplaced(): void
    {
        $this->import('synthetic/allocations/seed-740/defaults/0192d9a4-0000-7000-8000-000000000001/2026-09.csv');
        $this->import('synthetic/encounters/seed-740/export.csv');
        self::assertFalse($this->installation('dev')->hasProtectedImports());

        $this->import('2026/09/upload.csv');
        self::assertTrue($this->installation('dev')->hasProtectedImports());
        self::assertFalse($this->installation('demo')->hasProtectedImports());
    }

    public function testThePurgeOfAFixtureLoadKeepsRealImports(): void
    {
        $import = $this->import('2026/09/upload.csv');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $purger = self::getContainer()->get('doctrine.fixtures.purger.orm_purger_factory')->createForEntityManager(null, $em);

        try {
            $purger->purge();
            self::fail('The purge must refuse a database with real imports.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not synthetic', $exception->getMessage());
        }
        self::assertSame(1, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM import WHERE id = ?', [$import->getId()]));
    }

    /** The closure analysis refers to departments without an ORM association, so the ORM purger alone fails on it. */
    public function testFixturesCanBeLoadedAgainAfterTheClosureAnalysis(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $connection = $em->getConnection();
        $hospital = (int) HospitalFactory::createOne()->getId();
        $department = (int) DepartmentFactory::createOne()->getId();
        $speciality = (int) SpecialityFactory::createOne()->getId();
        $connection->executeStatement("INSERT INTO closure_event (id, hospital_id, event_type, grouping_key, grouping_rule, starts_at, ends_at) VALUES (1, ?, 'single', 'key', 'rule', '2026-11-01 08:00', '2026-11-01 10:00')", [$hospital]);
        $connection->executeStatement("INSERT INTO closure_analysis_interval (id, event_id, hospital_id, speciality_id, department_id, starts_at, ends_at, reason, facility_kind, fingerprint) VALUES (1, 1, ?, ?, ?, '2026-11-01 08:00', '2026-11-01 10:00', 'reason', 'kind', 'print')", [$hospital, $speciality, $department]);

        self::getContainer()->get('doctrine.fixtures.purger.orm_purger_factory')->createForEntityManager(null, $em)->purge();

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM department'));
    }

    private function installation(string $environment): ExistingInstallationQuery
    {
        return new ExistingInstallationQuery(self::getContainer()->get(Connection::class), $environment);
    }

    private function import(string $filePath): Import
    {
        return ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(),
            'createdBy' => UserFactory::createOne(),
            'filePath' => $filePath,
        ]);
    }
}
