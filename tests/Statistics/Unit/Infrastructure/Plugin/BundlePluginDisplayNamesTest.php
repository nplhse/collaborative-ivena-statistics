<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Infrastructure\Plugin;

use App\Statistics\Infrastructure\Plugin\BundlePluginDisplayNames;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayTestBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Translation\TranslatableMessage;

final class BundlePluginDisplayNamesTest extends TestCase
{
    public function testThePluginIsNamedByItsBundle(): void
    {
        $names = new BundlePluginDisplayNames(['FrameworkBundle' => FrameworkBundle::class, 'InpatientStayTestBundle' => InpatientStayTestBundle::class]);

        self::assertEquals(new TranslatableMessage('inpatient_stay_test.plugin.name', domain: 'inpatient_stay_test'), $names->displayName('inpatient_stay'));
        self::assertNull($names->displayName('removed'));
    }
}
