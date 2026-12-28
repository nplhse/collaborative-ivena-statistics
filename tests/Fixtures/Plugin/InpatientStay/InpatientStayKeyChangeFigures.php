<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\KeyChange\KeyChangeFigures;
use App\Encounter\Contract\KeyChange\KeyChangeFiguresProviderInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class InpatientStayKeyChangeFigures implements KeyChangeFiguresProviderInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function figuresForHospital(int $hospitalId): KeyChangeFigures
    {
        if (!$this->authorizationChecker->isGranted(InpatientStayUiAccess::ROLE)) {
            return new KeyChangeFigures();
        }

        return new KeyChangeFigures(links: 2, decisions: 1);
    }
}
