<?php

declare(strict_types=1);

namespace App\Tests\Notification\Doubles;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Returns "domain:key {parameters as JSON}", so a test can read which text was asked for with which values.
 */
final class EchoTranslator implements TranslatorInterface
{
    /**
     * @param array<array-key, mixed> $parameters
     */
    #[\Override]
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        return ($domain ?? 'messages').':'.$id.' '.json_encode($parameters, \JSON_THROW_ON_ERROR);
    }

    #[\Override]
    public function getLocale(): string
    {
        return 'en';
    }
}
