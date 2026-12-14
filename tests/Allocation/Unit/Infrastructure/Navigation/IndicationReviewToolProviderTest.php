<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\Navigation;

use App\Allocation\Infrastructure\Navigation\IndicationReviewToolProvider;
use App\Allocation\Infrastructure\Security\Voter\IndicationRawReviewVoter;
use App\Shared\Application\Navigation\Tool\ToolCategory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class IndicationReviewToolProviderTest extends TestCase
{
    public function testUserWhoMayViewTheWorklistGetsTheTool(): void
    {
        $provider = new IndicationReviewToolProvider($this->checker(true));

        $tools = $provider->tools();

        self::assertCount(1, $tools);
        self::assertSame(IndicationReviewToolProvider::KEY, $tools[0]->key);
        self::assertSame('app_tools_indication_review', $tools[0]->route);
        self::assertSame(ToolCategory::Matching, $tools[0]->category);
        self::assertSame('allocation', $tools[0]->translationDomain);
    }

    public function testUserWhoMayNotViewTheWorklistGetsNoTool(): void
    {
        $provider = new IndicationReviewToolProvider($this->checker(false));

        $tools = $provider->tools();

        self::assertSame([], $tools);
    }

    private function checker(bool $granted): AuthorizationCheckerInterface
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnMap([
            [IndicationRawReviewVoter::VIEW, null, $granted],
        ]);

        return $checker;
    }
}
