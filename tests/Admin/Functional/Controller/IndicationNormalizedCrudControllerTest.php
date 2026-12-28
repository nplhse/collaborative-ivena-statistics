<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class IndicationNormalizedCrudControllerTest extends WebTestCase
{
    public function testTheFormReplacesTheGroupsOfAnIndication(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());
        $indication = IndicationNormalizedFactory::createOne(['code' => 212, 'name' => 'Trauma room']);
        IndicationGroupFactory::createOne(['name' => 'Cardiology', 'indications' => [$indication]]);
        $trauma = IndicationGroupFactory::createOne(['name' => 'Trauma']);

        $crawler = $client->request(Request::METHOD_GET, \sprintf('/admin/indication-normalized/%d/edit', $indication->getId()));
        $client->submit($crawler->selectButton('Save changes')->form(), ['IndicationNormalized[groups]' => [(string) $trauma->getId()]]);

        self::assertResponseRedirects();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $groups = $entityManager->find(IndicationNormalized::class, $indication->getId())?->getGroups()->toArray() ?? [];
        self::assertSame(['Trauma'], array_map(static fn (IndicationGroup $group): ?string => $group->getName(), array_values($groups)));
    }
}
