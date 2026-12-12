<?php

declare(strict_types=1);

namespace App\Onboarding\Domain\Entity;

use App\Onboarding\Domain\Enum\WhatsNewItemKey;
use App\Onboarding\Infrastructure\Repository\UserWhatsNewItemClickRepository;
use App\User\Domain\Entity\User;
use Doctrine\ORM\Mapping as ORM;

/**
 * A user opened an item of the "What's new for you" card (#2476): stored once per user, release and item, with the
 * time of the first click. Read only by the onboarding overview for administrators; deleted with the account.
 */
#[ORM\Entity(repositoryClass: UserWhatsNewItemClickRepository::class)]
#[ORM\Table(name: 'user_whats_new_item_click')]
#[ORM\UniqueConstraint(name: 'uniq_user_whats_new_item_click', columns: ['user_id', 'release_key', 'item_key'])]
#[ORM\Index(name: 'idx_user_whats_new_item_click_release', columns: ['release_key'])]
class UserWhatsNewItemClick
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 20)]
    private string $releaseKey;

    #[ORM\Column(length: 50, enumType: WhatsNewItemKey::class)]
    private WhatsNewItemKey $itemKey;

    #[ORM\Column]
    private \DateTimeImmutable $clickedAt;

    public function __construct(User $user, string $releaseKey, WhatsNewItemKey $itemKey, \DateTimeImmutable $clickedAt)
    {
        $this->user = $user;
        $this->releaseKey = $releaseKey;
        $this->itemKey = $itemKey;
        $this->clickedAt = $clickedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getReleaseKey(): string
    {
        return $this->releaseKey;
    }

    public function getItemKey(): WhatsNewItemKey
    {
        return $this->itemKey;
    }

    public function getClickedAt(): \DateTimeImmutable
    {
        return $this->clickedAt;
    }
}
