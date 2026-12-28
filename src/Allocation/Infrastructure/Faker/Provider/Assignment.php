<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Faker\Provider;

use Faker\Provider\Base;

/** @psalm-suppress PropertyNotSetInConstructor Faker\Provider\Base declares $unique without setting it in its constructor. */
final class Assignment extends Base
{
    /** @var list<string> */
    protected static array $assignments = [
        'Arzt/Arzt',
        'Einweisung',
        'Notzuweisung',
        'Patient',
        'RD',
        'ZLST',
    ];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return self::$assignments;
    }

    public function assignment(): string
    {
        return self::randomElement(self::$assignments);
    }
}
