<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Faker\Provider;

use Faker\Provider\Base;

/** @psalm-suppress PropertyNotSetInConstructor Faker\Provider\Base declares $unique without setting it in its constructor. */
final class Infection extends Base
{
    /** @var list<string> */
    protected static array $infections = [
        '3MRGN',
        '4MRGN/CRE',
        'Influenza',
        'MRSA',
        'Noro',
        'Sonstiges',
        'TBC',
        'V.a. COVID',
    ];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return self::$infections;
    }

    public function infection(): string
    {
        return self::randomElement(self::$infections);
    }
}
