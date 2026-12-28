<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Display\PendingRecordDetails;
use App\Encounter\Contract\Display\PendingRecordDetailsProviderInterface;
use App\Encounter\Contract\Display\PendingRecordField;
use App\Tests\Fixtures\Plugin\InpatientStay\Entity\InpatientStay;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A pending stay on the conflict detail page (#1402): admission as the time to compare, diagnosis and discharge
 * below. The stay has no age or gender.
 */
final readonly class InpatientStayPendingDetails implements PendingRecordDetailsProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function supports(string $schema): bool
    {
        return InpatientStayDimension::SCHEMA === $schema;
    }

    #[\Override]
    public function detailsFor(string $schema, string $recordId): ?PendingRecordDetails
    {
        $stay = $this->entityManager->find(InpatientStay::class, (int) $recordId);
        if (!$stay instanceof InpatientStay) {
            return null;
        }

        return new PendingRecordDetails(
            at: $stay->getAdmittedAt(),
            fields: [
                new PendingRecordField('inpatient_stay_test.field.discharge_diagnosis', 'inpatient_stay_test', $stay->getDischargeDiagnosis()),
                new PendingRecordField('inpatient_stay_test.field.discharged_at', 'inpatient_stay_test', $stay->getDischargedAt()?->format('d.m.Y H:i')),
            ],
        );
    }
}
