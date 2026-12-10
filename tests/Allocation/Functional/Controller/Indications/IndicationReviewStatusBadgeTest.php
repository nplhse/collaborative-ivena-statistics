<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Indications;

use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The review status of a raw indication has one colour on every page (#1402): "needs review" yellow, "matched"
 * green, every other status grey; on the review page, in the worklist and in the Explore list.
 */
#[ResetDatabase]
final class IndicationReviewStatusBadgeTest extends WebTestCase
{
    use Factories;

    /**
     * @return iterable<string, array{IndicationRawReviewStatus, string}>
     */
    public static function statuses(): iterable
    {
        yield 'needs review' => [IndicationRawReviewStatus::NeedsReview, 'bg-yellow-lt'];
        yield 'matched' => [IndicationRawReviewStatus::Matched, 'bg-green-lt'];
        yield 'unreviewed' => [IndicationRawReviewStatus::Unreviewed, 'bg-secondary-lt'];
        yield 'not matchable' => [IndicationRawReviewStatus::NotMatchable, 'bg-secondary-lt'];
        yield 'ignored' => [IndicationRawReviewStatus::Ignored, 'bg-secondary-lt'];
    }

    #[DataProvider('statuses')]
    public function testTheReviewPageShowsTheStatusInItsColour(IndicationRawReviewStatus $status, string $class): void
    {
        $client = $this->reviewer();
        $raw = $this->raw($status);

        $crawler = $client->request(Request::METHOD_GET, sprintf('/tools/indication-review/%s', $raw->getPublicIdString()));

        self::assertResponseIsSuccessful();
        self::assertSame('badge '.$class, $crawler->filter('.page-header [data-status="'.$status->value.'"]')->attr('class'));
    }

    public function testTheWorklistAndTheExploreListUseTheSameColours(): void
    {
        $client = $this->reviewer();
        $this->raw(IndicationRawReviewStatus::NeedsReview);

        $crawler = $client->request(Request::METHOD_GET, '/tools/indication-review?segment=needs_review');
        self::assertResponseIsSuccessful();
        self::assertSame('badge bg-yellow-lt', $crawler->filter('table [data-status="needs_review"]')->attr('class'));

        $crawler = $client->request(Request::METHOD_GET, '/explore/indication?type=raw');
        self::assertResponseIsSuccessful();
        self::assertSame('badge bg-yellow-lt', $crawler->filter('table [data-status="needs_review"]')->attr('class'));
    }

    private function reviewer(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS]]));

        return $client;
    }

    private function raw(IndicationRawReviewStatus $status): IndicationRaw
    {
        return IndicationRawFactory::createOne([
            'code' => 111,
            'name' => 'Test Raw',
            'target' => IndicationNormalizedFactory::createOne(['code' => 111, 'name' => 'Test Norm']),
            'firstMatchedAt' => new \DateTimeImmutable('2026-06-01 08:00:00'),
            'reviewStatus' => $status,
        ]);
    }
}
