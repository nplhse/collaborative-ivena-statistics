<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\Navigation;

use App\Allocation\Application\Hospital\EditSection\HospitalEditSectionLink;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\UI\Navigation\EncounterHospitalEditSectionProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The encounter section of the hospital edit menu: one entry for the grants page (the form to add a
 * grant is reached from there, #2660) and one for the key change, each behind its permission.
 */
final class EncounterHospitalEditSectionProviderTest extends TestCase
{
    public function testGrantManagerGetsOnlyTheGrantsPage(): void
    {
        $provider = new EncounterHospitalEditSectionProvider($this->checker([EncounterAttribute::MANAGE_GRANTS]));

        $sections = $provider->sectionsFor($this->hospital(7));

        self::assertCount(1, $sections);
        self::assertSame(EncounterHospitalEditSectionProvider::SECTION_KEY, $sections[0]->key);
        self::assertSame(
            [['grants', 'app_encounter_grants', ['id' => 7]]],
            array_map(static fn (HospitalEditSectionLink $link): array => [$link->key, $link->route, $link->routeParameters], $sections[0]->links),
        );
    }

    public function testKeyChangeIsAddedWithItsPermission(): void
    {
        $provider = new EncounterHospitalEditSectionProvider($this->checker([EncounterAttribute::MANAGE_GRANTS, EncounterAttribute::CHANGE_KEY]));

        $sections = $provider->sectionsFor($this->hospital(7));

        self::assertSame(['grants', 'key_change'], array_map(static fn (HospitalEditSectionLink $link): string => $link->key, $sections[0]->links));
    }

    public function testUserWithoutPermissionGetsNoSection(): void
    {
        $provider = new EncounterHospitalEditSectionProvider($this->checker([]));

        self::assertSame([], $provider->sectionsFor($this->hospital(7)));
    }

    /**
     * @param list<string> $granted
     */
    private function checker(array $granted): AuthorizationCheckerInterface
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => \in_array($attribute, $granted, true));

        return $checker;
    }

    private function hospital(int $id): Hospital
    {
        $hospital = new Hospital();
        new \ReflectionProperty(Hospital::class, 'id')->setValue($hospital, $id);

        return $hospital;
    }
}
