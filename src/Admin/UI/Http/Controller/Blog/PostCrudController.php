<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Blog;

use App\Content\Application\Blog\ContentActivityNotifier;
use App\Content\Application\Blog\PostAnnouncementService;
use App\Content\Application\Blog\PostContentSanitizer;
use App\Content\Application\Blog\PostSlugResolver;
use App\Content\Application\Contract\MediaLibraryAdminUrlProviderInterface;
use App\Content\Domain\Entity\Post;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Domain\Exception\PostCannotBeAnnouncedException;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Asset;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextEditorField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use EasyCorp\Bundle\EasyAdminBundle\Twig\Component\Option\BadgeVariant;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractCrudController<Post>
 */
#[IsGranted('ROLE_ADMIN')]
final class PostCrudController extends AbstractCrudController
{
    private const string ANNOUNCE_CSRF_TOKEN_ID = 'admin_post_announce';

    public function __construct(
        private readonly PostSlugResolver $postSlugResolver,
        private readonly TranslatorInterface $translator,
        private readonly PostContentSanitizer $postContentSanitizer,
        private readonly MediaLibraryAdminUrlProviderInterface $mediaLibraryAdminUrlProvider,
        private readonly ContentActivityNotifier $contentActivityNotifier,
        private readonly ClockInterface $clock,
        private readonly PostAnnouncementService $postAnnouncementService,
        private readonly UserRepository $userRepository,
        private readonly AdminUrlGenerator $adminUrlGenerator,
    ) {
    }

    #[\Override]
    public static function getEntityFqcn(): string
    {
        return Post::class;
    }

