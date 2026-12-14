<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Data;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Domain\Entity\Import;
use App\Tests\Acceptance\AcceptanceTestCase;
use App\Tests\Support\Encounter\Poc\InpatientStayPoc;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As the owner of a hospital with the right to upload encounter data, I upload the inpatient stays that the data
 * preparation tool produced. The import report counts them, and I find them in Explore.
 *
 * The file of the test plugin (InpatientStayPoc) has four rows, two of them the same stay: 3 stays are imported and
 * 1 row is a duplicate. Without ED visits, no stay can be assigned to an allocation. The tool itself runs in the
 * browser and has its own JavaScript tests; the story starts from the file it produces.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class UploadEncounterDataStoryTest extends AcceptanceTestCase
{
    private ?string $storedFile = null;

    #[After]
    protected function removeStoredFile(): void
    {
        if (null !== $this->storedFile) {
            @unlink(\dirname(__DIR__, 3).'/'.$this->storedFile);
        }
    }

    public function testAnOwnerUploadsInpatientStaysAndFindsThemInExplore(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice', 'isVerified' => true, 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA']]);
        $state = StateFactory::createOne();
        $hospital = HospitalFactory::createOne(['name' => 'KH Test', 'owner' => $alice, 'state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]);
        $this->grantEncounterActions($hospital, $alice);

        $browser = $this->loginWithConsent($this->browser(), 'alice')
            ->visit('/import/new')
            ->fillField('import_create[name]', 'Inpatient stays October')
            ->selectField('import_create[hospital]', (string) $hospital->getId())
            ->selectField('import_create[type]', 'Encounter data (beta)')
            ->selectField('import_create[encounterSchema]', 'Inpatient stays (test)')
            ->checkField('import_create[encounterConfirmation]')
            ->checkField('import_create[uploadAuthority]')
            ->attachFile('import_create[file]', \dirname(__DIR__, 3).'/'.InpatientStayPoc::CSV)
            ->click('import_create[submit]')
            ->assertSee('New Import has been created successfully!')
        ;
        $import = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Import::class)->findOneBy(['name' => 'Inpatient stays October']);
        self::assertInstanceOf(Import::class, $import);
        $this->storedFile = $import->getFilePath();

        $browser
            ->visit('/import/'.$import->getId())
            ->assertSeeIn('[data-testid="import-status-badge"]', 'Completed')
            ->assertSeeIn('[data-test="encounter-schema"]', 'Inpatient stays (test)')
            ->assertSee('3 Encounters imported')
            ->assertSee('Deduplicated rows (total) 1')
            ->assertSeeIn('[data-test="count-inserted"]', '3')
            ->assertSeeIn('[data-test="count-unassigned"]', '3')
            ->visit('/explore/inpatient-stays/'.$hospital->getId())
            ->assertElementCount('[data-testid="inpatient-stay-row"]', 3)
            ->assertSeeIn('[data-testid="inpatient-stay-list"]', 'I21.4')
        ;
    }

    /**
     * Set by the owner on the encounter access page, which has its own functional tests.
     */
    private function grantEncounterActions(Hospital $hospital, User $user): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new EncounterAccessGrant(
            $entityManager->getReference(Hospital::class, (int) $hospital->getId()),
            $entityManager->getReference(User::class, (int) $user->getId()),
            [EncounterGrantAction::Upload, EncounterGrantAction::Review, EncounterGrantAction::ViewCases],
        ));
        $entityManager->flush();
    }
}
