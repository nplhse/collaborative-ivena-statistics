<?php

declare(strict_types=1);

namespace App\Admin\Application\Service;

use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The lines of the format profile of an import's source file (#1993), as the admin detail page shows them.
 */
final readonly class ImportFormatProfileLines
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @return array<string, string> line key => translated text; the closure layout only for closure files
     */
    public function of(ImportFileFormatProfile $profile): array
    {
        $lines = [
            'encoding' => $this->trans('admin.import.format_profile.value.encoding', [
                'encoding' => $profile->encoding,
                'bom' => $profile->byteOrderMark ? 'yes' : 'no',
            ]),
            'line_endings' => $this->trans('admin.import.format_profile.value.line_endings', [
                'style' => strtoupper($profile->lineEnding()),
                'crlf' => $profile->recordEndings['crlf'],
                'lf' => $profile->recordEndings['lf'],
                'cr' => $profile->recordEndings['cr'],
                'in_fields' => $profile->lineBreaksInFields,
            ]),
            'quoting' => $this->trans('admin.import.format_profile.value.quoting', [
                'style' => $profile->quoting(),
                'quoted' => $profile->quotedFields,
                'total' => $profile->quotedFields + $profile->unquotedFields,
            ]),
            'records' => $this->trans('admin.import.format_profile.value.records', [
                'records' => $profile->records,
                'multi_line' => $profile->multiLineRecords,
                'max_lines' => $profile->maxLinesPerRecord,
                'longest' => $profile->longestRecord ?? 0,
                'bytes' => $profile->longestRecordBytes,
            ]),
        ];
        $layout = $profile->closureLayout();
        if (null !== $layout) {
            $lines['closure_layout'] = $this->trans('admin.import.format_profile.value.closure_layout', [
                'layout' => $layout,
                'grouped' => $profile->groupedRecords ?? 0,
            ]);
        }
        $lines['columns'] = $this->trans('admin.import.format_profile.value.columns', [
            'columns' => $profile->headerColumns,
            'other' => $profile->recordsWithOtherColumnCount,
        ]);
        $lines['unknown_columns'] = [] === $profile->unknownColumns
            ? $this->trans('admin.import.format_profile.value.no_unknown_columns')
            : implode(', ', $profile->unknownColumns);

        return $lines;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'admin');
    }
}
