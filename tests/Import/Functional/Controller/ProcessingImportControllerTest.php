<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Browser\Test\HasBrowser;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ProcessingImportControllerTest extends WebTestCase
{
    use HasBrowser;

    public function testProcessingPageShowsStepsForPendingImport(): void
    {
        [$owner, $importId] = $this->createImportForOwner(ImportStatus::PENDING);

        $this->browser()
            ->actingAs($owner)
            ->visit(\sprintf('/import/%d/processing', $importId))
            ->assertSuccessful()
            ->assertSee('Processing Test Import')
            ->assertSeeElement('[data-controller="import-status"]')
            ->assertSeeElement('[data-import-status-target="importMeta"]')
            ->assertSeeElement('[data-import-status-start-polling-value="true"]')
            ->assertSeeElement('[data-step-key="processing"].step-item.active')
            ->assertSeeElement('[data-import-status-target="detailLink"].d-none');
    }

    public function testProcessingPageShowsDetailButtonForCompletedImport(): void
    {
        [$owner, $importId] = $this->createImportForOwner(ImportStatus::COMPLETED);

        $this->browser()
            ->actingAs($owner)
            ->visit(\sprintf('/import/%d/processing', $importId))
            ->assertSuccessful()
            ->assertSeeElement('[data-import-status-start-polling-value="false"]')
            ->assertSeeElement('[data-step-key="result"].step-item.active')
            ->assertSeeElement('[data-import-status-target="detailLink"]:not(.d-none)');
    }

    public function testAQueuedRunIsShownInsteadOfThePreviousResult(): void
    {
        [$owner, $importId] = $this->createImportForOwner(ImportStatus::FAILED);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $import = $em->find(Import::class, $importId);
        self::assertNotNull($import);
        $run = new ImportRun(Uuid::v7(), $import, ImportRunTrigger::Reprocess, createdAt: new \DateTimeImmutable('-10 minutes'));
        $em->persist($run);
        $import->setCurrentRunId($run->getId());
        $em->flush();

        $this->browser()
            ->actingAs($owner)
            ->visit(\sprintf('/import/%d/processing', $importId))
            ->assertSuccessful()
            ->assertSeeElement('[data-import-status-start-polling-value="true"]')
            ->assertSeeElement('[data-status-key="pending"]:not(.d-none)')
            ->assertSeeElement('[data-status-key="failed"].d-none')
            ->assertSeeElement('[data-import-status-target="activityBlock"]:not(.d-none)')
            ->assertSeeIn('[data-test="import-duration-note"]', 'longer than usual')
            ->assertSeeElement('[data-import-status-target="detailLink"].d-none');
    }

    public function testForeignImportProcessingIsNotAccessible(): void
    {
        $owner = UserFactory::createOne([
            'username' => 'owner-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $intruder = UserFactory::createOne([
            'username' => 'intruder-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $createdBy = UserFactory::createOne(['username' => 'creator-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne();

        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $import = ImportFactory::createOne([
            'name' => 'Protected Import',
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::PENDING,
            'filePath' => '/tmp/protected.csv',
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => 12,
            'rowCount' => 5,
            'runCount' => 0,
            'runTime' => 0,
            'createdBy' => $createdBy,
        ]);

        $this->browser()
            ->actingAs($intruder)
            ->visit(\sprintf('/import/%d/processing', $import->getId()))
            ->assertStatus(403);
    }

    /**
     * @return array{0:User,1:int}
     */
    private function createImportForOwner(ImportStatus $status): array
    {
        $owner = UserFactory::createOne([
            'username' => 'owner-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $createdBy = UserFactory::createOne(['username' => 'creator-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $dispatch = DispatchAreaFactory::createOne(['name' => 'Dispatch Area']);

        $hospital = HospitalFactory::createOne([
            'name' => 'St. Test Hospital',
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        $import = ImportFactory::createOne([
            'name' => 'Processing Test Import',
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => $status,
            'filePath' => '/tmp/processing-test.csv',
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => 100,
            'rowCount' => 10,
            'runCount' => 0,
            'runTime' => 0,
            'createdBy' => $createdBy,
        ]);

        return [$owner, (int) $import->getId()];
    }
}
