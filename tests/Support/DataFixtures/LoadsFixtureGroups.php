<?php

declare(strict_types=1);

namespace App\Tests\Support\DataFixtures;

use Doctrine\Bundle\FixturesBundle\Loader\SymfonyFixturesLoader;
use Doctrine\Bundle\FixturesBundle\Purger\ORMPurgerFactory;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Loads Doctrine fixture groups the way `doctrine:fixtures:load --group=…` does, inside the test transaction.
 *
 * @phpstan-require-extends KernelTestCase
 */
trait LoadsFixtureGroups
{
    /**
     * @param list<string> $groups
     * @param bool         $append false empties the tables first, like the command without `--append`
     */
    private function loadFixtureGroups(array $groups, bool $append = false): void
    {
        $container = self::getContainer();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get(EntityManagerInterface::class);
        /** @var SymfonyFixturesLoader $loader */
        $loader = $container->get('doctrine.fixtures.loader');
        /** @var ORMPurgerFactory $purgerFactory */
        $purgerFactory = $container->get('doctrine.fixtures.purger.orm_purger_factory');

        new ORMExecutor($entityManager, $purgerFactory->createForEntityManager('default', $entityManager, []))->execute($loader->getFixtures($groups), $append);
        $entityManager->clear();
    }
}
