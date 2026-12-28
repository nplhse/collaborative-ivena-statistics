<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Application\Assignment;

use App\Encounter\Application\Assignment\AssignmentReviewScope;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The conflicts a reviewer may see (#2900): the schemas of the plugins the reviewer holds REVIEW for, with the
 * plugins of the test kernel (`ed_visit`; `inpatient_stay` with the schemas `inpatient_stay` and `test_visit`).
 */
#[ResetDatabase]
final class AssignmentReviewScopeTest extends KernelTestCase
{
    use EncounterTestFixtures;

    /**
     * @return iterable<string, array{string|null, list<EncounterGrantAction>, list<string>|null}>
     */
    public static function grants(): iterable
    {
        yield 'review for all plugins' => [null, [EncounterGrantAction::Review], null];
        yield 'review for the ED plugin' => ['ed_visit', [EncounterGrantAction::Review], ['ed_visit']];
        yield 'review for the test bundle' => ['inpatient_stay', [EncounterGrantAction::Review], ['inpatient_stay', 'test_visit']];
        yield 'view cases for all plugins' => [null, [EncounterGrantAction::ViewCases], []];
    }

    /**
     * @param list<EncounterGrantAction> $actions
     * @param list<string>|null          $expected
     */
    #[DataProvider('grants')]
    public function testTheSchemasFollowTheReviewGrant(?string $pluginKey, array $actions, ?array $expected): void
    {
        self::bootKernel();
        $hospital = $this->hospital($this->user());
        $reviewer = $this->user();
        $this->hospitalGrant($hospital, $reviewer);
        $this->encounterGrant($hospital, $reviewer, $actions, $pluginKey);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($reviewer, 'main', $reviewer->getRoles()));

        $schemas = self::getContainer()->get(AssignmentReviewScope::class)->schemasFor($hospital);

        if (null !== $schemas) {
            sort($schemas);
        }
        self::assertSame($expected, $schemas);
    }
}
