<?php

declare(strict_types=1);

namespace App\Content\UI\Http\Controller;

use App\Content\Application\Blog\ContentActivityNotifier;
use App\Content\Application\Blog\PostContentSanitizer;
use App\Content\Domain\Entity\Post;
use App\Content\Domain\Entity\PostComment;
use App\Content\Infrastructure\Repository\PostCategoryRepository;
use App\Content\Infrastructure\Repository\PostCommentRepository;
use App\Content\Infrastructure\Repository\PostRepository;
use App\Content\Infrastructure\Repository\PostTagRepository;
use App\Content\UI\Http\DTO\BlogListQueryParametersDTO;
use App\Shared\Domain\DatabaseId;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Pagination\PaginationInterface;
use Symfony\UX\Pagination\PaginatorInterface;

final class BlogController extends AbstractController
{
    public function __construct(
        private readonly PostRepository $postRepository,
        private readonly PostCategoryRepository $categoryRepository,
        private readonly PostTagRepository $tagRepository,
        private readonly PostCommentRepository $postCommentRepository,
        private readonly PostContentSanitizer $postContentSanitizer,
        private readonly TranslatorInterface $translator,
        private readonly EntityManagerInterface $entityManager,
        private readonly ContentActivityNotifier $contentActivityNotifier,
        private readonly PaginatorInterface $paginator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/blog', name: 'app_blog_index', methods: ['GET'])]
    public function index(#[MapQueryString] BlogListQueryParametersDTO $query): Response
    {
        $paginator = $this->paginatePosts($this->postRepository->publishedQuery(), $query);

        return $this->render('@Content/blog/index.html.twig', [
            'paginator' => $paginator,
            'previews' => $this->buildPreviews($paginator),
            'comment_counts' => $this->buildCommentCounts($paginator),
            'list_title' => 'blog.list.all_posts',
            'list_title_params' => [],
            ...$this->buildSidebarData(),
        ]);
    }

    #[Route('/blog/category/{slug}', name: 'app_blog_category', methods: ['GET'])]
    public function category(string $slug, #[MapQueryString] BlogListQueryParametersDTO $query): Response
    {
        $category = $this->categoryRepository->findOneBySlug($slug);
        if (!$category instanceof \App\Content\Domain\Entity\PostCategory) {
            throw $this->createNotFoundException($this->translator->trans('error.blog.category_not_found', [], 'content'));
        }

        $paginator = $this->paginatePosts($this->postRepository->publishedByCategoryQuery($slug), $query);

        return $this->render('@Content/blog/index.html.twig', [
            'paginator' => $paginator,
            'previews' => $this->buildPreviews($paginator),
            'comment_counts' => $this->buildCommentCounts($paginator),
            'activeCategory' => $category,
            'list_title' => 'blog.list.category',
            'list_title_params' => ['name' => $category->getName()],
            ...$this->buildSidebarData(),
        ]);
    }

    #[Route('/blog/tag/{slug}', name: 'app_blog_tag', methods: ['GET'])]
    public function tag(string $slug, #[MapQueryString] BlogListQueryParametersDTO $query): Response
    {
        $tag = $this->tagRepository->findOneBySlug($slug);
        if (!$tag instanceof \App\Content\Domain\Entity\PostTag) {
            throw $this->createNotFoundException($this->translator->trans('error.blog.tag_not_found', [], 'content'));
        }

        $paginator = $this->paginatePosts($this->postRepository->publishedByTagQuery($slug), $query);

        return $this->render('@Content/blog/index.html.twig', [
            'paginator' => $paginator,
            'previews' => $this->buildPreviews($paginator),
            'comment_counts' => $this->buildCommentCounts($paginator),
            'activeTag' => $tag,
            'list_title' => 'blog.list.tag',
            'list_title_params' => ['name' => $tag->getName()],
            ...$this->buildSidebarData(),
        ]);
    }

    #[Route('/blog/rss.xml', name: 'app_blog_rss', methods: ['GET'])]
    public function rss(): Response
    {
        $xml = $this->renderView('@Content/blog/rss.xml.twig', [
            'posts' => $this->postRepository->findPublishedForIndex(30),
            'buildDate' => $this->clock->now(),
        ]);

        return new Response($xml, Response::HTTP_OK, ['Content-Type' => 'application/rss+xml; charset=UTF-8']);
    }

    #[Route('/blog/{slug}', name: 'app_blog_show', methods: ['GET'])]
    public function show(string $slug): Response
    {
        $post = $this->postRepository->findPublishedBySlug($slug);
        if (!$post instanceof Post) {
            throw $this->createNotFoundException($this->translator->trans('error.blog.post_not_found', [], 'content'));
        }

        return $this->render('@Content/blog/show.html.twig', [
            'post' => $post,
            'content' => $this->postContentSanitizer->sanitize((string) $post->getContent()),
            'comments' => $this->postCommentRepository->findRootCommentsForPost($post),
            'comment_count' => $this->postCommentRepository->countForPost($post),
            'previous_post' => $this->postRepository->findPreviousPublishedPost($post),
            'next_post' => $this->postRepository->findNextPublishedPost($post),
            ...$this->buildSidebarData(),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/blog/{slug}/comments', name: 'app_blog_comment_create', methods: ['POST'])]
    public function createComment(string $slug, Request $request): RedirectResponse
    {
        $post = $this->postRepository->findPublishedBySlug($slug);
        if (!$post instanceof Post) {
            throw $this->createNotFoundException($this->translator->trans('error.blog.post_not_found', [], 'content'));
        }

        $postId = $post->getId();
        if (null === $postId) {
            throw $this->createNotFoundException($this->translator->trans('error.blog.post_not_found', [], 'content'));
        }

        if (!$this->isCsrfTokenValid('comment_'.$postId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException($this->translator->trans('error.blog.invalid_csrf', [], 'content'));
        }

        $content = trim((string) $request->request->get('content'));
        if ('' === $content) {
            $this->addFlash('error', $this->translator->trans('flash.blog.comment.empty', [], 'content'));

            return $this->redirectToRoute('app_blog_show', ['slug' => $slug]);
        }

        $comment = new PostComment();
        $comment->setPost($post);
        $comment->setContent($content);

        $author = $this->getUser();
        if (!$author instanceof User) {
            throw $this->createAccessDeniedException($this->translator->trans('error.blog.user_not_found', [], 'content'));
        }
        $comment->setAuthor($author);

        $parentId = DatabaseId::fromInput($request->request->get('parent_id'));
        if (null !== $parentId) {
            $parent = $this->postCommentRepository->find($parentId);
            if ($parent instanceof PostComment && $parent->getPost()?->getId() === $post->getId()) {
                $comment->setParent($parent);
            }
        }

        $this->entityManager->persist($comment);
        $this->entityManager->flush();

        $this->contentActivityNotifier->commentCreated($comment);

        $this->addFlash('success', $this->translator->trans('flash.blog.comment.created', [], 'content'));

        return $this->redirectToRoute('app_blog_show', ['slug' => $slug], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return PaginationInterface<mixed>
     */
    private function paginatePosts(QueryBuilder $posts, BlogListQueryParametersDTO $query): PaginationInterface
    {
        return $this->paginator
            ->query($posts)
            ->perPage($query->limit > 0 ? $query->limit : 1)
            ->paginate();
    }

    /**
     * @param PaginationInterface<mixed> $paginator
     *
     * @return array<int, string>
     */
    private function buildPreviews(PaginationInterface $paginator): array
    {
        $previews = [];
        foreach ($paginator->getItems() as $post) {
            if (!$post instanceof Post) {
                continue;
            }
            $previews[(int) $post->getId()] = $this->postContentSanitizer->preview((string) $post->getContent());
        }

        return $previews;
    }

    /**
     * Comment counts of the listed posts in one query instead of loading each post's comments (#1655).
     *
     * @param PaginationInterface<mixed> $paginator
     *
     * @return array<int, int>
     */
    private function buildCommentCounts(PaginationInterface $paginator): array
    {
        $postIds = [];
        foreach ($paginator->getItems() as $post) {
            $postId = $post instanceof Post ? $post->getId() : null;
            if (null !== $postId) {
                $postIds[] = $postId;
            }
        }

        return $this->postCommentRepository->countByPostIds($postIds);
    }

    /**
     * @return array{
     *   latest_posts: list<Post>,
     *   sidebar_categories: list<array{category: \App\Content\Domain\Entity\PostCategory, postCount: int}>,
     *   sidebar_tags: list<array{tag: \App\Content\Domain\Entity\PostTag, postCount: int}>
     * }
     */
    private function buildSidebarData(): array
    {
        return [
            'latest_posts' => $this->postRepository->findPublishedForIndex(5),
            'sidebar_categories' => $this->categoryRepository->findSidebarItems(),
            'sidebar_tags' => $this->tagRepository->findSidebarItems(),
        ];
    }
}
