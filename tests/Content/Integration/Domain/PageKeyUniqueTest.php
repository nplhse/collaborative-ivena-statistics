<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Domain;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use App\Content\Infrastructure\Factory\PageFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class PageKeyUniqueTest extends KernelTestCase
{
    use Factories;

    private ValidatorInterface $validator;

    private EntityManagerInterface $entityManager;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testSamePageKeyCannotBeAssignedTwice(): void
    {
        PageFactory::createOne([
            'slug' => 'terms-first',
            'path' => '/legal/terms-first',
            'key' => PageKey::Terms,
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);
        $duplicate = $this->pageWithKey(PageKey::Terms);

        $violations = $this->validator->validate($duplicate);

        self::assertCount(1, $violations);
        self::assertSame('key', $violations[0]->getPropertyPath());
        self::assertSame('page.validation.key_unique', $violations[0]->getMessageTemplate());
    }

    public function testAnotherPageKeyIsAccepted(): void
    {
        PageFactory::createOne([
            'slug' => 'terms-first',
            'path' => '/legal/terms-first',
            'key' => PageKey::Terms,
            'status' => PageTranslation::STATUS_PUBLISHED,
        ]);
        $page = $this->pageWithKey(PageKey::Privacy);

        $violations = $this->validator->validate($page);

        self::assertCount(0, $violations);
    }

    private function pageWithKey(PageKey $key): Page
    {
        $page = new Page()
            ->setKey($key)
            ->setVisibility(Page::VISIBILITY_PUBLIC)
            ->addTranslation(
                new PageTranslation()
                    ->setLocale('en')
                    ->setTitle('Second page')
                    ->setSlug('second-page')
                    ->setPath('/legal/second-page')
                    ->setStatus(PageTranslation::STATUS_PUBLISHED)
                    ->setContent([
                        [
                            'type' => 'richtext',
                            'data' => ['html' => '<p>x</p>'],
                        ],
                    ]),
            );
        $this->entityManager->persist($page);

        return $page;
    }
}
