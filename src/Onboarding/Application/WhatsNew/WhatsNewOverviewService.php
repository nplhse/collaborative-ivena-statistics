<?php

declare(strict_types=1);

namespace App\Onboarding\Application\WhatsNew;

use App\Onboarding\Domain\Entity\WhatsNewRelease;
use App\Onboarding\Infrastructure\Query\OnboardingOverviewQuery;
use App\Onboarding\Infrastructure\Repository\WhatsNewReleaseRepository;
use App\User\Domain\Entity\User;

/**
 * Adoption of the "What's new for you" card per release for the administrators (#2476), with the card's own rules
 * for who it is meant for and which item applies (WhatsNewService).
 */
final readonly class WhatsNewOverviewService
{
    /**
     * @param list<string> $releasesWithoutClickRecords
     *
     * @psalm-suppress PossiblyUnusedMethod Wired by the container.
     */
    public function __construct(
        private WhatsNewService $whatsNewService,
        private WhatsNewReleaseRepository $releases,
        private OnboardingOverviewQuery $query,
        private array $releasesWithoutClickRecords = WhatsNewService::RELEASES_WITHOUT_CLICK_RECORDS,
    ) {
    }

    /**
     * Releases installed on this installation, newest first.
     *
     * @return list<WhatsNewRelease>
     */
    public function installedReleases(): array
    {
        $installed = [];
        foreach (array_keys(WhatsNewService::RELEASES) as $releaseKey) {
            $release = $this->releases->findOneByKey($releaseKey);
            if ($release instanceof WhatsNewRelease) {
                $installed[] = $release;
            }
        }

        return $installed;
    }

    public function forRelease(WhatsNewRelease $release): WhatsNewReleaseOverview
    {
        $releaseKey = $release->getReleaseKey();
        $itemKeys = WhatsNewService::RELEASES[$releaseKey] ?? [];
        $clicksRecorded = !\in_array($releaseKey, $this->releasesWithoutClickRecords, true);
        $openedByItem = $clicksRecorded ? $this->query->openedUserIdsByItem($releaseKey) : [];
        $dismissed = array_flip($this->query->dismissedUserIds($releaseKey));

        $reached = [];
        $applies = [];
        $done = [];
        foreach ($this->query->accounts() as $user) {
            $userId = $user->getId();
            if (null === $userId || !$this->whatsNewService->isReached($user, $release)) {
                continue;
            }

            $appliesToUser = false;
            foreach ($itemKeys as $itemKey) {
                if (!$this->whatsNewService->appliesTo($user, $itemKey)) {
                    continue;
                }

                $appliesToUser = true;
                $applies[$itemKey->value] = ($applies[$itemKey->value] ?? 0) + 1;
                $isDone = $this->whatsNewService->isDone($user, $itemKey);
                if (null !== $isDone) {
                    $done[$itemKey->value] = ($done[$itemKey->value] ?? 0) + ($isDone ? 1 : 0);
                }
            }

            if ($appliesToUser) {
                $reached[$userId] = true;
            }
        }

        $items = [];
        $openedAny = [];
        foreach ($itemKeys as $itemKey) {
            $openedUsers = array_values(array_filter(
                $openedByItem[$itemKey->value] ?? [],
                static fn (int $userId): bool => isset($reached[$userId]),
            ));
            foreach ($openedUsers as $userId) {
                $openedAny[$userId] = true;
            }

            $items[] = new WhatsNewItemOverview(
                key: $itemKey,
                applies: $applies[$itemKey->value] ?? 0,
                opened: $clicksRecorded ? \count($openedUsers) : null,
                done: $done[$itemKey->value] ?? null,
            );
        }

        return new WhatsNewReleaseOverview(
            releaseKey: $releaseKey,
            installedAt: $release->getInstalledAt(),
            reached: \count($reached),
            openedAny: $clicksRecorded ? \count($openedAny) : null,
            dismissed: \count(array_intersect_key($dismissed, $reached)),
            items: $items,
        );
    }

    /**
     * Every installed release for one account, newest first; empty for a removed or unknown account.
     *
     * @return list<WhatsNewUserRelease>
     */
    public function forUser(int $userId): array
    {
        $user = $this->query->account($userId);
        if (!$user instanceof User) {
            return [];
        }

        $opened = $this->query->openedItemsOf($userId);
        $dismissed = $this->query->dismissalsOf($userId);
        $releases = [];
        foreach ($this->installedReleases() as $release) {
            $releaseKey = $release->getReleaseKey();
            $items = [];
            foreach (WhatsNewService::RELEASES[$releaseKey] ?? [] as $itemKey) {
                $items[] = new WhatsNewUserItem(
                    key: $itemKey,
                    applies: $this->whatsNewService->appliesTo($user, $itemKey),
                    openedAt: $opened[$releaseKey][$itemKey->value] ?? null,
                    done: $this->whatsNewService->isDone($user, $itemKey),
                );
            }

            $releases[] = new WhatsNewUserRelease(
                releaseKey: $releaseKey,
                installedAt: $release->getInstalledAt(),
                reached: $this->whatsNewService->isReached($user, $release)
                    && [] !== array_filter($items, static fn (WhatsNewUserItem $item): bool => $item->applies),
                dismissedAt: $dismissed[$releaseKey] ?? null,
                clicksRecorded: !\in_array($releaseKey, $this->releasesWithoutClickRecords, true),
                items: $items,
            );
        }

        return $releases;
    }
}
