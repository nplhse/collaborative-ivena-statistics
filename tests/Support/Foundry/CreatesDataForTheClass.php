<?php

declare(strict_types=1);

namespace App\Tests\Support\Foundry;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Configuration;

/**
 * Creates the data that all tests of a class start from once, from setUpBeforeClass(), with Foundry factories. With
 * DAMA's #[ShareSetUpBeforeClassChanges] on the class, each test starts from these rows and its own changes are
 * rolled back; the rows themselves are rolled back after the class (#2201). Keep ids in static properties and load
 * the entities again in the test: the entity manager of setUpBeforeClass() is gone by then.
 *
 * @phpstan-require-extends KernelTestCase
 */
trait CreatesDataForTheClass
{
    /**
     * @template T
     *
     * @param \Closure(): T $create
     *
     * @return T
     */
    private static function createDataForTheClass(\Closure $create): mixed
    {
        // Foundry boots per test; before the class it may still hold the container of an earlier kernel, so it is
        // shut down and the bundle boots it with this kernel (as in LoadsFixtureGroups).
        Configuration::shutdown();
        self::bootKernel();
        try {
            return $create();
        } finally {
            self::ensureKernelShutdown();
            Configuration::shutdown();
        }
    }
}
