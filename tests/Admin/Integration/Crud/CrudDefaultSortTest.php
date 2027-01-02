<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Crud;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Controller\CrudControllerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;

/**
 * Every admin list has a natural default sort: a name or another key for master data, newest first for events.
 * The id is at most the tie-breaker that EasyAdmin adds itself (#2547).
 */
final class CrudDefaultSortTest extends KernelTestCase
{
    #[DataProvider('crudControllers')]
    public function testTheListIsNotSortedByIdFirst(string $controller): void
    {
        self::bootKernel();
        $instance = self::getContainer()->get($controller);
        self::assertInstanceOf(CrudControllerInterface::class, $instance);

        $sort = $instance->configureCrud(Crud::new())->getAsDto()->getDefaultSort();

        self::assertNotSame([], $sort, $controller.' has no default sort, so EasyAdmin sorts it by id.');
        self::assertNotSame('id', array_key_first($sort), $controller.' is sorted by id first.');
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function crudControllers(): iterable
    {
        $root = \dirname(__DIR__, 4);
        $finder = new Finder()
            ->files()
            ->in([$root.'/src', ...glob($root.'/plugins/*/src', \GLOB_ONLYDIR)])
            ->name('*CrudController.php')
            ->notName('Abstract*');

        $controllers = [];
        foreach ($finder as $file) {
            $source = $file->getContents();
            if (1 !== preg_match('/^namespace ([^;]+);/m', $source, $namespace)) {
                continue;
            }
            $class = $namespace[1].'\\'.$file->getBasename('.php');
            if (class_exists($class) && is_subclass_of($class, CrudControllerInterface::class)) {
                $controllers[$file->getBasename('.php')] = [$class];
            }
        }
        ksort($controllers);

        yield from $controllers;
    }
}
