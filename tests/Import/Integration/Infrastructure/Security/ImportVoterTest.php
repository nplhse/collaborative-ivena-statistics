<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Security;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Security\Voter\ImportVoter;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class ImportVoterTest extends KernelTestCase
{
    private ImportVoter $voter;

    /** @var list<string> */
    private array $storedFiles = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->voter = self::getContainer()->get(ImportVoter::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->storedFiles as $file) {
            @unlink($file);
            @rmdir(\dirname($file));
        }
        $this->storedFiles = [];

        parent::tearDown();
    }

    public function testViewGrantedForHospitalOwner(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::VIEW]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testViewDeniedForForeignParticipant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $intruder = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($intruder), $import, [ImportVoter::VIEW]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testViewDeniedForAnonymousUser(): void
    {
        $import = new Import();

        $vote = $this->voter->vote(new NullToken(), $import, [ImportVoter::VIEW]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testViewDeniedWhenImportHasNoHospital(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = new Import();

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::VIEW]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDownloadSourceDeniedWhenImportHasNoHospital(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $import = new Import();

        $vote = $this->voter->vote($this->createToken($admin), $import, [ImportVoter::DOWNLOAD_SOURCE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDeleteGrantedForHospitalOwner(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testDeleteGrantedForHospitalOwnerEvenWhenNotCreator(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, $creator);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $import->getHospital(),
            'user' => $creator,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testDeleteGrantedForAdmin(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($admin), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testDownloadSourceGrantedForAdmin(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($admin), $import, [ImportVoter::DOWNLOAD_SOURCE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testDownloadSourceGrantedForHospitalOwner(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::DOWNLOAD_SOURCE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testDownloadSourceGrantedForHospitalOwnerOfAClosureImport(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, type: ImportType::CLOSURE);

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::DOWNLOAD_SOURCE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    /** #3287: the file of a copy also holds the rows of the hospital it was uploaded for. */
    public function testDownloadSourceOfACopyFromAnotherHospitalIsDeniedForAnOwnerWhoDidNotCreateIt(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $admin = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $copy = $this->createImportForOwner($owner, $creator);
        $copy->setCopiedFromOtherHospital(true);

        self::assertSame(Voter::ACCESS_DENIED, $this->voter->vote($this->createToken($owner), $copy, [ImportVoter::DOWNLOAD_SOURCE]));
        self::assertSame(Voter::ACCESS_GRANTED, $this->voter->vote($this->createToken($admin), $copy, [ImportVoter::DOWNLOAD_SOURCE]));
        self::assertSame(Voter::ACCESS_GRANTED, $this->voter->vote($this->createToken($owner), $copy, [ImportVoter::VIEW]));
    }

    /** #3403: the owner uploaded the file, so they know its content. */
    public function testDownloadSourceOfACopyFromAnotherHospitalIsGrantedForTheOwnerWhoCreatedIt(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $copy = $this->createImportForOwner($owner);
        $copy->setCopiedFromOtherHospital(true);

        self::assertSame(Voter::ACCESS_GRANTED, $this->voter->vote($this->createToken($owner), $copy, [ImportVoter::DOWNLOAD_SOURCE]));
    }

    public function testDownloadSourceDeniedForTheCreatorWithAnImportGrantWhoIsNotTheOwner(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, $creator);
        HospitalAccessGrantFactory::createOne([
            'hospital' => $import->getHospital(),
            'user' => $creator,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);

        $vote = $this->voter->vote($this->createToken($creator), $import, [ImportVoter::DOWNLOAD_SOURCE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDownloadSourceDeniedForTheOwnerOfAnotherHospital(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $otherOwner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);
        $this->createImportForOwner($otherOwner);

        $vote = $this->voter->vote($this->createToken($otherOwner), $import, [ImportVoter::DOWNLOAD_SOURCE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDownloadSourceDeniedForForeignParticipant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $intruder = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($intruder), $import, [ImportVoter::DOWNLOAD_SOURCE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDeleteDeniedForCreatorWithoutHospitalAccess(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, $creator);

        $vote = $this->voter->vote($this->createToken($creator), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDeleteGrantedForCreatorWithImportGrant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, $creator);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $import->getHospital(),
            'user' => $creator,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);

        $vote = $this->voter->vote($this->createToken($creator), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testDeleteDeniedForForeignParticipant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $intruder = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($intruder), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDeleteDeniedForGranteeWithImportPermissionButNotCreator(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, $creator);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $import->getHospital(),
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);

        $vote = $this->voter->vote($this->createToken($grantee), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testViewGrantedForUserWithImportGrant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $import->getHospital(),
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);

        $vote = $this->voter->vote($this->createToken($grantee), $import, [ImportVoter::VIEW]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testViewDeniedForUserWithOnlyViewGrant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $import->getHospital(),
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        $vote = $this->voter->vote($this->createToken($grantee), $import, [ImportVoter::VIEW]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testReprocessGrantedForHospitalOwnerWhoCreatedTheImport(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, filePath: $this->storedFile());

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testReprocessGrantedForAdmin(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, filePath: $this->storedFile());

        $vote = $this->voter->vote($this->createToken($admin), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testReprocessDeniedForForeignParticipant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $intruder = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, filePath: $this->storedFile());

        $vote = $this->voter->vote($this->createToken($intruder), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testReprocessDeniedWhenTheSourceFileIsGone(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($admin), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_DENIED, $vote);
    }

    public function testDeleteStillGrantedWhenTheSourceFileIsGone(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner);

        $vote = $this->voter->vote($this->createToken($admin), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testReprocessGrantedForAdminWhenTheCreatorLostTheImportPermission(): void
    {
        $admin = UserFactory::new()->asAdmin()->create();
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, $creator, filePath: $this->storedFile());

        $vote = $this->voter->vote($this->createToken($admin), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testReprocessGrantedForOwnerWhenTheCreatorLostTheImportPermission(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, $creator, filePath: $this->storedFile());

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testReprocessGrantedWhileTheCreatorKeepsAnImportGrant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $creator = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, $creator, filePath: $this->storedFile());

        HospitalAccessGrantFactory::createOne([
            'hospital' => $import->getHospital(),
            'user' => $creator,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);

        $vote = $this->voter->vote($this->createToken($creator), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testClosureReprocessByAdminNeedsNoExtraRoleOfTheCreator(): void
    {
        // Closure imports left the beta (#1350): the import permission is enough.
        $admin = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, type: ImportType::CLOSURE, filePath: $this->storedFile());

        $vote = $this->voter->vote($this->createToken($admin), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testClosureReprocessGrantedForTheCreator(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, type: ImportType::CLOSURE, filePath: $this->storedFile());

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::REPROCESS]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testClosureImportIsVisibleLikeOtherImports(): void
    {
        // Closure imports left the beta (#1350): no extra role is needed.
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, type: ImportType::CLOSURE);

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::VIEW]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    public function testClosureImportIsDeletableLikeOtherImports(): void
    {
        // Closure imports left the beta (#1350): no extra role is needed.
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $import = $this->createImportForOwner($owner, type: ImportType::CLOSURE);

        $vote = $this->voter->vote($this->createToken($owner), $import, [ImportVoter::DELETE]);

        self::assertSame(Voter::ACCESS_GRANTED, $vote);
    }

    private function createImportForOwner(object $owner, ?object $createdBy = null, ImportType $type = ImportType::ALLOCATION, string $filePath = '/tmp/test.csv'): object
    {
        $createdBy ??= $owner;
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => $createdBy,
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);

        return ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $createdBy,
            'type' => $type,
            'status' => ImportStatus::PENDING,
            'filePath' => $filePath,
        ]);
    }

    /**
     * Writes a source file under the imports base directory and returns its stored path.
     */
    private function storedFile(): string
    {
        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $testToken = getenv('TEST_TOKEN') ?: '0';
        $targetDir = $importsBaseDir.'/_tests/'.$testToken.'/'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($targetDir, 0775);

        $absolutePath = $targetDir.'/source.csv';
        file_put_contents($absolutePath, "a;b\n");
        $this->storedFiles[] = $absolutePath;

        return ltrim(substr($absolutePath, \strlen($projectDir)), '/');
    }

    private function createToken(User $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }
}
