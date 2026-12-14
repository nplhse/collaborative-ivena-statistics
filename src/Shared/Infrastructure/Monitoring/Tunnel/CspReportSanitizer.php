<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Tunnel;

/**
 * Reduces a CSP violation report (`application/csp-report`, the `report-uri` format) to the fields that explain the
 * violation before it goes to Sentry (#974). URLs lose their query string and fragment, which can carry tokens or
 * filter values; the script sample (the first characters of an inline script) and unknown fields are dropped.
 */
final class CspReportSanitizer
{
    /** Fields kept as they are. */
    private const array PLAIN_FIELDS = [
        'violated-directive',
        'effective-directive',
        'original-policy',
        'disposition',
        'status-code',
        'line-number',
        'column-number',
    ];

    /** Fields that hold a URL (or a keyword such as `inline`, `eval`, `data`). */
    private const array URL_FIELDS = ['document-uri', 'referrer', 'blocked-uri', 'source-file'];

    /**
     * @return string|null the JSON to forward, or null when the body is no CSP report
     */
    public function sanitize(string $body): ?string
    {
        try {
            $decoded = json_decode($body, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!\is_array($decoded) || !\is_array($decoded['csp-report'] ?? null)) {
            return null;
        }

        $report = [];
        foreach ($decoded['csp-report'] as $field => $value) {
            if (\in_array($field, self::URL_FIELDS, true) && \is_string($value)) {
                $report[$field] = $this->withoutQuery($value);
            } elseif (\in_array($field, self::PLAIN_FIELDS, true) && (\is_string($value) || \is_int($value))) {
                $report[$field] = $value;
            }
        }

        if (!isset($report['document-uri']) || (!isset($report['violated-directive']) && !isset($report['effective-directive']))) {
            return null;
        }

        return json_encode(['csp-report' => $report], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    private function withoutQuery(string $url): string
    {
        $end = strcspn($url, '?#');

        return substr($url, 0, $end);
    }
}
