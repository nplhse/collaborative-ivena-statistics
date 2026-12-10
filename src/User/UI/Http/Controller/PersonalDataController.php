<?php

declare(strict_types=1);

namespace App\User\UI\Http\Controller;

use App\User\Application\PersonalData\PersonalDataCategory;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Query\PersonalDataOverviewQuery;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Your data" in the settings (#1576, GDPR Art. 15): what the platform stores about the signed-in account, by category,
 * with its purpose and what the account removal does with it (ADR 052), and the same as a JSON download, which also
 * holds a copy of the texts the person wrote. Secrets are never shown or exported.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PersonalDataController extends AbstractController
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private readonly PersonalDataOverviewQuery $overview,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/settings/personal-data', name: 'app_settings_personal_data', methods: ['GET'])]
    public function show(#[CurrentUser] User $user): Response
    {
        return $this->render('@User/settings/personal_data.html.twig', [
            'categories' => $this->overview->forAccount((int) $user->getId()),
        ]);
    }

    #[Route('/settings/personal-data/download', name: 'app_settings_personal_data_download', methods: ['GET'])]
    public function download(#[CurrentUser] User $user): JsonResponse
    {
        $now = $this->clock->now();
        $userId = (int) $user->getId();
        $texts = $this->overview->ownTexts($userId);
        $response = new JsonResponse([
            'generated_at' => $now->format(\DATE_ATOM),
            'categories' => array_map(static fn (PersonalDataCategory $category): array => [
                'category' => $category->key,
                'on_account_removal' => $category->treatment->value,
                'values' => array_map(self::exportValue(...), $category->values),
                'records' => (object) $category->records,
            ], $this->overview->forAccount($userId)),
            // A copy of the texts the person wrote (GDPR Art. 15); the page shows only their number.
            'own_texts' => [
                'blog_comments' => array_map(fn (array $comment): array => [
                    'written_at' => self::exportDate($comment['written_at']),
                    'text' => $comment['text'],
                    'redacted_by_administrator' => $comment['redacted'],
                    'post' => $comment['post_title'],
                    'url' => null !== $comment['post_slug'] ? $this->generateUrl('app_blog_show', ['slug' => $comment['post_slug']], UrlGeneratorInterface::ABSOLUTE_URL) : null,
                ], $texts['blog_comments']),
                'data_request_comments' => array_map(fn (array $comment): array => [
                    'written_at' => self::exportDate($comment['written_at']),
                    'text' => $comment['text'],
                    'redacted_by_administrator' => $comment['redacted'],
                    'url' => $this->generateUrl('app_data_requests_show', ['publicId' => $comment['request']], UrlGeneratorInterface::ABSOLUTE_URL),
                ], $texts['data_request_comments']),
                'feedback' => array_map(static fn (array $feedback): array => [
                    'written_at' => self::exportDate($feedback['written_at']),
                    'text' => $feedback['text'],
                ], $texts['feedback']),
                'hospital_assignment_requests' => array_map(static fn (array $request): array => [
                    'written_at' => self::exportDate($request['written_at']),
                    'hospital' => $request['hospital'],
                    'status' => $request['status'],
                    'reason' => $request['reason'],
                    'explanation' => $request['explanation'],
                    'comment' => $request['comment'],
                ], $texts['assignment_requests']),
            ],
        ]);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            'personal-data-'.$now->format('Y-m-d').'.json',
        ));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private static function exportDate(string $storedAt): string
    {
        return new \DateTimeImmutable($storedAt)->format(\DATE_ATOM);
    }

    private static function exportValue(mixed $value): mixed
    {
        return $value instanceof \DateTimeImmutable ? $value->format(\DATE_ATOM) : $value;
    }
}
