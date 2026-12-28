<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Translation;

use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * The user form and the personal data page build the key of a role name from the role, so no other check finds a
 * missing one (#3081).
 */
final class RoleNameTranslationTest extends KernelTestCase
{
    #[TestWith(['en'])]
    #[TestWith(['de'])]
    public function testEveryRoleHasAName(string $locale): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        $catalogue = $translator->getCatalogue($locale);

        // defines() ignores the fallback locale, so a missing DE message is not hidden by the EN one.
        $missing = array_values(array_filter(
            UserRole::ALL,
            static fn (string $role): bool => !$catalogue->defines('label.user.badge.'.strtolower(substr($role, 5)), 'user+intl-icu'),
        ));

        self::assertSame([], $missing);
    }
}
