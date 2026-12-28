<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Display;

use App\Encounter\Application\Display\PendingRecordDetailsRegistry;
use App\Encounter\Contract\Display\PendingRecordDetails;
use App\Encounter\Contract\Display\PendingRecordDetailsProviderInterface;
use App\Encounter\Contract\Display\PendingRecordField;
use PHPUnit\Framework\TestCase;

/**
 * The details of a pending record come from the provider of its schema (#1402).
 */
final class PendingRecordDetailsRegistryTest extends TestCase
{
    public function testThePendingRecordDetailsComeFromTheProviderOfItsSchema(): void
    {
        $stay = new PendingRecordDetails(new \DateTimeImmutable('2026-10-12 17:20'), 54, 'F', [new PendingRecordField('stay.diagnosis', 'stay', 'J18.9')]);
        $registry = new PendingRecordDetailsRegistry([$this->provider('probe', null), $this->provider('stay', $stay)]);

        self::assertSame($stay, $registry->detailsFor('stay', '7'));
    }

    public function testASchemaWithoutProviderHasNoDetails(): void
    {
        $registry = new PendingRecordDetailsRegistry([$this->provider('stay', new PendingRecordDetails())]);

        self::assertNull($registry->detailsFor('lab', '7'));
    }

    public function testTheGenderMustBeOneOfTheEncounterValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PendingRecordDetails(gender: 'female');
    }

    private function provider(string $schema, ?PendingRecordDetails $details): PendingRecordDetailsProviderInterface
    {
        return new readonly class($schema, $details) implements PendingRecordDetailsProviderInterface {
            public function __construct(
                private string $schema,
                private ?PendingRecordDetails $details,
            ) {
            }

            #[\Override]
            public function supports(string $schema): bool
            {
                return $this->schema === $schema;
            }

            #[\Override]
            public function detailsFor(string $schema, string $recordId): ?PendingRecordDetails
            {
                return $this->details;
            }
        };
    }
}
