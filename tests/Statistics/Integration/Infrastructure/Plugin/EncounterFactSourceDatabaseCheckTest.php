<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Infrastructure\Plugin;

use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use App\Statistics\Contract\FactSource\FactMeasure;
use App\Statistics\Infrastructure\Plugin\EncounterFactSourceDatabaseCheck;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The database checks of `app:plugin:status --strict` for encounter fact sources (ADR 059, "Uniqueness"). The table
 * `stats_fact_probe` exists only inside the transaction of each test.
 */
final class EncounterFactSourceDatabaseCheckTest extends DatabaseKernelTestCase
{
    public function testTheFactSourceOfTheTestPluginMeetsItsContract(): void
    {
        $check = self::getContainer()->get(EncounterFactSourceDatabaseCheck::class);
        self::assertInstanceOf(EncounterFactSourceDatabaseCheck::class, $check);

        self::assertSame([], $check->problems());
    }

    public function testAMissingTableIsAProblem(): void
    {
        self::assertSame(
            ['Encounter fact source "probe.facts" of plugin "probe": the table or view "stats_fact_missing" does not exist.'],
            $this->problems('stats_fact_missing'),
        );
    }

    public function testMissingColumnsAndAMissingUniqueKeyAreProblems(): void
    {
        $this->connection()->executeStatement('CREATE TABLE stats_fact_probe (encounter_id INT NOT NULL)');
        $this->connection()->executeStatement('CREATE INDEX idx_stats_fact_probe ON stats_fact_probe (encounter_id)');

        self::assertSame([
            'Encounter fact source "probe.facts" of plugin "probe": the column "class" of "stats_fact_probe" does not exist.',
            'Encounter fact source "probe.facts" of plugin "probe": the column "minutes" of "stats_fact_probe" does not exist.',
            'Encounter fact source "probe.facts" of plugin "probe": the table "stats_fact_probe" has no primary or unique key on encounter_id alone.',
        ], $this->problems('stats_fact_probe'));
    }

    public function testAPartialOrCompositeUniqueKeyDoesNotCount(): void
    {
        $this->connection()->executeStatement('CREATE TABLE stats_fact_probe (encounter_id INT, class TEXT, minutes INT, hospital_id INT)');
        $this->connection()->executeStatement('CREATE UNIQUE INDEX uniq_stats_fact_probe_partial ON stats_fact_probe (encounter_id) WHERE minutes > 0');
        $this->connection()->executeStatement('CREATE UNIQUE INDEX uniq_stats_fact_probe_pair ON stats_fact_probe (encounter_id, hospital_id)');

        self::assertSame(
            ['Encounter fact source "probe.facts" of plugin "probe": the table "stats_fact_probe" has no primary or unique key on encounter_id alone.'],
            $this->problems('stats_fact_probe'),
        );
    }

    public function testATableWithAUniqueKeyOnEncounterIdHasNoProblem(): void
    {
        $this->connection()->executeStatement('CREATE TABLE stats_fact_probe (encounter_id INT PRIMARY KEY, class TEXT, minutes INT)');

        self::assertSame([], $this->problems('stats_fact_probe'));
    }

    /**
     * @return list<string>
     */
    private function problems(string $table): array
    {
        $provider = new class($table) implements EncounterFactSourceProviderInterface {
            private static string $table;

            public function __construct(string $table)
            {
                self::$table = $table;
            }

            #[\Override]
            public static function factSources(): array
            {
                $label = new TranslatableMessage('label');

                return [new EncounterFactSource(
                    'probe',
                    'probe.facts',
                    self::$table,
                    $label,
                    [new FactDimension('probe.class', 'class', $label, [new FactBucket('short', $label)])],
                    [new FactMeasure('probe.minutes', 'minutes', $label)],
                )];
            }
        };

        return new EncounterFactSourceDatabaseCheck(new EncounterFactSourceRegistry([$provider]), $this->connection())->problems();
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
