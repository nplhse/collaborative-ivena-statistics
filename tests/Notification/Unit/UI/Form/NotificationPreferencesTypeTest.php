<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\UI\Form;

use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Preference\NotificationPreferenceMatrix;
use App\Notification\Application\Preference\NotificationPreferenceMatrixBuilder;
use App\Notification\Application\Preference\NotificationPreferenceSet;
use App\Notification\UI\Form\NotificationPreferencesType;
use App\Tests\Support\Notification\Type\FixedTestNotification;
use App\Tests\Support\Notification\Type\MandatoryInAppTestNotification;
use App\Tests\Support\Notification\Type\ToastTestNotification;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Validator\Validation;

/**
 * test.toast is configurable in in_app and toast, test.mandatory_in_app has a mandatory in_app channel and a
 * configurable toast, test.fixed cannot be configured at all.
 */
final class NotificationPreferencesTypeTest extends TestCase
{
    public function testOffersOneCheckboxPerConfigurableControl(): void
    {
        $form = $this->form();

        self::assertSame(
            [
                'category-account-toast',
                'type-test-mandatory_in_app-toast',
                'category-announcements-in_app',
                'category-announcements-toast',
                'type-test-toast-in_app',
                'type-test-toast-toast',
            ],
            array_keys($form->get('preferences')->all()),
        );
    }

    public function testSubmittedCheckboxesBecomeBooleans(): void
    {
        $form = $this->form();

        $form->submit(['preferences' => ['type-test-toast-toast' => '1']]);

        self::assertTrue($form->isValid());
        self::assertSame(['type-test-toast-in_app' => false, 'type-test-toast-toast' => true], array_intersect_key(
            $form->get('preferences')->getData(),
            ['type-test-toast-in_app' => true, 'type-test-toast-toast' => true],
        ));
    }

    /**
     * The controller answers such a form with 422 and stores nothing.
     */
    #[DataProvider('fieldsWithoutCheckbox')]
    public function testFieldsWithoutCheckboxMakeTheFormInvalid(string $field): void
    {
        $form = $this->form();

        $form->submit(['preferences' => [$field => '1']]);

        self::assertFalse($form->isValid());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fieldsWithoutCheckbox(): iterable
    {
        yield 'mandatory channel' => ['type-test-mandatory_in_app-in_app'];
        yield 'non-configurable type' => ['type-test-fixed-in_app'];
        yield 'type that is not offered' => ['type-admin-import_failed-in_app'];
    }

    /**
     * @return FormInterface<array<string, mixed>>
     */
    private function form(): FormInterface
    {
        return Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory()
            ->create(NotificationPreferencesType::class, null, ['matrix' => $this->matrix()]);
    }

    private function matrix(): NotificationPreferenceMatrix
    {
        $builder = new NotificationPreferenceMatrixBuilder(
            new NotificationRegistry([
                'test.toast' => ToastTestNotification::class,
                'test.fixed' => FixedTestNotification::class,
                'test.mandatory_in_app' => MandatoryInAppTestNotification::class,
            ]),
            new RoleHierarchy([]),
        );

        return $builder->build(new User(), NotificationPreferenceSet::fromOverrides([]));
    }
}
