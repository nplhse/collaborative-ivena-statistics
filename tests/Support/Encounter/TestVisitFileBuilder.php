<?php

declare(strict_types=1);

namespace App\Tests\Support\Encounter;

use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;

/**
 * Builds small exchange files of the test-only schema `test_visit` (#2714), the schema core tests use for encounters
 * that a file creates. Synthetic values only.
 */
final readonly class TestVisitFileBuilder
{
    public const string KEY_CHECK = EncounterFileBuilder::KEY_CHECK;

    private EncounterFileBuilder $file;

    private function __construct()
    {
        $this->file = EncounterFileBuilder::for(TestVisitDimension::SCHEMA, TestVisitDimension::header(), TestVisitDimension::FINGERPRINT_RULE);
    }

    public static function create(): self
    {
        return new self();
    }

    public static function fingerprint(string $visit): string
    {
        return hash('sha256', 'test-visit|'.$visit);
    }

    public static function caseKey(string $case): string
    {
        return EncounterFileBuilder::caseKey($case);
    }

    /**
     * Adds a visit that arrived at $arrivedAt (`YYYY-MM-DDTHH:MM`, Europe/Berlin). Without $case the visit label is
     * also the case label.
     *
     * @param array<string, string> $overrides cell values by field name
     */
    public function visit(string $visit, string $arrivedAt, ?string $case = null, array $overrides = []): self
    {
        $this->file->row(array_merge([
            'visit_fingerprint' => self::fingerprint($visit),
            'case_key' => self::caseKey($case ?? $visit),
            'arrived_at' => $arrivedAt,
            'age' => '54',
            'gender' => 'F',
        ], $overrides));

        return $this;
    }

    public function manifest(string $key, ?string $value): self
    {
        $this->file->manifest($key, $value);

        return $this;
    }

    public function declaredRows(int $rows): self
    {
        $this->file->declaredRows($rows);

        return $this;
    }

    /**
     * @param list<string> $header
     */
    public function header(array $header): self
    {
        $this->file->header($header);

        return $this;
    }

    public function build(): string
    {
        return $this->file->build();
    }
}
