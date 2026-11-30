<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\UI\Http\Controller;

use App\Import\Application\Service\ImportUploadGuard;
use App\Import\UI\Http\Controller\NewImportController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * The check is a private controller method: the controller action needs the security and
 * form wiring of a request, so the method is called through reflection on a real form.
 */
final class NewImportControllerRejectUnsupportedImportFileTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->tempFiles, is_file(...)));

        parent::tearDown();
    }

    public function testAddsFieldErrorForRejectedUploadWhenFieldHasNoErrors(): void
    {
        $form = $this->formWithFile($this->createUploadedFile('report.xlsx'));

        $this->invokeRejectUnsupportedImportFile($form);

        self::assertSame(['validation.import.excel_rejected'], $this->fieldErrors($form->get('file')));
    }

    public function testSkipsAddingDuplicateFieldError(): void
    {
        $form = $this->formWithFile($this->createUploadedFile('report.xlsx'));
        $form->get('file')->addError(new FormError('existing'));

        $this->invokeRejectUnsupportedImportFile($form);

        self::assertSame(['existing'], $this->fieldErrors($form->get('file')));
    }

    public function testReturnsEarlyWhenFormHasNoFileField(): void
    {
        $form = Forms::createFormFactory()->createBuilder(FormType::class)
            ->add('upload', FileType::class)
            ->getForm();
        $form->get('upload')->setData($this->createUploadedFile('report.xlsx'));

        $this->invokeRejectUnsupportedImportFile($form);

        self::assertSame([], $this->fieldErrors($form->get('upload')));
    }

    public function testReturnsEarlyWhenFileFieldHoldsNoUpload(): void
    {
        $form = Forms::createFormFactory()->createBuilder(FormType::class)
            ->add('file', TextType::class)
            ->getForm();
        $form->get('file')->setData('report.xlsx');

        $this->invokeRejectUnsupportedImportFile($form);

        self::assertSame([], $this->fieldErrors($form->get('file')));
    }

    /**
     * @return FormInterface<mixed>
     */
    private function formWithFile(UploadedFile $file): FormInterface
    {
        $form = Forms::createFormFactory()->createBuilder(FormType::class)
            ->add('file', FileType::class)
            ->getForm();
        $form->get('file')->setData($file);

        return $form;
    }

    /**
     * @param FormInterface<mixed> $field
     *
     * @return list<string>
     */
    private function fieldErrors(FormInterface $field): array
    {
        return array_map(
            static fn (FormError $error): string => $error->getMessage(),
            iterator_to_array($field->getErrors(), false),
        );
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function invokeRejectUnsupportedImportFile(FormInterface $form): void
    {
        $reflection = new \ReflectionClass(NewImportController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('importUploadGuard')->setValue($controller, new ImportUploadGuard());
        $reflection->getProperty('translator')->setValue($controller, new IdentityTranslator());

        $reflection->getMethod('rejectUnsupportedImportFile')->invoke($controller, $form);
    }

    private function createUploadedFile(string $originalName): UploadedFile
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'import_controller_');
        file_put_contents($tmp, 'dummy');
        $this->tempFiles[] = $tmp;

        return new UploadedFile($tmp, $originalName, 'application/octet-stream', null, true);
    }
}
