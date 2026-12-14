<?php

declare(strict_types=1);

namespace App\Import\Application\Exception;

final class RowRejectException extends \RuntimeException
{
    public const string REASON_VALIDATION = 'validation';
    public const string REASON_ROW_TYPE_UNKNOWN = 'row_type_unknown';

    /**
     * @param list<string>        $messages
     * @param array<string,mixed> $context
     */
    public function __construct(
        private readonly array $messages,
        private readonly array $context = [],
    ) {
        parent::__construct($messages[0] ?? 'Row rejected');
    }

    /**
     * @return list<string>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * @return array<string,mixed>
     */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * Bounded category of the reject for the run's metrics (#974): the error code of a wrapped ImportException in
     * lower case, else `validation`. Never a message or a value of the row.
     */
    public function reasonCategory(): string
    {
        $code = $this->context['error_code'] ?? null;

        return \is_string($code) && 1 === preg_match('/^[A-Z][A-Z_]{0,63}$/', $code) ? strtolower($code) : self::REASON_VALIDATION;
    }
}
