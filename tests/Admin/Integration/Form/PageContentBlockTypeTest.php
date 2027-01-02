<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Form;

use App\Admin\UI\Form\PageContentBlockDataFieldsConfigurator;
use App\Admin\UI\Form\PageContentBlockType;
use App\Content\Domain\Entity\Media;
use App\Content\Domain\Enum\PageContentBlockType as BlockType;
use App\Content\Infrastructure\Factory\MediaFactory;
use App\Tests\Statistics\Support\SavesPublicExplorerViewsTrait;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * One block of the page editor (#967) as a form, without the EasyAdmin page around it: the data fields of each block
 * type, a type change on submit and the field templates the editor script swaps in. The rules of a type change are
 * tested in PageContentBlockTypeChangeTest, the page in PageTranslationEditorControllerTest.
 */
#[ResetDatabase]
final class PageContentBlockTypeTest extends KernelTestCase
{
    use SavesPublicExplorerViewsTrait;

    /**
     * @param list<string> $fields
     */
    #[DataProvider('fieldsPerType')]
    public function testEachBlockTypeHasItsDataFields(?string $type, array $fields): void
    {
        $block = $this->blockForm(['type' => $type, 'enabled' => true, 'data' => []]);

        self::assertSame($fields, array_keys($block->get('data')->all()));
    }

    /**
     * @return iterable<string, array{?string, list<string>}>
     */
    public static function fieldsPerType(): iterable
    {
        yield 'rich text' => ['richtext', ['html']];
        yield 'image' => ['image', ['mediaId', 'src', 'alt', 'caption', 'size', 'float']];
        yield 'call to action' => ['cta', ['headline', 'buttonLabel', 'linkType', 'buttonUrl', 'mediaId', 'openInNewTab']];
        yield 'quote' => ['quote', ['text']];
        yield 'headline' => ['headline', ['text', 'level', 'align', 'spacingBefore', 'spacingAfter']];
        yield 'highlight' => ['highlight', ['variant', 'title', 'html', 'iconMode', 'icon']];
        yield 'accordion' => ['accordion', ['items']];
        yield 'cards' => ['cards', ['items']];
        yield 'child pages' => ['child_pages', ['numbered']];
        yield 'learn more' => ['read_more', ['title', 'items']];
        yield 'help search' => ['help_search', []];
        yield 'help topics' => ['help_topics', []];
        yield 'board members' => ['board_members', []];
        yield 'hero' => ['hero', ['title', 'text', 'buttonLabel', 'buttonUrl', 'secondaryButtonLabel', 'secondaryButtonUrl']];
        yield 'key figures' => ['key_figures', ['figure1', 'figure2', 'figure3', 'figure4']];
        yield 'features' => ['features', ['title', 'text', 'layout', 'items', 'mediaPosition', 'media']];
        yield 'statistic' => ['statistic', ['title', 'text', 'viewId']];
        yield 'plugins' => ['plugins', ['items']];
        yield 'unknown type: rich text' => ['no-such-type', ['html']];
        yield 'no type: rich text' => [null, ['html']];
    }

    public function testAStatisticOffersTheSavedViewsWithTheirAuthor(): void
    {
        $author = UserFactory::createOne(['username' => 'jane']);
        $own = $this->savePublicView(title: 'Age', creator: $author);
        $orphan = $this->savePublicView(title: 'Sex');

        $choices = $this->blockForm(['type' => 'statistic', 'data' => []])->get('data')->get('viewId')->createView()->vars['choices'];

        self::assertSame(['Views of other users'], array_keys($choices));
        self::assertSame(
            [[$own, 'Age (jane)'], [$orphan, 'Sex (deleted account)']],
            array_map(static fn (ChoiceView $choice): array => [$choice->data, $choice->label], array_values($choices['Views of other users']->choices)),
        );
    }

    public function testATypeChangeCarriesTheRichTextBodyOver(): void
    {
        $block = $this->submitBlock(['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<p>Body</p>']], ['type' => 'highlight', 'enabled' => '1', 'data' => ['html' => '<p>Body</p>']]);

        self::assertSame(['highlight', '<p>Body</p>'], [$block->getData()['type'] ?? null, $block->getData()['data']['html'] ?? null]);
        self::assertCount(0, $block->getErrors());
    }

    public function testATypeChangeThatWouldDiscardContentKeepsTheTypeAndTheInput(): void
    {
        $block = $this->submitBlock(['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<p>Body</p>']], ['type' => 'quote', 'enabled' => '1', 'data' => ['html' => '<p>Changed body</p>']]);

        self::assertSame(['richtext', '<p>Changed body</p>'], [$block->getData()['type'] ?? null, $block->getData()['data']['html'] ?? null]);
    }

    public function testATypeChangeThatWouldDiscardContentIsReportedAtTheBlock(): void
    {
        $block = $this->submitBlock(['type' => 'richtext', 'enabled' => true, 'data' => ['html' => '<p>Body</p>']], ['type' => 'quote', 'enabled' => '1', 'data' => ['html' => '<p>Changed body</p>']]);

        $messages = array_map(static fn (FormError $error): string => $error->getMessage(), iterator_to_array($block->getErrors()));
        self::assertCount(1, $messages);
        self::assertStringContainsString('The block type was not changed', $messages[0]);
    }

    public function testTheNewBlockTemplateCarriesTheDataFieldsOfEveryType(): void
    {
        $view = $this->contentForm()->createView();

        $templates = $view['content']->vars['prototype']->vars['type_templates'] ?? [];

        self::assertSame(array_map(static fn (BlockType $type): string => $type->value, BlockType::cases()), array_keys($templates));
        self::assertSame('PageTranslation[content][__contentname__][data][text]', $templates['quote']['text']->vars['full_name'] ?? null);
    }

    public function testAnExistingBlockHasNoTemplates(): void
    {
        $view = $this->contentForm([['type' => 'quote', 'enabled' => true, 'data' => ['text' => 'Quote']]])->createView();

        self::assertArrayNotHasKey('type_templates', $view['content'][0]->vars);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('mediaSelections')]
    public function testAStoredMediaIdThatIsNoFileBecomesNoSelection(array $data): void
    {
        $hydrated = self::getContainer()->get(PageContentBlockDataFieldsConfigurator::class)->hydrateMediaReference($data);

        self::assertNull($hydrated['mediaId']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function mediaSelections(): iterable
    {
        yield 'empty selection kept in a draft' => [['mediaId' => '']];
        yield 'id of a deleted file' => [['mediaId' => 999999]];
        yield 'digits of a deleted file' => [['mediaId' => '999999']];
        yield 'no id at all' => [['mediaId' => 'abc']];
    }

    public function testAStoredMediaIdBecomesTheFile(): void
    {
        $media = MediaFactory::createOne();

        $hydrated = self::getContainer()->get(PageContentBlockDataFieldsConfigurator::class)->hydrateMediaReference(['mediaId' => (string) $media->getId()]);

        self::assertSame($media->getId(), $hydrated['mediaId'] instanceof Media ? $hydrated['mediaId']->getId() : null);
    }

    public function testStoredImagesOfAFeaturesBlockBecomeFilesOrNoSelection(): void
    {
        $media = MediaFactory::createOne();

        $block = $this->blockForm(['type' => 'features', 'enabled' => true, 'data' => ['media' => [
            ['mediaId' => (string) $media->getId()],
            ['mediaId' => ''],
        ]]]);

        $images = $block->get('data')->get('media');
        self::assertInstanceOf(Media::class, $images->get('0')->get('mediaId')->getData());
        self::assertNull($images->get('1')->get('mediaId')->getData());
    }

    public function testDataWithoutAMediaIdStaysAsItIs(): void
    {
        $hydrated = self::getContainer()->get(PageContentBlockDataFieldsConfigurator::class)->hydrateMediaReference(['text' => 'Quote']);

        self::assertSame(['text' => 'Quote'], $hydrated);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return FormInterface<array<string, mixed>>
     */
    private function blockForm(array $data): FormInterface
    {
        return $this->contentForm([$data])->get('content')->get('0');
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $submitted
     *
     * @return FormInterface<array<string, mixed>>
     */
    private function submitBlock(array $stored, array $submitted): FormInterface
    {
        $form = $this->contentForm([$stored]);
        $form->submit(['content' => ['0' => $submitted]]);

        return $form->get('content')->get('0');
    }

    /**
     * The block collection as the editor builds it, named like the page translation form.
     *
     * @param list<array<string, mixed>> $content
     *
     * @return FormInterface<array<string, mixed>>
     */
    private function contentForm(array $content = []): FormInterface
    {
        return self::getContainer()->get(FormFactoryInterface::class)
            ->createNamedBuilder('PageTranslation', FormType::class, ['content' => $content], ['csrf_protection' => false])
            ->add('content', CollectionType::class, [
                'entry_type' => PageContentBlockType::class,
                'allow_add' => true,
                'prototype' => true,
                'prototype_name' => '__contentname__',
            ])
            ->getForm();
    }
}
