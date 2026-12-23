<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Statistics\Contract\FactSource\FactMeasure;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The encounter fact source of the test plugin, the view `test_inpatient_stay_facts` (ADR 059). An encounter may have
 * several stays; the view counts the earliest, and of stays admitted at the same time the one with the lowest id.
 */
final readonly class InpatientStayFactSources implements EncounterFactSourceProviderInterface
{
    private const string DOMAIN = 'inpatient_stay_test';

    #[\Override]
    public static function factSources(): array
    {
        return [
            new EncounterFactSource(
                pluginKey: InpatientStayTestBundle::pluginKey(),
                key: 'inpatient_stay.stay',
                table: 'test_inpatient_stay_facts',
                label: new TranslatableMessage('inpatient_stay_test.statistics.stay', domain: self::DOMAIN),
                dimensions: [
                    new FactDimension(
                        key: 'inpatient_stay.length_of_stay_class',
                        column: 'length_of_stay_class',
                        label: new TranslatableMessage('inpatient_stay_test.statistics.length_of_stay_class', domain: self::DOMAIN),
                        buckets: [
                            self::bucket('under_3_days'),
                            self::bucket('3_to_7_days'),
                            self::bucket('from_7_days'),
                        ],
                    ),
                ],
                measures: [
                    new FactMeasure(
                        key: 'inpatient_stay.length_of_stay',
                        column: 'length_of_stay_minutes',
                        label: new TranslatableMessage('inpatient_stay_test.statistics.length_of_stay', domain: self::DOMAIN),
                    ),
                ],
                pluginRecord: true,
            ),
        ];
    }

    private static function bucket(string $key): FactBucket
    {
        return new FactBucket($key, new TranslatableMessage('inpatient_stay_test.statistics.length_of_stay_class.'.$key, domain: self::DOMAIN));
    }
}
