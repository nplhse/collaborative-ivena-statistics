<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Application\PersonalData;

use App\Shared\Application\PersonalData\PersonalDataReferenceProviderInterface;
use App\User\Application\PersonalData\PersonalDataCatalog;
use App\User\Application\PersonalData\PersonalDataReferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersonalDataReferencesTest extends TestCase
{
    public function testWithoutPluginsTheCoreReferencesAreAll(): void
    {
        $references = new PersonalDataReferences([]);

        self::assertSame(PersonalDataCatalog::REFERENCES, $references->all());
    }

    public function testAPluginAddsTheReferencesOfItsTables(): void
    {
        $references = new PersonalDataReferences([$this->provider(['plugin_decision.decided_by_id' => 'encounter_decisions'])]);

        $all = $references->all();

        self::assertSame('encounter_decisions', $all['plugin_decision.decided_by_id']);
        self::assertCount(\count(PersonalDataCatalog::REFERENCES) + 1, $all);
    }

    /**
     * @param array<string, string> $contributed
     */
    #[DataProvider('refusedReferences')]
    public function testARefusedReferenceFails(array $contributed, string $message): void
    {
        $references = new PersonalDataReferences([$this->provider($contributed)]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $references->all();
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusedReferences(): iterable
    {
        yield 'listed by the core' => [['import.created_by_id' => 'imports'], 'already listed'];
        yield 'unknown kind' => [['plugin_decision.decided_by_id' => 'plugin_decisions'], 'only a kind of record the account removal keeps'];
        yield 'kind the removal deletes' => [['plugin_setting.user_id' => 'table_settings'], 'only a kind of record the account removal keeps'];
    }

    /**
     * @param array<string, string> $references
     */
    private function provider(array $references): PersonalDataReferenceProviderInterface
    {
        return new readonly class($references) implements PersonalDataReferenceProviderInterface {
            /**
             * @param array<string, string> $references
             */
            public function __construct(private array $references)
            {
            }

            #[\Override]
            public function personalDataReferences(): array
            {
                return $this->references;
            }
        };
    }
}
