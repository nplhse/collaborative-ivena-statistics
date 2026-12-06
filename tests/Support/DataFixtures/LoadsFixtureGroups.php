<?php

declare(strict_types=1);

namespace App\Tests\Support\DataFixtures;

use Doctrine\Bundle\FixturesBundle\Loader\SymfonyFixturesLoader;
use Doctrine\Bundle\FixturesBundle\Purger\ORMPurgerFactory;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Configuration;

/**
 * Loads Doctrine fixture groups the way `doctrine:fixtures:load --group=…` does, inside the test transaction.
 *
 * @phpstan-require-extends KernelTestCase
 */
trait LoadsFixtureGroups
{
    /**
     * Loads the groups once for all tests of the class, from setUpBeforeClass(). With DAMA's
     * #[ShareSetUpBeforeClassChanges] on the class, each test starts from these rows and its own changes are
     * rolled back; the rows themselves are rolled back after the class.
     *
     * @param list<string> $groups
     */
    private static function loadFixtureGroupsForTheClass(array $groups): void
    {
        // The fixtures create users with Foundry factories. Foundry boots per test; before the class it may still
        // hold the container of an earlier kernel, so it is shut down and the bundle boots it with this kernel.
        Configuration::shutdown();
        self::bootKernel();
        try {
            self::loadFixtureGroups($groups);
        } finally {
            self::ensureKernelShutdown();
            Configuration::shutdown();
        }
    }

    /**
     * @param list<string> $groups
     * @param bool         $append false empties the tables first, like the command without `--append`
     */
    private static function loadFixtureGroups(array $groups, bool $append = false): void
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
