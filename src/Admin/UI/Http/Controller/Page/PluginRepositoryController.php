<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Page;

use App\Content\Application\Page\GitHubRepositoryException;
use App\Content\Infrastructure\Http\GitHubRepositoryClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Values of a GitHub repository for one entry of the plugins block. The keys are the fields of the entry; the editor fills
 * them in, and nothing is stored before the page is saved.
 */
#[IsGranted('ROLE_ADMIN')]
final readonly class PluginRepositoryController
{
    public function __construct(
        private GitHubRepositoryClient $client,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route('/admin/plugin-repository', name: 'admin_plugin_repository', methods: ['GET'])]
    public function __invoke(#[MapQueryParameter] string $address = ''): JsonResponse
    {
        try {
            $repository = $this->client->fetch(trim($address));
        } catch (GitHubRepositoryException $exception) {
            return new JsonResponse(
                ['error' => $this->translator->trans($exception->failure->translationKey(), [], 'content')],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return new JsonResponse([
            'title' => $repository->name,
            'text' => $repository->description ?? '',
            'package' => $repository->package ?? '',
            'topics' => implode(', ', $repository->topics),
            'license' => $repository->license ?? '',
            'release' => $repository->release ?? '',
            'releasedAt' => $repository->releasedAt?->format('Y-m-d') ?? '',
            'fetchedAt' => $repository->fetchedAt->format('Y-m-d'),
        ]);
    }
}
