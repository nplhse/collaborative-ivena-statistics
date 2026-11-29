<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\HospitalAccessGrant;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class HospitalAccessGrantCrudControllerTest extends WebTestCase
{
    use Factories;

    public function testAdminCanCreateHospitalAccessGrant(): void
    {
        $client = self::createClient();

        $admin = UserFactory::new()->asAdmin()->create([
            'username' => 'grant-admin',
        ]);
        $user = UserFactory::createOne([
            'username' => 'grant-user',
        ]);
        $hospital = HospitalFactory::createOne();

        $client->loginUser($admin);
        $crawler = $client->request(Request::METHOD_GET, '/admin/hospital-access-grant/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Create')->form();
        $this->selectChoice($form, 'HospitalAccessGrant[hospital]', (string) $hospital->getId());
        $this->selectChoice($form, 'HospitalAccessGrant[user]', (string) $user->getId());
        $this->selectChoice($form, 'HospitalAccessGrant[permissions]', [
            (string) HospitalPermission::View->value,
            (string) HospitalPermission::Statistics->value,
        ]);
        $client->submit($form);
        $client->followRedirect();
        self::assertResponseIsSuccessful();

        $grant = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(HospitalAccessGrant::class)
            ->findOneBy(['hospital' => $hospital, 'user' => $user]);

        self::assertNotNull($grant);
        self::assertTrue(HospitalPermissionMask::has($grant->getPermissions(), HospitalPermission::Statistics));
    }

    public function testEditingAGrantStoresTheNewPermissions(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'grant-admin']));
        $grant = HospitalAccessGrantFactory::createOne(['user' => UserFactory::createOne(['username' => 'grant-user'])]);
        $form = $client->request(Request::METHOD_GET, '/admin/hospital-access-grant/'.$grant->getId().'/edit')
            ->selectButton('Save changes')->form();
        $this->selectChoice($form, 'HospitalAccessGrant[permissions]', [(string) HospitalPermission::View->value, (string) HospitalPermission::Export->value]);

        $client->submit($form);

        self::assertResponseRedirects();
        self::assertSame(
            HospitalPermission::View->value | HospitalPermission::Export->value,
            $this->storedGrant((int) $grant->getId())?->getPermissions(),
        );
    }

    public function testDeletingAGrantRemovesIt(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'grant-admin']));
        $grantId = (int) HospitalAccessGrantFactory::createOne(['user' => UserFactory::createOne(['username' => 'grant-user'])])->getId();
        $token = (string) $client->request(Request::METHOD_GET, '/admin/hospital-access-grant')
            ->filter('#action-confirmation-form input[name="token"]')->attr('value');

        $client->request(Request::METHOD_POST, '/admin/hospital-access-grant/'.$grantId.'/delete', ['token' => $token]);

        self::assertResponseRedirects();
        self::assertNull($this->storedGrant($grantId));
    }

    private function storedGrant(int $id): ?HospitalAccessGrant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return $entityManager->find(HospitalAccessGrant::class, $id);
    }

    /**
     * @param list<string>|string $value
     */
    private function selectChoice(Form $form, string $name, array|string $value): void
    {
        $field = $form->get($name);
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->select($value);
    }
}
