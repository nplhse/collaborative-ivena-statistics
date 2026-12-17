<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Filter;

use App\Shared\UI\Filter\IdSetFilter;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\FilterDataDto;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Yes/no filter on ids from a provider, applied to a real user query. The participant filter of the user list uses
 * it (UserCrudFilterTest).
 */
#[ResetDatabase]
final class IdSetFilterTest extends KernelTestCase
{
    use Factories;

    /**
     * @param list<string> $providedUsernames users whose id the provider returns
     * @param list<string> $expected
     */
    #[DataProvider('filterValues')]
    public function testTheFilterKeepsTheProvidedIdsOrAllOthers(bool $value, array $providedUsernames, array $expected): void
    {
        $ids = [];
        foreach (['ada', 'bob', 'cy'] as $username) {
            $user = UserFactory::createOne(['username' => $username]);
            if (\in_array($username, $providedUsernames, true)) {
                $ids[] = (int) $user->getId();
            }
        }

        self::assertSame($expected, $this->filteredUsernames($value, static fn (): array => $ids));
    }

    /**
     * @return iterable<string, array{bool, list<string>, list<string>}>
     */
    public static function filterValues(): iterable
    {
        yield 'yes: the provided ids' => [true, ['ada', 'cy'], ['ada', 'cy']];
        yield 'no: all others' => [false, ['ada', 'cy'], ['bob']];
        yield 'yes without ids: nobody' => [true, [], []];
        yield 'no without ids: everybody' => [false, [], ['ada', 'bob', 'cy']];
    }

    public function testWithoutAYesOrNoTheQueryStaysAsItIsAndTheProviderIsNotCalled(): void
    {
        UserFactory::createOne(['username' => 'ada']);
        $calls = 0;

        $usernames = $this->filteredUsernames(null, static function () use (&$calls): array {
            ++$calls;

            return [];
        });

        self::assertSame([['ada'], 0], [$usernames, $calls]);
    }

    /**
     * @param \Closure(): list<int> $idProvider
     *
     * @return list<string>
     */
    private function filteredUsernames(?bool $value, \Closure $idProvider): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $queryBuilder = $entityManager->createQueryBuilder()
            ->select('entity.username')
            ->from(User::class, 'entity')
            ->orderBy('entity.username');
        $filter = IdSetFilter::new('participantPermissions', 'Participant', $idProvider);
        $filterData = FilterDataDto::new(0, $filter->getAsDto(), 'entity', ['comparison' => '=', 'value' => $value]);

        $filter->apply($queryBuilder, $filterData, null, $this->entityDto($entityManager, User::class));

        return array_values(array_map(strval(...), $queryBuilder->getQuery()->getSingleColumnResult()));
    }

    /**
     * The filter does not read the entity; EasyAdmin passes the one of the CRUD controller.
     *
     * @param class-string $fqcn
     *
     * @return EntityDto<object>
     */
    private function entityDto(EntityManagerInterface $entityManager, string $fqcn): EntityDto
    {
        return new EntityDto($fqcn, $entityManager->getClassMetadata($fqcn));
    }
}
