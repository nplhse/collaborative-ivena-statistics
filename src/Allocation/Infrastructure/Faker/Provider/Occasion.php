<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Faker\Provider;

use Faker\Provider\Base;

/** @psalm-suppress PropertyNotSetInConstructor Faker\Provider\Base declares $unique without setting it in its constructor. */
final class Occasion extends Base
{
    /** @var list<string> */
    protected static array $occasions = [
        'Arbeitsunfall',
        'aus Arztpraxis',
        'Diagnostik',
        'Häuslicher Einsatz',
        'Intervention',
        'Öffentlicher Raum',
        'Sekundärverlegung',
        'Sonstiger Einsatz',
        'Verkehrsunfall',
    ];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return self::$occasions;
    }

    public function occasion(): string
    {
        return self::randomElement(self::$occasions);
    }
}
