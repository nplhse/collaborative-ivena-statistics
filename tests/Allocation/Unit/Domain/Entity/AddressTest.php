<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Address;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressTest extends TestCase
{
    #[DataProvider('addressProvider')]
    public function testSingleLineJoinsOnlyThePresentParts(string $street, string $postalCode, string $city, string $country, string $expected): void
    {
        $address = new Address()
            ->setStreet($street)
            ->setPostalCode($postalCode)
            ->setCity($city)
            ->setState('Hessen')
            ->setCountry($country);

        self::assertSame($expected, $address->singleLine());
    }

    /**
     * @return array<string, array{street: string, postalCode: string, city: string, country: string, expected: string}>
     */
    public static function addressProvider(): array
    {
        return [
            'every part' => ['street' => 'Hauptstraße 1', 'postalCode' => '60311', 'city' => 'Frankfurt', 'country' => 'DE', 'expected' => 'Hauptstraße 1, 60311 Frankfurt · DE'],
            'no part' => ['street' => '', 'postalCode' => '', 'city' => '', 'country' => '', 'expected' => ''],
            'city and country only' => ['street' => '', 'postalCode' => '', 'city' => 'Teststadt', 'country' => 'DE', 'expected' => 'Teststadt · DE'],
            'postal code without city' => ['street' => 'Hauptstraße 1', 'postalCode' => '60311', 'city' => '', 'country' => '', 'expected' => 'Hauptstraße 1, 60311'],
            'country only' => ['street' => '', 'postalCode' => '', 'city' => '', 'country' => 'DE', 'expected' => 'DE'],
            'the state is not part of the line' => ['street' => 'Hauptstraße 1', 'postalCode' => '', 'city' => 'Frankfurt', 'country' => '', 'expected' => 'Hauptstraße 1, Frankfurt'],
        ];
    }
}
