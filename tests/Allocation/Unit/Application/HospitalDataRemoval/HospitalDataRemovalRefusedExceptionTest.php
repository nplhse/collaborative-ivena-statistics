<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\HospitalDataRemoval;

use App\Allocation\Application\HospitalDataRemoval\HospitalDataRemovalRefusedException;
use PHPUnit\Framework\TestCase;

/**
 * A refused removal (#1539) names its reason for logs and as a translatable message for the page.
 */
final class HospitalDataRemovalRefusedExceptionTest extends TestCase
{
    public function testARunningRemovalIsTheReason(): void
    {
        $refusal = HospitalDataRemovalRefusedException::alreadyRunning();

        self::assertSame(HospitalDataRemovalRefusedException::ALREADY_RUNNING, $refusal->reason);
        self::assertSame('The removal of the hospital data cannot start: already_running.', $refusal->getMessage());
        self::assertSame('hospital_data_removal.refused.already_running', $refusal->message()->getMessage());
        self::assertSame('allocation', $refusal->message()->getDomain());
    }

    public function testARemovedPluginIsTheReasonAndIsNamed(): void
    {
        $refusal = HospitalDataRemovalRefusedException::pluginRemoved(['Cois\\Plugin\\Away\\Migrations', 'Cois\\Plugin\\Gone\\Migrations']);

        self::assertSame(HospitalDataRemovalRefusedException::PLUGIN_REMOVED, $refusal->reason);
        self::assertSame('hospital_data_removal.refused.plugin_removed', $refusal->message()->getMessage());
        self::assertSame(['plugins' => 'Cois\\Plugin\\Away\\Migrations, Cois\\Plugin\\Gone\\Migrations'], $refusal->message()->getParameters());
    }
}
