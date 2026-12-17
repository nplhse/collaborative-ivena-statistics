<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Blog;

use App\Content\Domain\Entity\PostComment;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractCrudController<PostComment>
 */
#[IsGranted('ROLE_ADMIN')]
final class PostCommentCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return PostComment::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('label.blog.comment', domain: 'content'))
            ->setEntityLabelInPlural(new TranslatableMessage('label.blog.comments', domain: 'content'))
            ->setSearchFields(['id', 'content', 'author.username', 'post.title'])
            ->setDefaultSort(['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        // Editing stays disabled; a redaction on request is its own action without audit copies (ADR 052, section 6).
        $redact = Action::new('redact', new TranslatableMessage('admin.blog_comment.action.redact', domain: 'admin'), 'fas fa-eraser')
            ->linkToUrl(fn (PostComment $comment): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setRoute(PostCommentRedactionController::ROUTE, ['id' => $comment->getId()])
                ->generateUrl());

        return $actions
            ->disable(Action::NEW, Action::EDIT, Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_DETAIL, $redact);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('post', new TranslatableMessage('label.post', domain: 'messages')))
            ->add(EntityFilter::new('author', new TranslatableMessage('label.author', domain: 'messages'))->autocomplete())
            ->add(NullFilter::new('redactedAt', new TranslatableMessage('admin.blog_comment.filter.redacted', domain: 'admin'))->setChoiceLabels(new TranslatableMessage('admin.blog_comment.filter.redacted.no', domain: 'admin'), new TranslatableMessage('admin.blog_comment.filter.redacted.yes', domain: 'admin')))
            ->add(DateTimeFilter::new('createdAt', new TranslatableMessage('label.created', domain: 'messages')));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.identity', domain: 'admin'));
        yield AssociationField::new('post', 'label.post')->setDisabled();
        // The author's account was deleted; the comment stays (#1676, #2303).
        yield AssociationField::new('author', 'label.author')
            ->formatValue(fn (mixed $value): mixed => $value ?? $this->translator->trans('blog.comments.deleted_author', [], 'content'))
            ->setDisabled();
        yield AssociationField::new('parent', 'label.parent')->setDisabled()->onlyOnDetail();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.content', domain: 'admin'));
        yield TextareaField::new('content', 'label.content')->setDisabled()->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')->onlyOnDetail();
        yield DateTimeField::new('createdAt', 'label.created')->setFormat('dd.MM.yy HH:mm')->hideOnForm();
        yield DateTimeField::new('redactedAt', new TranslatableMessage('admin.blog_comment.redacted_at', domain: 'admin'))->setFormat('dd.MM.yy HH:mm')->onlyOnDetail();
    }
}
