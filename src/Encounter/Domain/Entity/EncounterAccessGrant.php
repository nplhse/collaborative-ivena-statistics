<?php

declare(strict_types=1);

namespace App\Encounter\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use App\User\Domain\Entity\User;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Clock\Clock;

/**
 * Explicit case-level access of one user to the encounter data of one hospital (ADR 028).
 *
 * Independent of hospital ownership and hospital access grants. Administrators need no stored grant;
 * EncounterVoter treats them as holding every action. A grant always holds at least one action; REVIEW
 * implies VIEW_CASES (also enforced by a check constraint).
 *
 * A grant applies to all plugins of the hospital, also to plugins installed later (plugin key null), or to the one
 * plugin with its plugin key (ADR 059, #2900). A user has at most one grant per hospital and plugin key; the grant for
 * all plugins and one for a single plugin can exist side by side. A grant of a removed plugin stays and applies again
 * after a reinstallation.
 */
#[Audit\Audited]
#[ORM\Entity]
#[ORM\Table(name: 'encounter_access_grant')]
#[ORM\UniqueConstraint(name: 'uniq_encounter_access_grant_all_plugins', columns: ['hospital_id', 'user_id'], options: ['where' => '(plugin_key IS NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_encounter_access_grant_plugin', columns: ['hospital_id', 'user_id', 'plugin_key'], options: ['where' => '(plugin_key IS NOT NULL)'])]
#[ORM\Index(name: 'idx_encounter_access_grant_user', fields: ['user'])]
#[ORM\HasLifecycleCallbacks]
class EncounterAccessGrant
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Hospital $hospital;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** Null: all plugins of the hospital, also plugins installed later. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $pluginKey = null;

    #[ORM\Column(name: 'can_upload', options: ['default' => false])]
    private bool $upload = false;

    #[ORM\Column(name: 'can_review', options: ['default' => false])]
    private bool $review = false;

    #[ORM\Column(name: 'can_view_cases', options: ['default' => false])]
    private bool $viewCases = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $updatedBy = null;

    /**
     * @param iterable<EncounterGrantAction> $actions
     * @param string|null                    $pluginKey the plugin the grant is limited to; null for all plugins
     */
    public function __construct(Hospital $hospital, User $user, iterable $actions, ?User $createdBy = null, ?string $pluginKey = null)
    {
        $this->hospital = $hospital;
        $this->user = $user;
        $this->pluginKey = $pluginKey;
        $this->createdBy = $createdBy;
        $this->createdAt = Clock::get()->now();
        $this->applyActions($actions);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getHospital(): Hospital
    {
        return $this->hospital;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    /**
     * The plugin the grant is limited to; null when it applies to all plugins of the hospital.
     */
    public function getPluginKey(): ?string
    {
        return $this->pluginKey;
    }

    public function coversAllPlugins(): bool
    {
        return null === $this->pluginKey;
    }

    /**
     * Whether the grant applies to the plugin: a grant for all plugins applies to every plugin.
     */
    public function appliesTo(string $pluginKey): bool
    {
        return null === $this->pluginKey || $this->pluginKey === $pluginKey;
    }

    public function allows(EncounterGrantAction $action): bool
    {
        return match ($action) {
            EncounterGrantAction::Upload => $this->upload,
            EncounterGrantAction::Review => $this->review,
            EncounterGrantAction::ViewCases => $this->viewCases,
        };
    }

    /**
     * @return list<EncounterGrantAction>
     */
    public function getActions(): array
    {
        return array_values(array_filter(
            EncounterGrantAction::cases(),
            $this->allows(...),
        ));
    }

    /**
     * @param iterable<EncounterGrantAction> $actions
     */
    public function changeActions(iterable $actions, ?User $changedBy = null): void
    {
        $this->applyActions($actions);
        $this->updatedBy = $changedBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function getUpdatedBy(): ?User
    {
        return $this->updatedBy;
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = Clock::get()->now();
    }

    /**
     * @param iterable<EncounterGrantAction> $actions
     */
    private function applyActions(iterable $actions): void
    {
        $upload = false;
        $review = false;
        $viewCases = false;
        foreach ($actions as $action) {
            match ($action) {
                EncounterGrantAction::Upload => $upload = true,
                EncounterGrantAction::Review => $review = true,
                EncounterGrantAction::ViewCases => $viewCases = true,
            };
        }

        if (!$upload && !$review && !$viewCases) {
            throw new \InvalidArgumentException('An encounter access grant needs at least one action.');
        }

        $this->upload = $upload;
        $this->review = $review;
        // REVIEW implies VIEW_CASES (ADR 028).
        $this->viewCases = $viewCases || $review;
    }
}
