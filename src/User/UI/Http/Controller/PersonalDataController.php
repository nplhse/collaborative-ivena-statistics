<?php

declare(strict_types=1);

namespace App\User\UI\Http\Controller;

use App\Shared\Application\Plugin\PluginNamesInterface;
use App\Shared\Application\Plugin\PluginRoleLabelsInterface;
use App\Shared\Infrastructure\Monitoring\Metrics\ExportMetrics;
use App\User\Application\PersonalData\PersonalDataCategory;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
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
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * "Your data" in the settings (#1576, GDPR Art. 15): what the platform stores about the signed-in account, by category,
 * with its purpose and what the account removal does with it (ADR 052), as a JSON download, and a second download with
 * a copy of the texts the person wrote. Secrets are never shown or exported. The page is open to a session restored from
 * the remember-me cookie, the two downloads need a recent sign-in (#2508, #2455), like the account removal.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PersonalDataController extends AbstractController
{
    public function __construct(
        private readonly PersonalDataOverviewQuery $overview,
        private readonly ClockInterface $clock,
        private readonly PluginRoleLabelsInterface $pluginRoles,
        private readonly PluginNamesInterface $pluginNames,
        private readonly ?ExportMetrics $exportMetrics = null,
    ) {
    }

    #[Route('/settings/personal-data', name: 'app_settings_personal_data', methods: ['GET'])]
    public function show(#[CurrentUser] User $user): Response
    {
        $categories = $this->overview->forAccount((int) $user->getId());
        $pluginNames = [];
        foreach ($categories as $category) {
            foreach (array_keys($category->pluginRecords) as $plugin) {
                $pluginNames[$plugin] = $this->pluginNames->name($plugin);
            }
        }

        return $this->render('@User/settings/personal_data.html.twig', [
            'categories' => $categories,
            'pluginNames' => $pluginNames,
            'roleLabels' => $this->roleLabels(),
        ]);
    }

    #[Route('/settings/personal-data/download', name: 'app_settings_personal_data_download', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    public function download(#[CurrentUser] User $user): JsonResponse
    {
        $now = $this->clock->now();
        $userId = (int) $user->getId();
        $response = new JsonResponse([
            'generated_at' => $now->format(\DATE_ATOM),
            'categories' => array_map(static fn (PersonalDataCategory $category): array => [
                'category' => $category->key,
                'on_account_removal' => $category->treatment->value,
                'values' => array_map(self::exportValue(...), $category->values),
                'records' => (object) $category->records,
                'plugin_records' => (object) $category->pluginRecords,
            ], $this->overview->forAccount($userId)),
        ]);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $this->exportMetrics?->count(ExportMetrics::PERSONAL_DATA, ExportMetrics::DELIVERED);

        return $this->attachment($response, 'personal-data-'.$now->format('Y-m-d').'.json');
    }

    /**
     * A copy of the texts the person wrote (GDPR Art. 15), as its own file: there can be many, and the overview stays
     * small. The page shows only their number.
     */
    #[Route('/settings/personal-data/texts', name: 'app_settings_personal_data_texts', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    public function texts(#[CurrentUser] User $user): JsonResponse
    {
        $now = $this->clock->now();
        $texts = $this->overview->ownTexts((int) $user->getId());
        $response = new JsonResponse([
            'generated_at' => $now->format(\DATE_ATOM),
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
        ]);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        return $this->attachment($response, 'personal-data-texts-'.$now->format('Y-m-d').'.json');
    }

    /**
     * @return array<string, TranslatableInterface> label by role; the page shows a role without one, of a removed
     *                                              plugin, by its name
     */
    private function roleLabels(): array
    {
        $labels = [];
        foreach (UserRole::ALL as $role) {
            $labels[$role] = new TranslatableMessage('label.user.badge.'.strtolower(substr($role, 5)), domain: 'user');
        }

        return $labels + $this->pluginRoles->labels();
    }

    private function attachment(JsonResponse $response, string $filename): JsonResponse
    {
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename));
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
