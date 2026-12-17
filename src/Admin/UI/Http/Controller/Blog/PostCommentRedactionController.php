<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Blog;

use App\Content\Domain\Entity\PostComment;
use App\Content\Infrastructure\Redaction\PostCommentRedactor;
use App\Shared\Application\Redaction\RedactionReason;
use App\Shared\UI\Form\CommentRedactionType;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * "Redact" on a blog comment (ADR 052, section 6): on a justified request an administrator removes personal details
 * from the text. The removed text is kept neither in a new audit entry nor in the entry that created the comment.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute(path: '/blog-comments/redaction', name: 'blog_comment_redaction')]
final class PostCommentRedactionController extends AbstractController
{
    public const string ROUTE = 'app_admin_dashboard_blog_comment_redaction_redact';

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PostCommentRedactor $redactor,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
    ) {
    }

    #[AdminRoute(path: '/{id}', name: 'redact', options: ['methods' => ['GET', 'POST'], 'requirements' => ['id' => '\d+']])]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    public function __invoke(int $id, Request $request, #[CurrentUser] User $admin): Response
    {
        $comment = $this->entityManager->find(PostComment::class, $id);
        if (!$comment instanceof PostComment) {
            throw $this->createNotFoundException('Comment not found.');
        }

        $form = $this->createForm(CommentRedactionType::class, ['text' => (string) $comment->getContent(), 'reason' => null]);
        $form->handleRequest($request);
        $detailUrl = $this->adminUrlGenerator
            ->unsetAll()
            ->setController(PostCommentCrudController::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($id)
            ->generateUrl();

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{text: string, reason: RedactionReason} $data */
            $data = $form->getData();
            $this->redactor->redact($comment, $data['text'], $data['reason'], $admin);
            $this->addFlash('success', new TranslatableMessage('flash.admin.blog_comment.redacted', domain: 'admin'));

            return $this->redirect($detailUrl);
        }

        return $this->render('@Admin/blog/comment_redaction.html.twig', [
            'comment' => $comment,
            'redactionForm' => $form,
            'detail_url' => $detailUrl,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
