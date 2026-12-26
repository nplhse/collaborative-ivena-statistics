<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Twig;

use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Statistics\Support\SavesPublicExplorerViewsTrait;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * What the statistics block (#1801) shows to whom. The rules for the numbers are tested in PublicAnalysisProviderTest.
 */
#[ResetDatabase]
final class StatisticBlockTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use InsertsProjectionRowsTrait;
    use SavesPublicExplorerViewsTrait;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-05-14 10:00:00');
    }

    public function testAGuestSeesTheChartWithItsDateAndTheTable(): void
    {
        $this->insertCases(hospitals: 3);

        $block = $this->render($this->savePublicView());

        self::assertSame('Our numbers', $block->filter('h2')->text());
        self::assertCount(1, $block->filter('[data-controller="generic-analysis-chart"]'));
        self::assertSame('As of May 14, 2026. Updated weekly.', $block->filter('[data-testid="public-analysis-computed-at"]')->text());
        self::assertStringContainsString('30', $block->filter('details table')->text());
        self::assertCount(0, $block->filter('[data-testid="public-analysis-explorer-link"]'));
        self::assertCount(0, $block->filter('[data-testid="public-analysis-whole-period"]'));
        self::assertCount(0, $block->filter('[data-testid="public-analysis-hidden-values"]'));
    }

    public function testAGuestReadsNextToTheChartThatValuesAreHidden(): void
    {
        $this->insertCases(hospitals: 3, urgency: 1);
        $this->insertCases(hospitals: 3, urgency: 2);
        // 3 cases are too few to show. A second value is hidden with them, so one bar is left.
        for ($hospitalId = 1; $hospitalId <= 3; ++$hospitalId) {
            $this->insertProjectionRow('2024-03-10 08:00:00', ['hospital_id' => $hospitalId, 'urgency_code' => 3]);
        }

        $block = $this->render($this->savePublicView());

        self::assertCount(1, $block->filter('[data-controller="generic-analysis-chart"]'));
        self::assertSame(
            'Some values are hidden to protect individual hospitals. A gap in the chart therefore does not mean zero.',
            $block->filter('[data-testid="public-analysis-hidden-values"]')->text(),
        );
        self::assertCount(0, $block->filter('details [data-testid="public-analysis-hidden-values"]'));
    }

    public function testTheWholePeriodCarriesItsNote(): void
    {
        $this->insertCases(hospitals: 3);

        $block = $this->render($this->savePublicView(['period' => ['type' => 'all', 'year' => null, 'quarter' => null, 'month' => null]]));

        self::assertCount(1, $block->filter('[data-testid="public-analysis-whole-period"]'));
    }

    public function testAParticipantCanOpenTheViewInTheExplorerExceptFromTheHomepage(): void
    {
        $this->insertCases(hospitals: 3);
        $viewId = $this->savePublicView();
        $this->signIn('ROLE_PARTICIPANT');

        self::assertSame(
            '/statistics/analysis/explorer/'.$viewId,
            $this->render($viewId)->filter('[data-testid="public-analysis-explorer-link"]')->attr('href'),
        );
        self::assertCount(0, $this->render($viewId, homepage: true)->filter('[data-testid="public-analysis-explorer-link"]'));
    }

    public function testAWithheldStatisticLeavesNoTraceForAGuest(): void
    {
        $this->insertCases(hospitals: 2);

        self::assertSame('', $this->html($this->savePublicView()));
    }

    public function testAnAdministratorReadsWhyAStatisticIsHidden(): void
    {
        $this->insertCases(hospitals: 2);
        $this->signIn('ROLE_ADMIN');

        $block = $this->render($this->savePublicView());

        self::assertStringContainsString('too few hospitals', $block->filter('[data-testid="page-statistic-hidden"]')->text());
        self::assertCount(0, $block->filter('[data-testid="public-analysis"]'));
    }

    /** Ten cases of each hospital. */
    private function insertCases(int $hospitals, int $urgency = 1): void
    {
        for ($i = 0; $i < 10 * $hospitals; ++$i) {
            $this->insertProjectionRow('2024-03-10 08:00:00', ['hospital_id' => 1 + $i % $hospitals, 'urgency_code' => $urgency]);
        }
    }

    private function signIn(string $role): void
    {
        $user = UserFactory::createOne(['roles' => [$role]]);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function render(int $viewId, bool $homepage = false): Crawler
    {
        return new Crawler($this->html($viewId, $homepage));
    }

    private function html(int $viewId, bool $homepage = false): string
    {
        return trim(self::getContainer()->get(Environment::class)->render('@Content/page/_blocks.html.twig', [
            'content' => [['type' => 'statistic', 'data' => ['title' => 'Our numbers', 'viewId' => $viewId]]],
            'homepage' => $homepage,
        ]));
    }
}
