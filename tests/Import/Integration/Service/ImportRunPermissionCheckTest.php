<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Application\Service\ImportRunPermissionCheck;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Uid\Uuid;

final class ImportRunPermissionCheckTest extends DatabaseKernelTestCase
{
    private ImportRunPermissionCheck $check;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->check = self::getContainer()->get(ImportRunPermissionCheck::class);
    }

    public function testImportWithoutCreatorIsRejected(): void
    {
        self::assertSame(ImportRunReasonCode::MissingCreator, $this->check->failureForReprocess(new Import(), $this->participant()));
    }

    public function testImportWithoutHospitalIsRejected(): void
    {
        $user = $this->participant();
        $import = new Import()->setCreatedBy($user);

        self::assertSame(ImportRunReasonCode::MissingHospital, $this->check->failureForReprocess($import, $user));
    }

    public function testHospitalOwnerMayReprocessTheImportOfAFormerUploader(): void
    {
        $owner = $this->participant();
        $import = $this->import($this->participant(), $this->hospital($owner));

        self::assertNull($this->check->failureForReprocess($import, $owner));
    }

    public function testUserWithoutImportPermissionMayNotReprocess(): void
    {
        $owner = $this->participant();
        $import = $this->import($owner, $this->hospital($owner));

        self::assertSame(ImportRunReasonCode::MissingImportPermission, $this->check->failureForReprocess($import, $this->participant()));
    }

    public function testUserWithImportGrantMayReprocess(): void
    {
        $owner = $this->participant();
        $grantee = $this->participant();
        $hospital = $this->hospital($owner);
        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);

        self::assertNull($this->check->failureForReprocess($this->import($owner, $hospital), $grantee));
    }

    public function testClosureImportNeedsNoExtraRole(): void
    {
        // Closure imports left the beta (#1350): the import permission is enough, as for allocations.
        $owner = $this->participant();
        $import = $this->import($owner, $this->hospital($owner), ImportType::CLOSURE);

        self::assertNull($this->check->failureForReprocess($import, $owner));
    }

    public function testMessageWithoutRunChecksTheCreatorLikeAnUpload(): void
    {
        $import = $this->import($this->participant(), $this->hospital($this->participant()));

        self::assertSame(ImportRunReasonCode::MissingImportPermission, $this->check->failureForRun($import, null));
    }

    public function testRunDecidesByItsTrigger(): void
    {
        $owner = $this->participant();
        $stranger = $this->participant();
        $import = ImportFactory::createOne(['createdBy' => $stranger, 'hospital' => $this->hospital($owner), 'type' => ImportType::ALLOCATION]);
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $runFor = static fn (ImportRunTrigger $trigger, ?User $initiator = null): Uuid => $lifecycle->register((int) $import->getId(), $trigger, $initiator?->getId())->getId();

        self::assertSame(ImportRunReasonCode::MissingImportPermission, $this->check->failureForRun($import, $runFor(ImportRunTrigger::Upload)), 'the uploader lost the permission');
        self::assertNull($this->check->failureForRun($import, $runFor(ImportRunTrigger::BulkReprocess, $owner)), 'the owner starts the run');
        self::assertSame(ImportRunReasonCode::MissingImportPermission, $this->check->failureForRun($import, $runFor(ImportRunTrigger::Reprocess, $stranger)));
        self::assertNull($this->check->failureForRun($import, $runFor(ImportRunTrigger::BatchRequeue)), 'an operator runs the console');
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function hospital(User $owner): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => $owner,
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
    }

    private function import(User $creator, Hospital $hospital, ImportType $type = ImportType::ALLOCATION): Import
    {
        return new Import()
            ->setCreatedBy($creator)
            ->setHospital($hospital)
            ->setType($type);
    }
}
