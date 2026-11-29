<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Fixtures\Plugin\InpatientStay;

use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The test-only schema bundle `inpatient_stay` (ADR 037) is registered in the test environment like an installed
 * plugin bundle, so the tests of the schema API run against a second schema next to `ed_visit`.
 */
final class InpatientStayTestBundleTest extends KernelTestCase
{
    public function testTheBundleIsRegisteredLikeAnInstalledBundle(): void
    {
        self::bootKernel();

        $bundles = self::getContainer()->getParameter('kernel.bundles');

        self::assertIsArray($bundles);
        self::assertContains(InpatientStayTestBundle::class, $bundles);
    }
}
