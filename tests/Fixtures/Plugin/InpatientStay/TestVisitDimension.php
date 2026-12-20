<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Schema\EncounterDimensionInterface;
use App\Encounter\Contract\Schema\EncounterField;
use App\Encounter\Contract\Schema\EncounterFieldType;
use App\Encounter\Contract\Schema\EncounterKeyRules;
use App\Encounter\Domain\Enum\Gender;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Field contract of the synthetic schema `test_visit` v1 (#2714): one row is one visit that creates its own encounter,
 * so core tests cover the whole encounter flow without a shipped plugin. Anchor is the arrival.
 */
final readonly class TestVisitDimension implements EncounterDimensionInterface
{
    public const string SCHEMA = 'test_visit';

    public const string FINGERPRINT_RULE = 'test-visit:v1';

    #[\Override]
    public function schema(): string
    {
        return self::SCHEMA;
    }

    #[\Override]
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('inpatient_stay_test.test_visit.schema', domain: 'inpatient_stay_test');
    }

    #[\Override]
    public function versions(): array
    {
        return [1];
    }

    #[\Override]
    public function fields(int $version): array
    {
        $this->assertVersion($version);

        return [
            new EncounterField('visit_fingerprint', EncounterFieldType::Hmac, required: true),
            new EncounterField('case_key', EncounterFieldType::Hmac, required: true),
            new EncounterField('arrived_at', EncounterFieldType::Timestamp, required: true),
            new EncounterField('age', EncounterFieldType::Integer, true, [], 0, 130),
            EncounterField::code('gender', Gender::class, true),
        ];
    }

    #[\Override]
    public function fingerprintRules(int $version): array
    {
        $this->assertVersion($version);

        return [self::FINGERPRINT_RULE];
    }

    /**
     * Fingerprint over case number and arrival; the case key is the shared `case:v1` rule, so a stay of
     * `inpatient_stay` finds the encounter of a visit with the same case number.
     */
    #[\Override]
    public function keyRules(int $version): EncounterKeyRules
    {
        $this->assertVersion($version);

        return new EncounterKeyRules('visit_fingerprint', self::FINGERPRINT_RULE, [EncounterKeyRules::PART_CASE_NUMBER, EncounterKeyRules::PART_ANCHOR], 'case_key', 'case:v1');
    }

    /**
     * @return list<string>
     */
    public static function header(): array
    {
        return array_map(static fn (EncounterField $field): string => $field->name, new self()->fields(1));
    }

    private function assertVersion(int $version): void
    {
        if (1 !== $version) {
            throw new \InvalidArgumentException(sprintf('Schema test_visit has no version %d.', $version));
        }
    }
}
