<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Metrics;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Counts exports and downloads by kind and result (`export.requests`, #974). A streamed export counts when its stream
 * has been written (`delivered`) or broke off (`failed`); the exception is passed on unchanged. Never the filter, the
 * scope or the file name.
 */
final readonly class ExportMetrics
{
    public const string ALLOCATIONS = 'allocations';
    public const string EXPLORER_TABLE = 'explorer_table';
    public const string TOP_LIST = 'top_list';
    public const string CLOSURE_ANALYTICS = 'closure_analytics';
    public const string DATA_REQUEST = 'data_request';
    public const string PERSONAL_DATA = 'personal_data';
    public const string IMPORT_SOURCE_FILE = 'import_source_file';

    public const string DELIVERED = 'delivered';
    public const string BLOCKED = 'blocked';
    public const string NOT_FOUND = 'not_found';
    public const string REFUSED = 'refused';
    public const string FAILED = 'failed';

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private OperationalMetrics $metrics,
    ) {
    }

    public function count(string $export, string $result): void
    {
        $this->metrics->count(MetricCatalog::EXPORT_REQUESTS, ['export' => $export, 'result' => $result]);
    }

    public function trackStream(StreamedResponse $response, string $export): StreamedResponse
    {
        $callback = $response->getCallback();
        if (!$callback instanceof \Closure) {
            return $response;
        }

        $response->setCallback(function () use ($callback, $export): mixed {
            try {
                $result = $callback();
            } catch (\Throwable $e) {
                $this->count($export, self::FAILED);

                throw $e;
            }
            $this->count($export, self::DELIVERED);

            return $result;
        });

        return $response;
    }
}
