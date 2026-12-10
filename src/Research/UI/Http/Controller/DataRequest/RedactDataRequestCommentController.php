<?php

declare(strict_types=1);

namespace App\Research\UI\Http\Controller\DataRequest;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestComment;
use App\Research\Domain\Exception\DataRequestException;
use App\Research\Infrastructure\Redaction\DataRequestCommentRedactor;
use App\Research\Infrastructure\Repository\DataRequestRepository;
use App\Shared\Application\Redaction\RedactionReason;
use App\Shared\UI\Form\CommentRedactionType;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Redact" on a comment of a data extract request (ADR 052, section 6): on a justified request an administrator removes
 * personal details from the body. The removed text is kept neither in a new audit entry nor in the entry that created
 * the comment. Administrators read every comment of a request, so the page is open to them only.
 */
#[IsGranted('ROLE_ADMIN')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class RedactDataRequestCommentController extends AbstractController
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private readonly DataRequestRepository $requests,
        private readonly EntityManagerInterface $entityManager,
        private readonly DataRequestCommentRedactor $redactor,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        '/requests/data/{publicId}/comments/{id}/redact',
        name: 'app_data_requests_comment_redact',
        requirements: ['publicId' => Requirement::UUID, 'id' => Requirement::DIGITS],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $publicId, int $id, #[CurrentUser] User $admin): Response
    {
        $dataRequest = $this->requests->findOneByPublicId($publicId);
        $comment = $this->entityManager->find(DataRequestComment::class, $id);
        if (!$dataRequest instanceof DataRequest || !$comment instanceof DataRequestComment || $comment->getRequest() !== $dataRequest) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(CommentRedactionType::class, ['text' => $comment->getBody(), 'reason' => null], [
            'max_length' => DataRequestComment::MAX_LENGTH,
        ]);
        $form->handleRequest($request);
        $showUrl = $this->generateUrl('app_data_requests_show', ['publicId' => $publicId]).'#comment-'.$id;

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{text: string, reason: RedactionReason} $data */
            $data = $form->getData();
            try {
                $this->redactor->redact($comment, $data['text'], $data['reason'], $admin);
                $this->addFlash('success', new TranslatableMessage('data_request.flash.comment_redacted', domain: 'research'));

                return $this->redirect($showUrl);
            } catch (DataRequestException) {
                $form->get('text')->addError(new FormError($this->translator->trans('redaction.error.text', domain: 'shared')));
            }
        }

        return $this->render('@Research/data_request/comment_redaction.html.twig', [
            'dataRequest' => $dataRequest,
            'comment' => $comment,
            'redactionForm' => $form,
            'showUrl' => $showUrl,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
