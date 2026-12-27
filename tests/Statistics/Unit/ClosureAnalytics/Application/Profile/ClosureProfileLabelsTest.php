<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application\Profile;

use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfileLabels;
use App\Statistics\ClosureAnalytics\Application\Profile\ClosureProfilePackedMembersParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

final class ClosureProfileLabelsTest extends TestCase
{
    public function testMoreThanTwoDepartmentsAreShortenedAndDifferentReasonsLeftOut(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'stats.closure.profile.department_summary' => '{first}, {second} +{more}',
            'stats.closure.care_level.emergency' => 'Emergency',
        ], 'en', 'statistics+intl-icu');
        $labels = new ClosureProfileLabels(new ClosureProfilePackedMembersParser(), $translator);

        $label = $labels->summarizeMembers([
            ['Medicine', 'Cardiology', 'emergency', 'no_bed_capacity'],
            ['Medicine', 'Nephrology', 'emergency', 'staff_shortage'],
            ['Surgery', 'Trauma', 'emergency', 'no_bed_capacity'],
            ['Surgery', 'Vascular', 'emergency', 'no_bed_capacity'],
        ]);

        self::assertSame("Medicine, Surgery\nCardiology, Nephrology +2 · Emergency", $label);
    }
}