    #[\Override]
    public function configureAssets(Assets $assets): Assets
    {
        return $assets
            ->addCssFile(Asset::new('styles/admin/trix-content.css')->onlyOnForms())
            ->addJsFile(Asset::new('admin-trix-blocks.js')->onlyOnForms());
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular(new TranslatableMessage('label.blog.post', domain: 'content'))
            ->setEntityLabelInPlural(new TranslatableMessage('label.blog.posts', domain: 'content'))
            ->setSearchFields(['id', 'title', 'slug', 'category.name', 'tags.name'])
            ->setDefaultSort(['publishedAt' => 'DESC', 'id' => 'DESC']);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        // Sends the post as an announcement notification to every enabled user, once (#1486).
        $announce = Action::new('announcePost', new TranslatableMessage('admin.post.action.announce', domain: 'content'), 'fas fa-bullhorn')
            ->displayIf(fn (Post $post): bool => $post->canBeAnnounced($this->clock->now()))
            ->linkToUrl(fn (Post $post): string => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(self::class)
                ->setAction('announcePost')
                ->setEntityId($post->getId())
                ->set('token', $this->container->get('security.csrf.token_manager')->getToken(self::ANNOUNCE_CSRF_TOKEN_ID)->getValue())
                ->generateUrl())
            ->renderAsForm()
            ->askConfirmation(fn (Post $post): TranslatableMessage => new TranslatableMessage('admin.post.action.announce.confirm', [
                'title' => (string) $post->getTitle(),
                'count' => \count($this->userRepository->findEnabledUserIds()),
            ], 'content'));

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_DETAIL, $announce)
            ->add(Crud::PAGE_EDIT, Action::INDEX);
    }

    #[AdminRoute(path: '/{entityId}/announce', name: 'announce', options: ['methods' => ['POST']])]
    public function announcePost(#[MapEntity(id: 'entityId')] Post $post, Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(self::ANNOUNCE_CSRF_TOKEN_ID, $request->query->getString('token'))) {
            $this->addFlash('danger', new TranslatableMessage('flash.admin.post.invalid_token', domain: 'content'));
        } else {
            try {
                $this->postAnnouncementService->announce($post);
                $this->addFlash('success', new TranslatableMessage('flash.admin.post.announced', ['title' => (string) $post->getTitle()], 'content'));
            } catch (PostCannotBeAnnouncedException) {
                $this->addFlash('warning', new TranslatableMessage('flash.admin.post.not_announceable', domain: 'content'));
            }
        }

        return $this->redirect($this->adminUrlGenerator
            ->unsetAll()
            ->setController(self::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($post->getId())
            ->generateUrl());
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(ChoiceFilter::new('status', new TranslatableMessage('label.status', domain: 'messages'))->setTranslatableChoices([PostStatus::DRAFT->value => new TranslatableMessage('label.draft', domain: 'messages'), PostStatus::PUBLISHED->value => new TranslatableMessage('label.published', domain: 'messages')]))
            ->add(EntityFilter::new('category', new TranslatableMessage('label.category', domain: 'messages')))
            ->add(BooleanFilter::new('pinned', new TranslatableMessage('admin.post.field.pinned', domain: 'content')))
            ->add(DateTimeFilter::new('publishedAt', new TranslatableMessage('label.published_at', domain: 'messages')));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.identity', domain: 'admin'));
        yield TextField::new('title', 'label.title');
        yield TextField::new('slug', 'label.slug')
            ->setRequired(false)
            ->setHelp(new TranslatableMessage('help.blog.slug', domain: 'content'))
            ->hideOnIndex();
        yield AssociationField::new('category', 'label.category');
        yield AssociationField::new('tags', 'label.tags')->autocomplete()->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.publishing', domain: 'admin'));
        yield ChoiceField::new('status', 'label.status')
            ->setChoices([
                'label.draft' => PostStatus::DRAFT,
                'label.published' => PostStatus::PUBLISHED,
            ])
            ->renderAsBadges([
                PostStatus::DRAFT->value => 'secondary',
                PostStatus::PUBLISHED->value => 'success',
            ])
            ->setBadgeVariant(BadgeVariant::Dot);
        yield DateTimeField::new('publishedAt', 'label.published_at')
            ->setHelp(new TranslatableMessage('help.blog.published_at', domain: 'content'));
        yield BooleanField::new('pinned', new TranslatableMessage('admin.post.field.pinned', domain: 'content'))
            ->setHelp(new TranslatableMessage('admin.post.field.pinned.help', domain: 'content'));
        yield DateTimeField::new('announcedAt', new TranslatableMessage('admin.post.field.announced_at', domain: 'content'))
            ->setFormat('dd.MM.yy HH:mm')
            ->onlyOnDetail();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.content', domain: 'admin'));
        yield TextEditorField::new('content', 'label.content')
            ->setNumOfRows(20)
            ->setHelp($this->buildContentHelp())
            ->setFormTypeOption('help_html', true)
            ->hideOnIndex();

        yield FormField::addFieldset(new TranslatableMessage('admin.fieldset.metadata', domain: 'admin'));
        yield IdField::new('id')->onlyOnDetail();
        // The author's account was deleted; the post stays (#2104). An empty updatedBy can also mean "never edited".
        yield AssociationField::new('createdBy', 'label.created_by')
            ->formatValue(fn (mixed $value): mixed => $value ?? $this->translator->trans('blog.meta.deleted_author', [], 'content'))
            ->onlyOnDetail();
        yield AssociationField::new('updatedBy', 'label.updated_by')->onlyOnDetail();
        yield DateTimeField::new('createdAt', 'label.created')->setFormat('dd.MM.yy HH:mm')->onlyOnDetail();
        yield DateTimeField::new('updatedAt', 'label.updated')->setFormat('dd.MM.yy HH:mm')->onlyOnDetail();
    }

    /**
     * @return FormBuilderInterface<Post>
     */
    #[\Override]
    public function createNewFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        /** @psalm-suppress ArgumentTypeCoercion */
        $builder = parent::createNewFormBuilder($entityDto, $formOptions, $context);
        $this->addSlugResolutionListener($builder);

        return $builder;
    }

    /**
     * @return FormBuilderInterface<Post>
     */
    #[\Override]
    public function createEditFormBuilder(EntityDto $entityDto, KeyValueStore $formOptions, AdminContext $context): FormBuilderInterface
    {
        /** @psalm-suppress ArgumentTypeCoercion */
        $builder = parent::createEditFormBuilder($entityDto, $formOptions, $context);
        $this->addSlugResolutionListener($builder);

        return $builder;
    }

    #[\Override]
    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof Post) {
            return;
        }

        $this->preparePost($entityInstance, null);

        parent::persistEntity($entityManager, $entityInstance);

        $this->contentActivityNotifier->postPublishedIfApplicable($entityInstance, null);
    }

    #[\Override]
    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if (!$entityInstance instanceof Post) {
            return;
        }

        $previousStatus = $this->originalPostStatus($entityManager, $entityInstance);
        $previousPublishedAt = $this->originalPublishedAt($entityManager, $entityInstance);
        $this->preparePost($entityInstance, $entityInstance->getId());

        parent::updateEntity($entityManager, $entityInstance);

        $this->contentActivityNotifier->postPublishedIfApplicable(
            $entityInstance,
            $previousStatus,
            $previousPublishedAt,
        );
    }

    /**
     * @param FormBuilderInterface<Post> $builder
     */
    private function addSlugResolutionListener(FormBuilderInterface $builder): void
    {
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $post = $event->getData();
            if (!$post instanceof Post) {
                return;
            }

            if ('' === trim((string) $post->getTitle())) {
                return;
            }

            $this->postSlugResolver->resolve($post, $post->getId());
        }, 512);
    }

    private function originalPostStatus(EntityManagerInterface $entityManager, Post $post): ?PostStatus
    {
        $original = $entityManager->getUnitOfWork()->getOriginalEntityData($post);
        $status = $original['status'] ?? null;
        if ($status instanceof PostStatus) {
            return $status;
        }

        if (\is_string($status)) {
            return PostStatus::tryFrom($status);
        }

        return null;
    }

    private function originalPublishedAt(EntityManagerInterface $entityManager, Post $post): ?\DateTimeImmutable
    {
        $original = $entityManager->getUnitOfWork()->getOriginalEntityData($post);
        $publishedAt = $original['publishedAt'] ?? null;
        if ($publishedAt instanceof \DateTimeImmutable) {
            return $publishedAt;
        }

        if ($publishedAt instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($publishedAt);
        }

        return null;
    }

    private function preparePost(Post $post, ?int $excludeId): void
    {
        $this->ensurePublishDataConsistency($post);
        $this->postSlugResolver->resolve($post, $excludeId);
        $post->setContent($this->postContentSanitizer->sanitize((string) $post->getContent()));
    }

    private function ensurePublishDataConsistency(Post $post): void
    {
        if (PostStatus::PUBLISHED === $post->getStatus() && !$post->getPublishedAt() instanceof \DateTimeImmutable) {
            $post->setPublishedAt($this->clock->now());
        }
    }

    private function buildContentHelp(): string
    {
        return $this->buildMediaLibraryHelp()
            .' '.$this->translator->trans('help.blog.image_layout', [], 'content');
    }

    private function buildMediaLibraryHelp(): string
    {
        $url = htmlspecialchars(
            $this->mediaLibraryAdminUrlProvider->getIndexUrl(),
            ENT_QUOTES | ENT_HTML5,
        );

        return $this->translator->trans('help.blog.media_library', [], 'content')
            .sprintf(' <a href="%s" target="_blank" rel="noopener">%s</a>.', $url, $this->translator->trans('label.media_library', [], 'content'));
    }
}
