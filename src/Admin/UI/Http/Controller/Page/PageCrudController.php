<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Page;

use App\Admin\UI\Form\ContentIconType;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Enum\PageKey;
use App\Content\Domain\Enum\PageType;
use App\Shared\Application\Locale\SupportedLocales;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Asset;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Structural page identity (hierarchy, key, visibility). Locale content lives in PageTranslation CRUD. Help articles
 * have their own list ({@see HelpArticleCrudController}, #596).
 *
 * @extends AbstractCrudController<Page>
 */
#[IsGranted('ROLE_ADMIN')]
final class PageCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly AdminUrlGenerator $adminUrlGenerator,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Page::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('label.page', domain: 'content'))
            ->setEntityLabelInPlural(new TranslatableMessage('label.pages', domain: 'content'))
            ->setSearchFields(['id', 'key', 'translations.title', 'translations.slug', 'translations.path'])
            ->setDefaultSort(['parent' => 'ASC', 'sortOrder' => 'ASC'])
            ->addFormTheme('@Admin/form/content_icon_theme.html.twig');
    }

    #[\Override]
    public function configureAssets(Assets $assets): Assets
    {
        return $assets->addAssetMapperEntry(Asset::new('admin-page-form')->onlyOnForms());
    }

    #[\Override]
    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->andWhere('entity.type = :pageType')
            ->setParameter('pageType', PageType::Page);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->update(Crud::PAGE_DETAIL, Action::INDEX, fn (Action $action): Action => $action->setLabel(new TranslatableMessage('admin.page.action.back_to_index', domain: 'admin')))
            ->add(Crud::PAGE_EDIT, Action::INDEX)
            ->update(Crud::PAGE_EDIT, Action::INDEX, fn (Action $action): Action => $action->setLabel(new TranslatableMessage('admin.page.action.back_to_index', domain: 'admin')))
            ->add(Crud::PAGE_DETAIL, $this->createAddTranslationAction())
            ->add(Crud::PAGE_INDEX, $this->createAddTranslationAction());
    }

    private function createAddTranslationAction(): Action
    {
        return Action::new('addTranslation', new TranslatableMessage('admin.page.action.add_translation', domain: 'admin'), 'fas fa-language')
            ->linkToUrl(fn (Page $page): string => $this->adminUrlGenerator
                ->setController(PageTranslationCrudController::class)
                ->setAction(Action::NEW)
                ->unset('entityId')
                ->set('pageId', (string) $page->getId())
                ->generateUrl())
            ->displayIf(static fn (Page $page): bool => array_any(SupportedLocales::ALL, fn (string $locale): bool => !$page->hasTranslation($locale)));
    }

    #[\Override]
    public function createEntity(string $entityFqcn): Page
    {
        return new Page();
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('parent', new TranslatableMessage('label.parent_page', domain: 'messages')))
            ->add(ChoiceFilter::new('visibility', new TranslatableMessage('label.visibility', domain: 'messages'))->setTranslatableChoices($this->visibilityChoices()));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.identity', domain: 'admin'));
        yield ChoiceField::new('key', new TranslatableMessage('label.page_key', domain: 'content'))
            ->setChoices($this->buildPageKeyChoices())
            ->setRequired(false)
            ->allowMultipleChoices(false)
            ->setFormTypeOption('placeholder', '—');
        yield AssociationField::new('parent', 'label.parent_page')->autocomplete();
        yield TextField::new('icon', new TranslatableMessage('label.page_icon', domain: 'content'))
            ->setFormType(ContentIconType::class)
            ->setRequired(false)
            ->hideOnIndex()
            ->setHelp(new TranslatableMessage('label.page_icon_help', domain: 'content'));
        yield ChoiceField::new('visibility', 'label.visibility')
            ->setTranslatableChoices($this->visibilityChoices());
        yield IntegerField::new('sortOrder', 'label.sort_order')->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.translations', domain: 'admin'));
        yield AssociationField::new('translations', new TranslatableMessage('label.page_translations', domain: 'content'))
            ->setTemplatePath('@Admin/page/translations_panel.html.twig')
            ->onlyOnDetail();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')->onlyOnDetail();
        yield DateTimeField::new('createdAt', 'label.created')->onlyOnDetail();
        yield DateTimeField::new('updatedAt', 'label.updated')->onlyOnDetail();
    }

    /**
     * @return array<string, PageKey>
     */
    private function buildPageKeyChoices(): array
    {
        $choices = [];
        foreach (PageKey::cases() as $pageKey) {
            $choices[$this->translator->trans($pageKey->translationKey(), [], 'content')] = $pageKey;
        }

        return $choices;
    }

    /**
     * @return array<string, TranslatableMessage> label by visibility
     */
    private function visibilityChoices(): array
    {
        return [
            Page::VISIBILITY_PUBLIC => new TranslatableMessage('label.public', domain: 'messages'),
            Page::VISIBILITY_AUTHENTICATED => new TranslatableMessage('label.authenticated', domain: 'user'),
        ];
    }
}
