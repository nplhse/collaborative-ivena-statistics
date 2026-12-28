<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Crud;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Controller\CrudControllerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * #1121: every admin CRUD page has a German title and German field labels. A field without a label falls back to
 * EasyAdmin's English name of the property; the id is the exception, EasyAdmin shows "ID" in every language (#2817).
 *
 * Needs the database: some controllers load choices in configureFields(), for example the MTS alias targets.
 */
#[ResetDatabase]
final class CrudGermanLabelsTest extends KernelTestCase
{
    #[DataProvider('crudControllers')]
    public function testTitlesAndFieldLabelsHaveAGermanTranslation(string $controller): void
    {
        self::bootKernel();
        $instance = self::getContainer()->get($controller);
        self::assertInstanceOf(CrudControllerInterface::class, $instance);
        $translator = self::getContainer()->get(TranslatorInterface::class);

        $crud = $instance->configureCrud(Crud::new())->getAsDto();
        $problems = [];
        foreach (['singular' => $crud->getEntityLabelInSingular(), 'plural' => $crud->getEntityLabelInPlural()] as $name => $label) {
            $problem = $this->problem($label, $translator);
            if (null !== $problem) {
                $problems[] = 'entity label '.$name.': '.$problem;
            }
        }

        foreach ([Crud::PAGE_INDEX, Crud::PAGE_DETAIL] as $page) {
            foreach ($instance->configureFields($page) as $field) {
                if (\is_string($field)) {
                    $problems[] = $page.' field "'.$field.'": no label';

                    continue;
                }
                self::assertInstanceOf(FieldInterface::class, $field);
                $dto = $field->getAsDto();
                if ('id' === $dto->getProperty() && null === $dto->getLabel()) {
                    continue;
                }
                $problem = $this->problem($dto->getLabel(), $translator);
                if (null !== $problem) {
                    $problems[] = $page.' field "'.$dto->getProperty().'": '.$problem;
                }
            }
        }

        self::assertSame([], $problems, $controller);
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function crudControllers(): iterable
    {
        yield from CrudDefaultSortTest::crudControllers();
    }

    /**
     * EasyAdmin translates a plain string label in the default "messages" domain; a TranslatableMessage carries its own.
     */
    private function problem(mixed $label, TranslatorInterface $translator): ?string
    {
        if (false === $label) {
            return null;
        }
        if (null === $label) {
            return 'no label';
        }

        [$id, $domain] = match (true) {
            $label instanceof TranslatableMessage => [$label->getMessage(), $label->getDomain() ?? 'messages'],
            \is_string($label) => [$label, 'messages'],
            default => [null, null],
        };
        if (null === $id || null === $domain) {
            return 'label of type '.get_debug_type($label);
        }

        self::assertInstanceOf(TranslatorBagInterface::class, $translator);

        return $translator->getCatalogue('de')->defines($id, $domain) ? null : 'no German translation for "'.$id.'" in '.$domain;
    }
}
