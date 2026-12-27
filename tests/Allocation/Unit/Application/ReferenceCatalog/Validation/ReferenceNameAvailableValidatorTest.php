<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\ReferenceCatalog\Validation;

use App\Allocation\Application\Contracts\ReferenceCatalogEntitiesInterface;
use App\Allocation\Application\ReferenceCatalog\Validation\ReferenceNameAvailable;
use App\Allocation\Application\ReferenceCatalog\Validation\ReferenceNameAvailableValidator;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Domain\Entity\Occasion;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<ReferenceNameAvailableValidator>
 */
final class ReferenceNameAvailableValidatorTest extends ConstraintValidatorTestCase
{
    private Department $cardiology;

    private DepartmentAlias $heart;

    #[\Override]
    protected function setUp(): void
    {
        $this->cardiology = new Department()->setName('Kardiologie');
        $this->heart = new DepartmentAlias($this->cardiology, 'Herzmedizin', 'unambiguous_alias', 'admin');

        parent::setUp();
    }

    public function testANewSpellingIsAccepted(): void
    {
        $this->validator->validate(new DepartmentAlias($this->cardiology, 'Kardio', 'unambiguous_alias', 'admin'), new ReferenceNameAvailable());

        $this->assertNoViolation();
    }

    #[TestWith(['Kardiologie'])]
    #[TestWith(['Kardiologie Nord'])]
    public function testAnEntryKeepsItsNameOrGetsAFreeOne(string $name): void
    {
        $this->validator->validate($this->cardiology->setName($name), new ReferenceNameAvailable());

        $this->assertNoViolation();
    }

    public function testAnAliasDoesNotCollideWithItself(): void
    {
        $this->validator->validate($this->heart, new ReferenceNameAvailable());

        $this->assertNoViolation();
    }

    #[TestWith([''])]
    #[TestWith(['Kardio'])]
    public function testAnUnfinishedFormIsLeftToTheOtherConstraints(string $name): void
    {
        $this->validator->validate(new DepartmentAlias(null, $name, 'unambiguous_alias', 'admin'), new ReferenceNameAvailable());

        $this->assertNoViolation();
    }

    public function testAnotherConstraintIsRefused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate($this->heart, new NotNull());
    }

    public function testAnotherObjectIsRefused(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $this->validator->validate(new Occasion(), new ReferenceNameAvailable());
    }

    public function testAnAliasMustNotRepeatAnotherAlias(): void
    {
        $this->validator->validate(new DepartmentAlias(null, ' HERZMEDIZIN', 'unambiguous_alias', 'admin'), new ReferenceNameAvailable());

        $this->assertViolation('reference_name.is_alias', 'Kardiologie');
    }

    public function testAnAliasMustNotRepeatTheNameOfAnEntry(): void
    {
        $this->validator->validate(new DepartmentAlias(null, 'kardiologie', 'unambiguous_alias', 'admin'), new ReferenceNameAvailable());

        $this->assertViolation('reference_name.is_name', 'Kardiologie');
    }

    public function testAnEntryMustNotTakeTheNameOfAnAlias(): void
    {
        $this->validator->validate(new Department()->setName('Herzmedizin'), new ReferenceNameAvailable());

        $this->assertViolation('reference_name.is_alias', 'Kardiologie');
    }

    public function testAnIsolationSpellingNeedsAnIsolationDepartment(): void
    {
        $this->validator->validate(new DepartmentAlias($this->cardiology, 'Kardio - Isolierung', 'unambiguous_alias', 'admin'), new ReferenceNameAvailable());

        $this->assertViolation('reference_name.variant', 'Kardiologie');
    }

    #[\Override]
    protected function createValidator(): ReferenceNameAvailableValidator
    {
        $catalog = self::createStub(ReferenceCatalogEntitiesInterface::class);
        $catalog->method('findAll')->willReturnMap([
            [Department::class, [$this->cardiology]],
            [DepartmentAlias::class, [$this->heart]],
        ]);

        return new ReferenceNameAvailableValidator($catalog);
    }

    private function assertViolation(string $message, string $entry): void
    {
        $this->buildViolation($message)
            ->setParameter('{{ entry }}', $entry)
            ->atPath('property.path.name')
            ->assertRaised();
    }
}
