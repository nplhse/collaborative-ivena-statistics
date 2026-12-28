<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http\Controller;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Widget\OfferedWidget;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\DistributionResult;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use App\Statistics\UI\Http\Controller\OverviewWidgetCard;
use App\Statistics\UI\Http\Controller\OverviewWidgetCardFactory;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class OverviewWidgetCardFactoryTest extends TestCase
{
    public function testTheTemplateReceivesTheReleasedValues(): void
    {
        $cards = $this->cards(['stay.a' => new DistributionResult(['short' => ['cases' => 12, 'hospitalIds' => [3]]], [3 => 12])]);

        self::assertCount(1, $cards);
        self::assertSame('stay.a: 12 (12)', $cards[0]->body);
        self::assertSame(12, $cards[0]->base());
        self::assertSame(2, $cards[0]->scopeHospitals);
    }

    public function testAWidgetWithoutDataIsLeftOut(): void
    {
        $cards = $this->cards(['stay.a' => null, 'stay.b' => new DistributionResult(['short' => ['cases' => 12, 'hospitalIds' => [3]]], [3 => 12])]);

        self::assertSame(['stay.b'], array_map(static fn (OverviewWidgetCard $card): string => $card->widget->key, $cards));
    }

    public function testAFailingWidgetIsLoggedAndLeavesTheOthers(): void
    {
        $exception = new \RuntimeException('Broken query');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(self::anything(), ['widget' => 'stay.a', 'exception' => $exception]);

        $cards = $this->cards(['stay.a' => $exception, 'stay.b' => new DistributionResult(['short' => ['cases' => 12, 'hospitalIds' => [3]]], [3 => 12])], $logger);

        self::assertTrue($cards[0]->failed);
        self::assertFalse($cards[0]->isWithheld());
        self::assertSame('stay.b: 12 (12)', $cards[1]->body);
    }

    /**
     * A result the privacy rules cannot check, here a hospital outside the scope, is never shown.
     */
    public function testAnUncheckableResultFailsWithoutValues(): void
    {
        $cards = $this->cards(['stay.a' => new DistributionResult(['short' => ['cases' => 12, 'hospitalIds' => [99]]], [99 => 12])]);

        self::assertTrue($cards[0]->failed);
        self::assertNull($cards[0]->result);
        self::assertSame('', $cards[0]->body);
    }

    public function testAWithheldResultCarriesNoValues(): void
    {
        $result = new DistributionResult(['short' => ['cases' => 12, 'hospitalIds' => [3]]], [3 => 12], [3 => 12]);

        $cards = $this->cards(['stay.a' => $result], policy: StatisticsPolicy::Shared);

        self::assertTrue($cards[0]->isWithheld());
        self::assertSame('', $cards[0]->body);
        self::assertSame(0, $cards[0]->base());
    }

    /**
     * @param array<string, WidgetResultInterface|\Throwable|null> $results
     *
     * @return list<OverviewWidgetCard>
     */
    private function cards(array $results, LoggerInterface $logger = new NullLogger(), StatisticsPolicy $policy = StatisticsPolicy::OwnHospitals): array
    {
        $provider = new readonly class($results) implements StatisticsWidgetProviderInterface {
            /**
             * @param array<string, WidgetResultInterface|\Throwable|null> $results
             */
            public function __construct(private array $results)
            {
            }

            #[\Override]
            public static function pluginKey(): string
            {
                return 'stay';
            }

            #[\Override]
            public static function widgets(): array
            {
                return [];
            }

            #[\Override]
            public function result(string $widgetKey, WidgetQuery $query): ?WidgetResultInterface
            {
                $result = $this->results[$widgetKey];

                return $result instanceof \Throwable ? throw $result : $result;
            }
        };
        $hospitalAccess = $this->createStub(HospitalAccessInterface::class);
        $hospitalAccess->method('accessibleHospitalIds')->willReturn([]);
        $twig = new Environment(new ArrayLoader(['widget.html.twig' => '{{ widget.key }}: {{ result.rows[0].cases }} ({{ result.cases }})']));
        $offered = array_map(static fn (string $key): OfferedWidget => new OfferedWidget(
            new StatisticsWidget($key, new TranslatableMessage($key), WidgetForm::Distribution, $policy, [new FactBucket('short', new TranslatableMessage('short'))], template: 'widget.html.twig'),
            new WidgetQuery([3, 4], null, null, null),
        ), array_keys($results));

        return new OverviewWidgetCardFactory(new CellSuppressionViewer($hospitalAccess), $twig, $logger)->create($provider, $offered, new User());
    }
}
