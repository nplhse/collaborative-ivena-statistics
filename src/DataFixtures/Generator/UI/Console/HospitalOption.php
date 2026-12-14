<?php

declare(strict_types=1);

namespace App\DataFixtures\Generator\UI\Console;

use App\Allocation\Domain\Entity\Hospital;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads `--hospital=<id>` of the generator and demo commands: always the integer hospital ID (#953, D10).
 */
final class HospitalOption
{
    /**
     * @throws \InvalidArgumentException when the value is not a hospital ID
     */
    public static function id(string $value, string $option = '--hospital'): int
    {
        $value = trim($value);
        if (!ctype_digit($value) || 0 === (int) $value) {
            throw new \InvalidArgumentException(\sprintf('%s expects the ID of a hospital, not "%s".', $option, $value));
        }

        return (int) $value;
    }

    /**
     * The hospital, or null when no hospital has the ID.
     *
     * @throws \InvalidArgumentException when the value is not a hospital ID
     */
    public static function find(EntityManagerInterface $entityManager, string $value, string $option = '--hospital'): ?Hospital
    {
        return $entityManager->find(Hospital::class, self::id($value, $option));
    }

    /**
     * @throws \InvalidArgumentException when the value is not a hospital ID or no hospital has it
     */
    public static function get(EntityManagerInterface $entityManager, string $value, string $option = '--hospital'): Hospital
    {
        return self::find($entityManager, $value, $option) ?? throw new \InvalidArgumentException(\sprintf('No hospital found with ID %d.', self::id($value, $option)));
    }
}
