<?php

declare(strict_types=1);

namespace App\Feedback\UI\Http;

/**
 * Reads the page context and the spam signals of a feedback submission from the raw form values. The widget script
 * fills them in the browser, so every value may be missing or malformed; invalid values fall back to "unknown".
 */
final class FeedbackSubmissionInput
{
    /** The route name of the page, or null when it is missing or contains anything but letters, digits, `_` and `.`. */
    public static function routeName(mixed $raw): ?string
    {
        if (!\is_string($raw) || '' === trim($raw)) {
            return null;
        }

        return 1 === preg_match('/^[a-zA-Z0-9_.]+$/D', $raw) ? $raw : null;
    }

    /**
     * The stored context: the route parameters without internal ones (keys starting with `_`, numeric keys) and the
     * extra context. Invalid JSON counts as empty.
     *
     * @return array{route_params: array<string, mixed>, extra: array<mixed>}
     */
    public static function context(mixed $routeParamsRaw, mixed $extraRaw): array
    {
        return [
            'route_params' => self::filterRouteParams(self::decodeArray($routeParamsRaw)),
            'extra' => self::decodeArray($extraRaw),
        ];
    }

    /** Both honeypots: the hidden `website` field and the visually hidden `subject` text field. */
    public static function honeypot(mixed $website, mixed $subject): string
    {
        $values = [];
        foreach ([$website, $subject] as $raw) {
            if (\is_string($raw)) {
                $values[] = trim($raw);
            }
        }

        return implode('', $values);
    }

    /** The Unix time the widget was rendered at, or null when it is missing or not a whole number. */
    public static function renderedAt(mixed $raw): ?int
    {
        $value = \is_scalar($raw) ? trim((string) $raw) : '';

        return '' !== $value && ctype_digit($value) ? (int) $value : null;
    }

    /** @return array<mixed> */
    private static function decodeArray(mixed $raw): array
    {
        if (!\is_string($raw) || '' === trim($raw)) {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     */
    private static function filterRouteParams(array $params): array
    {
        $filtered = [];
        foreach ($params as $key => $value) {
            if (!\is_string($key) || str_starts_with($key, '_')) {
                continue;
            }

            $filtered[$key] = $value;
        }

        return $filtered;
    }
}
