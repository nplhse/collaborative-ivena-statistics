<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every key the plugin names literally exists in English and German, in its own domain `EdVisit` and in the domains
 * of the application whose texts it uses (general labels, labels of core data; #2464, ADR 057). When the
 * application renames or removes such a text, this test fails instead of the page showing the key. Keys the
 * plugin composes at runtime, and keys of partials that get the domain `d` from the including template, are not
 * covered.
 */
final class TranslationKeysTest extends KernelTestCase
{
    private const string DOMAIN = "'(\\w+)'";

    /** Patterns with the key in group 1 and the domain in group 2. */
    private const array PATTERNS = [
        "/'([\\w.\\-]+)'\\|trans\\(\\{[^}]*\\},\\s*(?:".self::DOMAIN.'|(d))\\)/',
        "/\\bt\\('([\\w.\\-]+)',\\s*\\{[^}]*\\},\\s*(?:".self::DOMAIN.'|(d))\\)/',
        "/->trans\\('([\\w.\\-]+)',\\s*\\[[^\\]]*\\],\\s*".self::DOMAIN.'/',
        "/TranslatableMessage\\('([\\w.\\-]+)',\\s*(?:\\[[^\\]]*\\],\\s*)?(?:domain:\\s*)?".self::DOMAIN.'\\)/',
        "/'label'\\s*=>\\s*'([\\w.\\-]+)',\\s*'labelDomain'\\s*=>\\s*".self::DOMAIN.'/',
        "/\\blabel:\\s*'([\\w.\\-]+)',\\s*labelDomain:\\s*".self::DOMAIN.'/',
    ];

    public function testEveryLiteralKeyExistsInEnglishAndGerman(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);

        $missing = [];
        $keys = $this->keys();
        foreach (['en', 'de'] as $locale) {
            $catalogue = $translator->getCatalogue($locale);
            foreach ($keys as [$key, $domain, $file]) {
                if (!$catalogue->defines($key, $domain)) {
                    $missing[] = \sprintf('%s %s %s (%s)', $locale, $domain, $key, $file);
                }
            }
        }

        self::assertGreaterThan(400, \count($keys), 'the patterns find the keys of the plugin');
        self::assertContains('shared', array_column($keys, 1), 'the plugin uses texts of the application');
        self::assertSame([], $missing);
    }

    /**
     * @return list<array{string, string, string}> key, domain and file
     */
    private function keys(): array
    {
        $root = \dirname(__DIR__, 2);
        $keys = [];
        foreach (['src', 'templates'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || !\in_array($file->getExtension(), ['php', 'twig'], true)) {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());
                // Templates name their main domain once: {% set d = '…' %}.
                $templateDomain = 1 === preg_match("/\\{%-?\\s*set d = '(\\w+)'/", $source, $match) ? $match[1] : null;
                foreach (self::PATTERNS as $pattern) {
                    preg_match_all($pattern, $source, $matches, \PREG_SET_ORDER);
                    foreach ($matches as $found) {
                        $domain = ($found[2] ?? '') !== '' ? $found[2] : $templateDomain;
                        if (null === $domain) {
                            continue; // a partial that gets `d` from the including template
                        }

                        $keys[$found[1].' '.$domain] = [$found[1], $domain, substr($file->getPathname(), \strlen($root) + 1)];
                    }
                }
            }
        }

        return array_values($keys);
    }
}
