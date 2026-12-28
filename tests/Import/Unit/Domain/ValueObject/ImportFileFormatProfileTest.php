<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Domain\ValueObject;

use App\Import\Domain\Entity\Import;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #1993: the stored form of the format profile.
 */
final class ImportFileFormatProfileTest extends TestCase
{
    public function testItSurvivesTheStoredForm(): void
    {
        $profile = $this->profile();

        self::assertEquals($profile, ImportFileFormatProfile::fromArray($profile->toArray()));
    }

    public function testTheImportStoresAndReturnsIt(): void
    {
        $import = new Import();
        self::assertNull($import->getFormatProfile());

        $import->applyFormatProfile($this->profile());

        self::assertEquals($this->profile(), $import->getFormatProfile());
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('unreadableProvider')]
    public function testUnreadableDataYieldsNull(array $change): void
    {
        self::assertNull(ImportFileFormatProfile::fromArray([...$this->profile()->toArray(), ...$change]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unreadableProvider(): iterable
    {
        yield 'unknown version' => [['version' => 2]];
        yield 'record endings without cr' => [['record_endings' => ['crlf' => 1, 'lf' => 0]]];
        yield 'count as string' => [['records' => '3']];
        yield 'negative count' => [['quoted_fields' => -1]];
        yield 'unread column not a string' => [['unknown_columns' => [1]]];
        yield 'grouped records as string' => [['grouped_records' => 'yes']];
    }

    public function testLineEndingQuotingAndLayout(): void
    {
        $profile = $this->profile();
        self::assertSame(['mixed', 'partial', 'grouped'], [$profile->lineEnding(), $profile->quoting(), $profile->closureLayout()]);

        $none = new ImportFileFormatProfile('UTF-8', false, ['crlf' => 0, 'lf' => 0, 'cr' => 0], 0, 0, 3, 0, 0, 0, 0, null, 3, 0, [], null);
        self::assertSame(['none', 'none', null], [$none->lineEnding(), $none->quoting(), $none->closureLayout()]);
    }

    public function testAProfileStoredBeforeRepairsWereCountedHasNone(): void
    {
        $data = $this->profile()->toArray();
        unset($data['repaired_records']);

        self::assertSame(0, ImportFileFormatProfile::fromArray($data)?->repairedRecords);
    }

    private function profile(): ImportFileFormatProfile
    {
        return new ImportFileFormatProfile('ISO-8859-1', false, ['crlf' => 4, 'lf' => 1, 'cr' => 0], 6, 2, 50, 4, 2, 3, 180, 3, 13, 1, ['tag'], 1, 2);
    }
}
