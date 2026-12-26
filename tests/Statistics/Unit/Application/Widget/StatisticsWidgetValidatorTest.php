<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Widget;

use App\Statistics\Application\Widget\StatisticsWidgetValidator;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The checks of statistics widgets when the container is built (ADR 059, "Lifecycle, performance and validation").
 */
final class StatisticsWidgetValidatorTest extends TestCase
{
    public function testValidWidgetsHaveNoProblem(): void
    {
        self::assertSame([], $this->problems(
            $this->widget('stay.count'),
            $this->widget('stay.classes', WidgetForm::Distribution, ['short', 'not_documented'], '@Stay/classes.html.twig'),
        ));
    }

    public function testThePluginKeyMustBelongToARegisteredPlugin(): void
    {
        $provider = $this->provider();

        self::assertSame(
            ['Statistics widget provider '.$provider.': no registered plugin bundle has the key "stay".'],
            StatisticsWidgetValidator::problems([$provider], ['other']),
        );
    }

    public function testAPluginHasAtMostOneProvider(): void
    {
        $provider = $this->provider();

        self::assertSame(
            ['Plugin "stay" has more than one statistics widget provider: '.$provider.', '.$provider.'.'],
            StatisticsWidgetValidator::problems([$provider, $provider], ['stay']),
        );
    }

    public function testAKeyStartsWithThePluginKeyAndIsUnique(): void
    {
        self::assertSame([
            $this->definition('other.count').': the key must be "stay.<name>" with a lowercase name.',
            $this->definition('stay.count').': the key is declared twice.',
        ], $this->problems($this->widget('other.count'), $this->widget('stay.count'), $this->widget('stay.count')));
    }

    public function testADistributionNeedsBucketsAndATemplate(): void
    {
        self::assertSame([
            $this->definition('stay.classes').': the form "distribution" needs buckets.',
            $this->definition('stay.classes').': the form "distribution" needs a template.',
        ], $this->problems($this->widget('stay.classes', WidgetForm::Distribution)));
    }

    public function testBucketKeysAreValidAndUnique(): void
    {
        self::assertSame([
            $this->definition('stay.classes').': the bucket "short" is listed twice.',
            $this->definition('stay.classes').': the bucket key "Too long" is invalid.',
        ], $this->problems($this->widget('stay.classes', WidgetForm::Distribution, ['short', 'short', 'Too long'], '@Stay/classes.html.twig')));
    }

    public function testAFigureHasNoBuckets(): void
    {
        self::assertSame(
            [$this->definition('stay.count').': the form "figure" has no buckets.'],
            $this->problems($this->widget('stay.count', buckets: ['short'])),
        );
    }

    public function testAGroupedStatisticHasBuckets(): void
    {
        self::assertSame([], $this->problems($this->widget('stay.times', WidgetForm::GroupedStatistic, ['short'], '@Stay/times.html.twig')));
        self::assertSame([
            $this->definition('stay.times').': the form "grouped_statistic" needs buckets.',
            $this->definition('stay.times').': the form "grouped_statistic" needs a template.',
        ], $this->problems($this->widget('stay.times', WidgetForm::GroupedStatistic)));
    }

    public function testARankingNeedsALimitAndATemplateButNoBuckets(): void
    {
        $template = '@Stay/top.html.twig';

        self::assertSame([], $this->problems($this->widget('stay.top', WidgetForm::Ranking, template: $template, limit: 1)));
        self::assertSame([], $this->problems($this->widget('stay.top', WidgetForm::Ranking, ['missing'], $template, 10)));
        self::assertSame([
            $this->definition('stay.top').': the form "ranking" needs a template.',
            $this->definition('stay.top').': a ranking needs a limit of at least 1.',
        ], $this->problems($this->widget('stay.top', WidgetForm::Ranking)));
        self::assertSame(
            [$this->definition('stay.top').': a ranking needs a limit of at least 1.'],
            $this->problems($this->widget('stay.top', WidgetForm::Ranking, template: $template, limit: 0)),
        );
    }

    public function testOnlyARankingHasALimit(): void
    {
        self::assertSame(
            [$this->definition('stay.classes').': only a ranking has a limit.'],
            $this->problems($this->widget('stay.classes', WidgetForm::Distribution, ['short'], '@Stay/classes.html.twig', 10)),
        );
    }

    public function testATemplateIsNamespaced(): void
    {
        self::assertSame(
            [$this->definition('stay.classes').': the template "classes.html.twig" is not a namespaced HTML template.'],
            $this->problems($this->widget('stay.classes', WidgetForm::Distribution, ['short'], 'classes.html.twig')),
        );
    }

    public function testAFigureAndAStatisticTakeNoTemplate(): void
    {
        self::assertSame([], $this->problems($this->widget('stay.age', WidgetForm::Statistic)));
        self::assertSame(
            [
                $this->definition('stay.count').': the form "figure" takes no template, the application renders its card.',
                $this->definition('stay.age').': the form "statistic" takes no template, the application renders its card.',
            ],
            $this->problems(
                $this->widget('stay.count', template: '@Stay/count.html.twig'),
                $this->widget('stay.age', WidgetForm::Statistic, template: '@Stay/age.html.twig'),
            ),
        );
    }

    /**
     * @return list<string>
     */
    private function problems(StatisticsWidget ...$widgets): array
    {
        return StatisticsWidgetValidator::problems([$this->provider(...$widgets)], ['stay']);
    }

    private function definition(string $key): string
    {
        return \sprintf('Statistics widget "%s" of plugin "stay" (%s)', $key, $this->provider());
    }

    /**
     * @param list<string> $buckets
     */
    private function widget(string $key, WidgetForm $form = WidgetForm::Figure, array $buckets = [], ?string $template = null, ?int $limit = null): StatisticsWidget
    {
        $label = new TranslatableMessage('label');

        return new StatisticsWidget(
            $key,
            $label,
            $form,
            StatisticsPolicy::OwnHospitals,
            array_map(static fn (string $bucket): FactBucket => new FactBucket($bucket, $label), $buckets),
            template: $template,
            limit: $limit,
        );
    }

    /**
     * @return class-string<StatisticsWidgetProviderInterface>
     */
    private function provider(StatisticsWidget ...$widgets): string
    {
        $provider = new class implements StatisticsWidgetProviderInterface {
            /** @var list<StatisticsWidget> */
            public static array $widgets = [];

            #[\Override]
            public static function pluginKey(): string
            {
                return 'stay';
            }

            #[\Override]
            public static function widgets(): array
            {
                return self::$widgets;
            }

            #[\Override]
            public function result(string $widgetKey, WidgetQuery $query): ?WidgetResultInterface
            {
                return null;
            }
        };
        $provider::$widgets = array_values($widgets);

        return $provider::class;
    }
}
