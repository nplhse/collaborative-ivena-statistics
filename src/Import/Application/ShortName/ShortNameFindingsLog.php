<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Import\Domain\Entity\Import;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use Psr\Log\LoggerInterface;

/**
 * One warning per allocation or closure run whose file holds rows of other hospitals or unknown short names (#2647,
 * #2669): ids and counts only, no hospital names and no short names, so it can go to Sentry.
 */
final class ShortNameFindingsLog
{
    public const string EVENT = 'import.other_hospital_rows';

    public static function write(LoggerInterface $logger, Import $import, ImportShortNameReport $report): void
    {
        if ($report->isEmpty()) {
            return;
        }

        $logger->warning(self::EVENT, [
            'id' => $import->getId(),
            'type' => $import->getType()?->value,
            'hospital_id' => $import->getHospital()?->getId(),
            // "hospital id:rows" pairs as one string, so the log attribute stays a scalar.
            'other_hospitals' => implode(',', array_map(
                static fn (int $hospitalId, int $rows): string => $hospitalId.':'.$rows,
                array_keys($report->otherHospitalRows),
                $report->otherHospitalRows,
            )),
            'other_hospital_records' => $report->otherHospitalRowCount(),
            'unknown_names' => \count($report->unknownNameRows),
            'unknown_name_records' => $report->unknownNameRowCount(),
        ]);
    }
}
