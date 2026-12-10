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
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Your data" in the settings (#1576, GDPR Art. 15): what the platform stores about the signed-in account, by category,
 * with its purpose and what the account removal does with it (ADR 052), and the same as a JSON download. Secrets are
 * never shown or exported.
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
        $response = new JsonResponse([
            'generated_at' => $now->format(\DATE_ATOM),
            'categories' => array_map(static fn (PersonalDataCategory $category): array => [
                'category' => $category->key,
                'on_account_removal' => $category->treatment->value,
                'values' => array_map(self::exportValue(...), $category->values),
                'records' => $category->records,
            ], $this->overview->forAccount((int) $user->getId())),
        ]);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            'personal-data-'.$now->format('Y-m-d').'.json',
        ));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private static function exportValue(mixed $value): mixed
    {
        return $value instanceof \DateTimeImmutable ? $value->format(\DATE_ATOM) : $value;
    }
}
