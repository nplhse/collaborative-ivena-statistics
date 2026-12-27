<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Hospitals;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Entity\HospitalShortNameSighting;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Security\CsrfTokens;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * IVENA short names in the hospital settings and on the hospital page (#2646). Invented hospitals: the uploader may
 * import for "Klinikum Nord" only; "Kreiskrankenhaus Süd" belongs to someone else.
 */
#[ResetDatabase]
final class HospitalShortNamesControllerTest extends WebTestCase
{
    use CsrfTokens;

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    private User $uploader;

    private Hospital $nord;

    private Hospital $sued;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->nord = $this->hospital('Klinikum Nord');
        $this->sued = $this->hospital('Kreiskrankenhaus Süd');
        $this->uploader = $this->participant();
        $this->grant($this->nord, $this->uploader, [HospitalPermission::View, HospitalPermission::Import]);
    }

    public function testSettingsListTheHospitalsNamesAndUnassignedNamesFromFilesOfItsUploadersHospitals(): void
    {
        $this->shortName('KH Nord', $this->nord, sightedIn: [[$this->nord, 120]]);
        $this->shortName('Nord Klinikum', null, sightedIn: [[$this->nord, 30]]);
        $this->shortName('KKH Süd', null, sightedIn: [[$this->sued, 45]]);
        $this->client->loginUser($this->uploader);

        $this->client->request(Request::METHOD_GET, $this->url($this->nord));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-test="hospital-short-names-assigned"] [data-short-name="KH Nord"]', 'Klinikum Nord: 120 rows');
        self::assertSelectorTextContains('[data-test="hospital-short-names-unassigned"] [data-short-name="Nord Klinikum"]', 'Klinikum Nord: 30 rows');
        self::assertSelectorNotExists('[data-short-name="KKH Süd"]');
    }

    public function testUploaderAssignsAnUnassignedNameFoundInFilesOfTheirHospital(): void
    {
        $name = $this->shortName('Nord Klinikum', null, sightedIn: [[$this->nord, 30]]);
        $this->client->loginUser($this->uploader);
        $crawler = $this->client->request(Request::METHOD_GET, $this->url($this->nord));

        $this->client->submit($crawler->filter('[data-short-name="Nord Klinikum"] form')->form());

        self::assertResponseRedirects($this->url($this->nord));
        $this->entityManager->clear();
        self::assertSame($this->nord->getId(), $this->entityManager->find(HospitalShortName::class, $name->getId())?->getHospital()?->getId());
        self::assertSame(1, $this->entityManager->getRepository(AuditEntry::class)->count(['intent' => 'hospital.short_name.assigned']));

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', '"Nord Klinikum" is now assigned to this hospital.');
        self::assertSelectorExists(\sprintf('.alert-success a[href="/import?hospitalId=%d"]', $this->nord->getId()));
    }

    public function testNameFoundOnlyInFilesOfAnotherHospitalCannotBeAssigned(): void
    {
        $name = $this->shortName('KKH Süd', null, sightedIn: [[$this->sued, 45]]);
        $this->client->loginUser($this->uploader);

        $this->client->request(Request::METHOD_POST, $this->url($this->nord).'/'.$name->getId().'/assign', [
            '_token' => $this->csrfToken($this->client, 'hospital_short_name_'.$name->getId()),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(HospitalShortName::class, $name->getId())?->getHospital());
    }

    public function testUploaderReleasesANameOfTheirHospital(): void
    {
        $name = $this->shortName('KH Nord', $this->nord, sightedIn: [[$this->nord, 120]]);
        $this->client->loginUser($this->uploader);
        $crawler = $this->client->request(Request::METHOD_GET, $this->url($this->nord));

        $this->client->submit($crawler->filter('[data-short-name="KH Nord"] form')->form());

        self::assertResponseRedirects($this->url($this->nord));
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(HospitalShortName::class, $name->getId())?->getHospital());
    }

    public function testANameOfAnotherHospitalCannotBeReleasedThroughTheOwnHospital(): void
    {
        $name = $this->shortName('KKH Süd', $this->sued, sightedIn: []);
        $this->client->loginUser($this->uploader);

        $this->client->request(Request::METHOD_POST, $this->url($this->nord).'/'.$name->getId().'/release', [
            '_token' => $this->csrfToken($this->client, 'hospital_short_name_'.$name->getId()),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->entityManager->clear();
        self::assertSame($this->sued->getId(), $this->entityManager->find(HospitalShortName::class, $name->getId())?->getHospital()?->getId());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function changes(): iterable
    {
        yield 'assign' => ['assign'];
        yield 'release' => ['release'];
    }

    #[DataProvider('changes')]
    public function testViewPermissionIsNotEnoughToChangeTheNames(string $action): void
    {
        $name = $this->shortName('KH Nord', $this->nord, sightedIn: []);
        $viewer = $this->participant();
        $this->grant($this->nord, $viewer, [HospitalPermission::View]);
        $this->client->loginUser($viewer);

        $this->client->request(Request::METHOD_POST, $this->url($this->nord).'/'.$name->getId().'/'.$action, [
            '_token' => $this->csrfToken($this->client, 'hospital_short_name_'.$name->getId()),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testViewPermissionShowsTheNamesOnTheHospitalPageButNotTheSettings(): void
    {
        $this->shortName('KH Nord', $this->nord, sightedIn: []);
        $viewer = $this->participant();
        $this->grant($this->nord, $viewer, [HospitalPermission::View]);
        $this->client->loginUser($viewer);

        $this->client->request(Request::METHOD_GET, '/explore/hospital/'.$this->nord->getPublicIdString());

        self::assertSelectorTextContains('[data-testid="hospital-short-names"]', 'KH Nord');
        self::assertSelectorNotExists('[data-testid="hospital-short-names-manage"]');
        $this->client->request(Request::METHOD_GET, $this->url($this->nord));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testHospitalPageHidesTheNamesFromParticipantsWithoutAccess(): void
    {
        $this->shortName('KH Nord', $this->nord, sightedIn: []);
        $this->client->loginUser($this->participant());

        $this->client->request(Request::METHOD_GET, '/explore/hospital/'.$this->nord->getPublicIdString());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="hospital-short-names"]');
    }

    private function url(Hospital $hospital): string
    {
        return '/hospitals/'.$hospital->getId().'/edit/short-names';
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function hospital(string $name): Hospital
    {
        return HospitalFactory::createOne([
            'name' => $name,
            'owner' => $this->participant(),
            'createdBy' => UserFactory::createOne(),
            'state' => StateFactory::createOne(),
            'dispatchArea' => DispatchAreaFactory::createOne(),
        ]);
    }

    /**
     * @param list<HospitalPermission> $permissions
     */
    private function grant(Hospital $hospital, User $user, array $permissions): void
    {
        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $user,
            'permissions' => HospitalPermissionMask::fromPermissions($permissions),
            'createdBy' => $hospital->getOwner(),
        ]);
    }

    /**
     * @param list<array{Hospital, int}> $sightedIn hospital the files were imported for, rows
     */
    private function shortName(string $name, ?Hospital $hospital, array $sightedIn): HospitalShortName
    {
        $shortName = new HospitalShortName($name, $hospital instanceof Hospital ? $this->entityManager->getReference(Hospital::class, $hospital->getId()) : null);
        $this->entityManager->persist($shortName);
        foreach ($sightedIn as [$sightedHospital, $rows]) {
            $this->entityManager->persist(new HospitalShortNameSighting($shortName, $this->entityManager->getReference(Hospital::class, $sightedHospital->getId()), 1, $rows));
        }
        $this->entityManager->flush();

        return $shortName;
    }
}
