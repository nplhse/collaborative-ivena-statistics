<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\AssignmentAlias;
use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Domain\Entity\InfectionAlias;
use App\Allocation\Domain\Entity\OccasionAlias;
use App\Allocation\Domain\Entity\ReferenceNameAlias;
use App\Allocation\Domain\Entity\SpecialityAlias;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The alias pages of departments, specialities and assignments share AbstractReferenceNameAliasCrud.
 */
#[ResetDatabase]
final class ReferenceNameAliasCrudTest extends WebTestCase
{
    /**
     * @param class-string<ReferenceNameAlias> $aliasClass
     */
    #[TestWith(['department', DepartmentAlias::class])]
    #[TestWith(['speciality', SpecialityAlias::class])]
    #[TestWith(['assignment', AssignmentAlias::class])]
    #[TestWith(['occasion', OccasionAlias::class])]
    #[TestWith(['infection', InfectionAlias::class])]
    public function testAdminAddsAnAliasWithThePrefilledName(string $type, string $aliasClass): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $owner = match ($type) {
            'department' => DepartmentFactory::createOne(['name' => 'Kardiologie']),
            'speciality' => SpecialityFactory::createOne(['name' => 'Kardiologie']),
            'occasion' => OccasionFactory::createOne(['name' => 'Kardiologie']),
            'infection' => InfectionFactory::createOne(['name' => 'Kardiologie']),
            default => AssignmentFactory::createOne(['name' => 'Kardiologie']),
        };
        $field = \sprintf('%sAlias[%s]', ucfirst($type), $type);

        $crawler = $client->request(Request::METHOD_GET, \sprintf('/admin/%s-alias/new', $type), ['prefillName' => 'Herzmedizin']);
        $form = $crawler->selectButton('Create')->form();
        self::assertSame('', $form->get($field)->getValue(), 'no entry is preselected');
        $client->submit($form, [$field => (string) $owner->getId()]);

        self::assertResponseRedirects();
        $alias = self::getContainer()->get(EntityManagerInterface::class)->getRepository($aliasClass)->findOneBy(['name' => 'Herzmedizin']);
        self::assertSame($owner->getId(), $alias?->getOwner()?->getId());
        self::assertSame(['unambiguous_alias', 'admin'], [$alias->getClassification(), $alias->getSource()]);

        $client->request(Request::METHOD_GET, \sprintf('/admin/%s/%d', $type, $owner->getId()));
        self::assertSelectorTextContains('.content-body', 'Herzmedizin (unambiguous_alias, admin)');
    }

    public function testTheListOfAssignmentsLeadsToTheAliasesAndAnAliasCanBeChanged(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new AssignmentAlias(AssignmentFactory::createOne(['name' => 'Patient']), 'Notarzt', 'unambiguous_alias', 'admin'));
        $entityManager->flush();
        $other = AssignmentFactory::createOne(['name' => 'RD']);

        $client->request(Request::METHOD_GET, '/admin/assignment');
        $client->clickLink('Manage aliases');
        self::assertSelectorTextContains('table', 'Notarzt');

        $crawler = $client->clickLink('Edit');
        $client->submit($crawler->selectButton('Save changes')->form([
            'AssignmentAlias[name]' => 'Notarzt / RD',
            'AssignmentAlias[assignment]' => (string) $other->getId(),
            'AssignmentAlias[note]' => 'Other state',
        ]));

        self::assertResponseRedirects();
        $entityManager->clear();
        $alias = $entityManager->getRepository(AssignmentAlias::class)->findOneBy(['normalizedName' => 'notarzt / rd']);
        self::assertSame(['RD', 'Other state'], [$alias?->getAssignment()?->getName(), $alias?->getNote()]);
    }

    public function testAnAliasThatIsTheNameOfAnotherEntryIsRefused(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $assignment = AssignmentFactory::createOne(['name' => 'RD']);
        AssignmentFactory::createOne(['name' => 'Patient']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/assignment-alias/new');
        $client->submit($crawler->selectButton('Create')->form(['AssignmentAlias[name]' => 'patient', 'AssignmentAlias[assignment]' => (string) $assignment->getId()]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.invalid-feedback, .form-error-message', '"Patient" is already the name of an entry.');
    }
}
