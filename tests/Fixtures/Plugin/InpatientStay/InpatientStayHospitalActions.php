<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Allocation\Application\Hospital\MyHospitals\Action\MyHospitalAction;
use App\Allocation\Application\Hospital\MyHospitals\Action\MyHospitalActionProviderInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class InpatientStayHospitalActions implements MyHospitalActionProviderInterface
{
    public const string KEY = 'inpatient_stay_test';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function actionsFor(array $hospitalIds): array
    {
        if (!$this->authorizationChecker->isGranted(InpatientStayUiAccess::ROLE)) {
            return [];
        }

        $actions = [];
        foreach ($hospitalIds as $hospitalId) {
            $actions[$hospitalId] = [new MyHospitalAction(
                key: self::KEY,
                labelKey: 'inpatient_stay_test.my_hospitals.action',
                translationDomain: 'inpatient_stay_test',
                icon: 'tabler:bed',
                route: 'app_explore_inpatient_stays_hospital',
                routeParameters: ['hospitalId' => $hospitalId],
            )];
        }

        return $actions;
    }
}
