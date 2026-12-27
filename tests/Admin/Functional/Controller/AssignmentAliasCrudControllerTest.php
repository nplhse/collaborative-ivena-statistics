<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\AssignmentAlias;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The alias pages of departments, specialities and assignments share AbstractReferenceNameAliasCrud.
 */
#[ResetDatabase]
final class AssignmentAliasCrudControllerTest extends WebTestCase
{
    public function testAdminAddsAnAliasWithThePrefilledName(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $assignment = AssignmentFactory::createOne(['name' => 'RD']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/assignment-alias/new', ['prefillName' => 'Notarzt / RD']);
        self::assertSame('', $crawler->selectButton('Create')->form()->get('AssignmentAlias[assignment]')->getValue(), 'no entry is preselected');
        $client->submit($crawler->selectButton('Create')->form(['AssignmentAlias[assignment]' => (string) $assignment->getId()]));

        self::assertResponseRedirects();
        $alias = self::getContainer()->get(EntityManagerInterface::class)->getRepository(AssignmentAlias::class)->findOneBy(['name' => 'Notarzt / RD']);
        self::assertSame('RD', $alias?->getAssignment()?->getName());
        self::assertSame(['unambiguous_alias', 'admin'], [$alias->getClassification(), $alias->getSource()]);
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
