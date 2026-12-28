<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Display\EncounterCourse;
use App\Encounter\Contract\Display\EncounterCourseProviderInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class InpatientStayCourse implements EncounterCourseProviderInterface
{
    public const string TEMPLATE = '@InpatientStayTest/course.html.twig';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function courseForEncounter(int $encounterId): ?EncounterCourse
    {
        if (!$this->authorizationChecker->isGranted(InpatientStayUiAccess::ROLE)) {
            return null;
        }

        return new EncounterCourse(self::TEMPLATE, ['encounterId' => $encounterId]);
    }
}
