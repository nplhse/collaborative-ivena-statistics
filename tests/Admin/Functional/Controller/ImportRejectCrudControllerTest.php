<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ImportRejectCrudControllerTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'reject-admin']));
    }

    public function testTheDetailShowsTheRowAsJsonWithACopyButtonAndWithoutCodeEditorOrInlineScript(): void
    {
        $reject = $this->reject(['createdAt: This value should not be blank.'], ['fachgebiet' => 'Innere Medizin', 'line' => 12]);

        $this->client->request(Request::METHOD_GET, '/admin/import-reject/'.$reject->getId());

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('ea-json-pre', $html);
        self::assertStringContainsString('data-controller="copy-to-clipboard"', $html);
        self::assertStringContainsString('Innere Medizin', $html);
        self::assertStringNotContainsString('data-ea-code-editor-field', $html);
        self::assertStringNotContainsString("document.getElementById('copy-json-btn')", $html);
    }

    #[DataProvider('searches')]
    public function testTheSearchMatchesTheImportNameAndTheMessages(?string $query, bool $found): void
    {
        $this->reject(['reject-msg-token: missing field'], ['line' => 21], 'Import Nord');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import-reject', null === $query ? [] : ['query' => $query]);

        self::assertResponseIsSuccessful();
        self::assertSame($found, str_contains($crawler->filter('tbody')->text(), 'Import Nord'));
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function searches(): iterable
    {
        yield 'no search' => [null, true];
        yield 'text of a message' => ['REJECT-MSG-TOKEN', true];
        yield 'import name' => ['Import Nord', true];
        yield 'no match' => ['no-such-reject-token', false];
    }

    /**
     * @param list<mixed> $messages
     */
    #[DataProvider('messagesWithoutCategories')]
    public function testTheMessageColumnCountsMessagesWithoutCategory(array $messages, string $expected): void
    {
        $this->reject($messages, ['line' => 1]);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import-reject');

        self::assertContains($expected, $crawler->filter('tbody tr td')->each(static fn (Crawler $cell): string => trim($cell->text())));
    }

    /**
     * @return iterable<string, array{list<mixed>, string}>
     */
    public static function messagesWithoutCategories(): iterable
    {
        yield 'no message' => [[], 'No messages'];
        yield 'only empty or nested messages' => [['  ', ['nested']], '2 errors'];
    }

    public function testTheMessageColumnShowsUpToFourDistinctCategoriesAndCountsTheRest(): void
    {
        $this->reject([
            'createdAt: This value should not be blank.',
            'age | out of range',
            'Unknown department code',
            'createdAt: Invalid date.',
            'gender: unknown',
            'speciality: unknown',
        ], ['line' => 1]);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import-reject');

        self::assertSame(
            ['createdAt', 'age', 'Unknown', 'gender', '+1'],
            $crawler->filter('tbody tr .badge')->each(static fn (Crawler $badge): string => trim($badge->text())),
        );
    }

    public function testRejectDetailShowsUploadedMarkupAsText(): void
    {
        $reject = $this->reject(['createdAt: This value should not be blank.'], ['fachgebiet' => '<b id="injected">fett</b>'], 'Import Süd', 'Klinik <i>kursiv</i>');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/import-reject/'.$reject->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#injected'));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Klinik <i>kursiv</i>', $html, 'the hospital name is not rendered as markup');
        self::assertStringContainsString('Klinik &lt;i&gt;kursiv&lt;/i&gt;', $html);
        self::assertStringContainsString('<b id=\"injected\">fett</b>', $crawler->filter('.ea-json-pre')->text());
        self::assertStringContainsString('&lt;b id=\\&quot;injected\\&quot;&gt;fett&lt;/b&gt;', $html);
    }

    /**
     * @param list<mixed>          $messages
     * @param array<string, mixed> $row
     */
    private function reject(array $messages, array $row, string $importName = 'Import Ost', string $hospitalName = 'Klinikum Ost'): ImportReject
    {
        $reject = new ImportReject();
        $reject->setImport(ImportFactory::createOne([
            'name' => $importName,
            'hospital' => HospitalFactory::createOne(['name' => $hospitalName]),
        ]));
        $reject->setLineNumber(12);
        $reject->setMessages($messages);
        $reject->setRow($row);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($reject);
        $entityManager->flush();

        return $reject;
    }
}
