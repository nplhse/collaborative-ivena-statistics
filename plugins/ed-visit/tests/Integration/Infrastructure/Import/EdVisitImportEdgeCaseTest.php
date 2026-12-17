<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Encounter\Domain\Enum\AnchorSource;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterSuspectedDuplicate;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitFileBuilder;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitImportRunner;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Edge cases of the ED visit import (#1048): the admitting department and the suspected-duplicate mapping. Moved from
 * the core EncounterImportEdgeCaseTest (#2714). The department lookup itself is tested in
 * tests/Encounter/Integration/Infrastructure/Query/DepartmentCatalogQueryTest.
 */
#[ResetDatabase]
final class EdVisitImportEdgeCaseTest extends KernelTestCase
{
    use EdVisitImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
        $this->uploader = $this->user();
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    public function testAdmittingDepartmentIsStoredOnTheVisit(): void
    {
        $department = DepartmentFactory::createOne(['name' => 'Innere Medizin', 'createdBy' => UserFactory::createOne()]);

        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()
            ->visit('a', '2026-10-01T08:15', overrides: ['admitting_department' => 'innere medizin'])
            ->build(), 'with department');

        self::assertSame($department->getId(), (int) $this->connection()->fetchOne('SELECT admitting_department_id FROM ed_visit WHERE import_id = ?', [$importId]));
    }

    public function testSuspectedDuplicateIsMappedWithBothVisits(): void
    {
        $first = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()->visit('x at 08:00', '2026-10-01T08:00', case: 'case-x')->build(), 'first');
        $second = $this->uploadEncounterFile($this->hospital, $this->uploader, EdVisitFileBuilder::create()
            ->visit('x at 08:05', '', case: 'case-x', overrides: ['first_assessment_contact_at' => '', 'ed_admission_at' => '2026-10-01T08:05'])
            ->build(), 'second');

        $this->entityManager()->clear();
        $duplicate = $this->entityManager()->getRepository(EncounterSuspectedDuplicate::class)->findOneBy(['import' => $second]);
        self::assertInstanceOf(EncounterSuspectedDuplicate::class, $duplicate);
        self::assertSame((int) $this->connection()->fetchOne('SELECT id FROM encounter_suspected_duplicate WHERE import_id = ?', [$second]), $duplicate->getId());
        self::assertSame($second, $duplicate->getImport()->getId());
        self::assertSame($second, (int) $this->connection()->fetchOne('SELECT import_id FROM ed_visit WHERE encounter_id = ?', [$duplicate->getEncounter()->getId()]));
        self::assertSame($first, (int) $this->connection()->fetchOne('SELECT import_id FROM ed_visit WHERE encounter_id = ?', [$duplicate->getExistingEncounter()->getId()]));
        self::assertSame(3, $duplicate->getLineNumber());
        self::assertSame(5, $duplicate->getAnchorDifferenceMinutes());
        self::assertSame(AnchorSource::Admission, $duplicate->getAnchorSource());
        self::assertSame(AnchorSource::Assessment, $duplicate->getExistingAnchorSource());

        $encounterImport = $this->encounterImportOf($second);
        self::assertSame('ed_visit', $encounterImport->getSchema());
        self::assertSame(1, $encounterImport->getSchemaVersion());
        self::assertSame('1', $encounterImport->getProfileVersion());
        self::assertSame('1.0.0', $encounterImport->getToolVersion());
        self::assertNull($encounterImport->getFileRejection());
        self::assertFalse($encounterImport->isSourceFileDeleted());
    }
}
