<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\Notification;

use App\Allocation\Infrastructure\Notification\HospitalAssignmentDecidedNotification;
use App\Allocation\Infrastructure\Notification\HospitalOwnershipTransferredNotification;
use PHPUnit\Framework\TestCase;

/**
 * The tone of the hospital assignment emails (#1991) follows the stored parameters.
 */
final class HospitalAssignmentEmailToneTest extends TestCase
{
    public function testAnApprovalIsASuccessAndEveryOtherDecisionADanger(): void
    {
        self::assertSame(
            ['success', 'danger', 'danger'],
            [
                HospitalAssignmentDecidedNotification::emailTone(['decision' => 'approved']),
                HospitalAssignmentDecidedNotification::emailTone(['decision' => 'rejected']),
                HospitalAssignmentDecidedNotification::emailTone([]),
            ],
        );
    }

    public function testATransferIsInformationWhileFullAccessIsKeptAndAWarningOtherwise(): void
    {
        self::assertSame(
            ['info', 'warning'],
            [
                HospitalOwnershipTransferredNotification::emailTone(['access' => 'keep_full_access']),
                HospitalOwnershipTransferredNotification::emailTone(['access' => 'none']),
            ],
        );
    }
}
