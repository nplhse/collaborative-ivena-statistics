<?php

declare(strict_types=1);

namespace App\Content\Application\Contract;

use App\Content\Domain\Entity\HelpFeedback;
use App\Content\Domain\Entity\Page;
use App\User\Domain\Entity\User;

/**
 * Finds a user's stored answer to a help article, so the answer can be shown or changed (#596, ADR 009).
 */
interface HelpFeedbackLookupInterface
{
    public function findByUserAndPage(User $user, Page $page): ?HelpFeedback;
}
