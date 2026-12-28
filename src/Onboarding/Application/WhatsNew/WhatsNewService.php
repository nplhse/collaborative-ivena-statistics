<?php

declare(strict_types=1);

namespace App\Onboarding\Application\WhatsNew;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Onboarding\Application\Dto\WhatsNewCardView;
use App\Onboarding\Application\Dto\WhatsNewItemView;
use App\Onboarding\Application\OnboardingStepCatalog;
use App\Onboarding\Domain\Entity\UserWhatsNewDismissal;
use App\Onboarding\Domain\Entity\WhatsNewRelease;
use App\Onboarding\Domain\Enum\WhatsNewItemKey;
use App\Onboarding\Infrastructure\Repository\UserWhatsNewDismissalRepository;
use App\Onboarding\Infrastructure\Repository\UserWhatsNewItemClickRepository;
use App\Onboarding\Infrastructure\Repository\WhatsNewReleaseRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\Security\TwoFactor\TwoFactorAvailability;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The "What's new for you" card (#1485): what a release brings for accounts that existed before it was installed.
 * Only the newest release with a row in `whats_new_release` (inserted by the release's migration) is shown, when the
 * account is older than that row, the user has not hidden it and an item applies (#2488).
 */
final readonly class WhatsNewService
{
    /**
     * Releases with their items, newest first. Add a release here together with the migration that inserts its row.
     *
     * @var array<string, list<WhatsNewItemKey>>
     */
    public const array RELEASES = [
        'v0.5' => [
            WhatsNewItemKey::AllocationList,
            WhatsNewItemKey::OverviewClosures,
            WhatsNewItemKey::ExplorerMonths,
            WhatsNewItemKey::SubmissionRhythm,
        ],
        'v0.4' => [
            WhatsNewItemKey::SubmissionRhythm,
            WhatsNewItemKey::PersonalData,
        ],
        'v0.3' => [
            WhatsNewItemKey::DisplayName,
            WhatsNewItemKey::MyHospitals,
            WhatsNewItemKey::AllocationExport,
            WhatsNewItemKey::HelpGlossary,
            WhatsNewItemKey::TwoFactor,
            WhatsNewItemKey::SettingsOverview,
        ],
    ];

    /**
     * Releases whose card was shown before opened items were recorded (#2476); the onboarding overview shows "not
     * recorded" for their clicks instead of incomplete numbers.
     *
     * @var list<string>
     */
    public const array RELEASES_WITHOUT_CLICK_RECORDS = ['v0.3'];

    public function __construct(
        private WhatsNewReleaseRepository $releases,
        private UserWhatsNewDismissalRepository $dismissals,
        private OnboardingStepCatalog $stepCatalog,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private RoleHierarchyInterface $roleHierarchy,
        private TwoFactorAvailability $twoFactorAvailability,
        private UserWhatsNewItemClickRepository $clicks,
    ) {
    }

    /**
     * The card of the newest installed release only (#2488): once a newer release is installed, older ones are never
     * shown again, also when the user hides the newer one. It stays until the user hides it; there is no time limit,
     * so users who sign in rarely still see it.
     */
    public function buildCardForUser(User $user): ?WhatsNewCardView
    {
        $release = $this->newestInstalledRelease();
        if (!$release instanceof WhatsNewRelease
            || !$this->isReached($user, $release)
            || $this->dismissals->hasDismissed($user, $release->getReleaseKey())) {
            return null;
        }

        $items = [];
        foreach (self::RELEASES[$release->getReleaseKey()] ?? [] as $itemKey) {
            $item = $this->buildItem($user, $itemKey);
            if ($item instanceof WhatsNewItemView) {
                $items[] = $item;
            }
        }

        return [] === $items ? null : new WhatsNewCardView($release->getReleaseKey(), $items);
    }

    public function dismiss(User $user, string $releaseKey): void
    {
        if (!\array_key_exists($releaseKey, self::RELEASES) || !$this->releases->findOneByKey($releaseKey) instanceof WhatsNewRelease) {
            throw new NotFoundHttpException('Unknown release.');
        }

        if ($this->dismissals->hasDismissed($user, $releaseKey)) {
            return;
        }

        $this->dismissals->save(new UserWhatsNewDismissal($user, $releaseKey, $this->clock->now()));
    }

    /**
     * Records that the user opened an item of a release's card (once per user, release and item) and returns the
     * item's own action URL, so the redirect never leaves the application (#2476).
     */
    public function open(User $user, string $releaseKey, string $itemKey): string
    {
        $key = WhatsNewItemKey::tryFrom($itemKey);
        $release = $this->releases->findOneByKey($releaseKey);
        if (!$key instanceof WhatsNewItemKey
            || !\in_array($key, self::RELEASES[$releaseKey] ?? [], true)
            || !$release instanceof WhatsNewRelease
            || !$this->isReached($user, $release)) {
            throw new NotFoundHttpException('Unknown item.');
        }

        $item = $this->buildItem($user, $key);
        if (!$item instanceof WhatsNewItemView) {
            throw new NotFoundHttpException('The item does not apply to this user.');
        }

        $this->clicks->recordOnce($user, $releaseKey, $key, $this->clock->now());

        return $item->actionUrl;
    }

    /**
     * The card of the release is meant for the account: it existed before the release was installed. Hiding the card
     * does not change this.
     */
    public function isReached(User $user, WhatsNewRelease $release): bool
    {
        return $user->getCreatedAt() < $release->getInstalledAt();
    }

    /**
     * Whether the item concerns the user, also once they have done what it asks for.
     */
    public function appliesTo(User $user, WhatsNewItemKey $itemKey): bool
    {
        return match ($itemKey) {
            WhatsNewItemKey::DisplayName, WhatsNewItemKey::SettingsOverview => true,
            WhatsNewItemKey::MyHospitals => $this->stepCatalog->hasClinicAccess($user),
            // The export moved from the header into Tools (#1633); only for users who may export.
            WhatsNewItemKey::AllocationExport => $this->stepCatalog->hasExportPermission($user),
            // Glossary and data catalog in the help section (#1529) need the participant role.
            WhatsNewItemKey::HelpGlossary => $this->isParticipant($user),
            // Two-factor sign-in (#1357), only where it can be set up.
            WhatsNewItemKey::TwoFactor => $this->twoFactorAvailability->isAvailable(),
            // The submission rhythm (#2101) is chosen per hospital by its owner.
            WhatsNewItemKey::SubmissionRhythm => [] !== $this->stepCatalog->ownedEditableHospitals($user),
            // The personal data overview (#1576) concerns every account.
            WhatsNewItemKey::PersonalData => true,
            // Rows of the allocation list open the allocation (#3228); the list needs the participant role.
            WhatsNewItemKey::AllocationList => $this->isParticipant($user),
            // Forced allocations and closures of the own hospital in the overview (#3199).
            WhatsNewItemKey::OverviewClosures => $this->stepCatalog->hasStatisticsPermission($user),
            // Chronological time units in the Analysis Explorer (#2997), which is open to every account.
            WhatsNewItemKey::ExplorerMonths => true,
        };
    }

    /**
     * Whether the account shows that the user did what the item asks for; null where only a click could tell.
     */
    public function isDone(User $user, WhatsNewItemKey $itemKey): ?bool
    {
        return match ($itemKey) {
            WhatsNewItemKey::DisplayName => null !== $user->getDisplayName(),
            WhatsNewItemKey::TwoFactor => $user->isTotpAuthenticationEnabled(),
            WhatsNewItemKey::SubmissionRhythm => [] === $this->hospitalsWithoutRhythm($user),
            WhatsNewItemKey::MyHospitals, WhatsNewItemKey::AllocationExport, WhatsNewItemKey::HelpGlossary, WhatsNewItemKey::SettingsOverview, WhatsNewItemKey::PersonalData, WhatsNewItemKey::AllocationList, WhatsNewItemKey::OverviewClosures, WhatsNewItemKey::ExplorerMonths => null,
        };
    }

    private function newestInstalledRelease(): ?WhatsNewRelease
    {
        foreach (array_keys(self::RELEASES) as $releaseKey) {
            $release = $this->releases->findOneByKey($releaseKey);
            if ($release instanceof WhatsNewRelease) {
                return $release;
            }
        }

        return null;
    }

    private function buildItem(User $user, WhatsNewItemKey $itemKey): ?WhatsNewItemView
    {
        if (!$this->appliesTo($user, $itemKey)) {
            return null;
        }

        return match ($itemKey) {
            WhatsNewItemKey::DisplayName => $this->displayNameItem($user),
            WhatsNewItemKey::MyHospitals => $this->item($itemKey, 'my_hospitals', 'app_hospitals_index'),
            WhatsNewItemKey::AllocationExport => $this->item($itemKey, 'allocation_export', 'app_tools_allocation_export'),
            WhatsNewItemKey::HelpGlossary => $this->item($itemKey, 'help_glossary', 'app_help_glossary_index'),
            // Leaves the card once two-factor sign-in is in use.
            WhatsNewItemKey::TwoFactor => true === $this->isDone($user, $itemKey)
                ? null
                : $this->item($itemKey, 'two_factor', 'app_settings_two_factor'),
            WhatsNewItemKey::SettingsOverview => $this->item($itemKey, 'settings_overview', 'app_settings_index'),
            // Leaves the card once every owned hospital has a rhythm.
            WhatsNewItemKey::SubmissionRhythm => $this->submissionRhythmItem($user),
            WhatsNewItemKey::PersonalData => $this->item($itemKey, 'personal_data', 'app_settings_personal_data'),
            WhatsNewItemKey::AllocationList => $this->item($itemKey, 'allocation_list', 'app_explore_allocation_list'),
            WhatsNewItemKey::OverviewClosures => $this->item($itemKey, 'overview_closures', 'app_stats_dashboard'),
            WhatsNewItemKey::ExplorerMonths => $this->item($itemKey, 'explorer_months', 'app_stats_analysis_explorer'),
        };
    }

    /**
     * Owned hospitals without a chosen submission rhythm.
     *
     * @return list<Hospital>
     */
    private function hospitalsWithoutRhythm(User $user): array
    {
        return array_values(array_filter(
            $this->stepCatalog->ownedEditableHospitals($user),
            static fn (Hospital $hospital): bool => !$hospital->getSubmissionRhythm() instanceof SubmissionRhythm,
        ));
    }

    /**
     * Leads to the participation page of the hospital, or to My Hospitals for owners of several hospitals.
     */
    private function submissionRhythmItem(User $user): ?WhatsNewItemView
    {
        if ([] === $this->hospitalsWithoutRhythm($user)) {
            return null;
        }

        $owned = $this->stepCatalog->ownedEditableHospitals($user);
        if (1 === \count($owned)) {
            return $this->item(WhatsNewItemKey::SubmissionRhythm, 'submission_rhythm', 'app_hospitals_edit_participation', routeParameters: ['id' => $owned[0]->getId()]);
        }

        return $this->item(WhatsNewItemKey::SubmissionRhythm, 'submission_rhythm', 'app_hospitals_index');
    }

    private function isParticipant(User $user): bool
    {
        return \in_array(UserRole::PARTICIPANT, $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    private function displayNameItem(User $user): WhatsNewItemView
    {
        $displayName = $user->getDisplayName();
        if (null === $displayName) {
            return $this->item(WhatsNewItemKey::DisplayName, 'display_name.missing', 'app_settings_account');
        }

        // Set by the user, an administrator or the migration: say which name others now see.
        return $this->item(WhatsNewItemKey::DisplayName, 'display_name.set', 'app_settings_account', ['name' => $displayName]);
    }

    /**
     * @param array<string, string>   $parameters
     * @param array<string, int|null> $routeParameters
     */
    private function item(WhatsNewItemKey $key, string $textKey, string $route, array $parameters = [], array $routeParameters = []): WhatsNewItemView
    {
        return new WhatsNewItemView(
            key: $key,
            title: new TranslatableMessage(sprintf('whats_new.items.%s.title', $textKey), $parameters, 'onboarding'),
            description: new TranslatableMessage(sprintf('whats_new.items.%s.description', $textKey), $parameters, 'onboarding'),
            actionUrl: $this->urlGenerator->generate($route, $routeParameters),
            actionLabel: new TranslatableMessage(sprintf('whats_new.items.%s.action', $textKey), $parameters, 'onboarding'),
        );
    }
}
