<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * Loads the lazy Turbo Frames of the last page like a browser does (#1012) and puts their content into the page, so
 * the selector assertions of WebTestCase see the page as its users see it. A frame whose response has no frame with
 * its id keeps its placeholder, as Turbo would show an error there.
 *
 * Use it right after the page request; afterwards the client's response is the one of the last frame.
 */
trait LoadsLazyFrames
{
    protected function loadLazyFrames(KernelBrowser $client): Crawler
    {
        $pageUri = $client->getRequest()->getUri();
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML((string) $client->getResponse()->getContent(), \LIBXML_NOERROR);
        libxml_use_internal_errors($previous);

        foreach ($this->lazyFrames($document) as $frame) {
            $id = $frame->getAttribute('id');
            $client->request(Request::METHOD_GET, $frame->getAttribute('src'));
            $loaded = $client->getCrawler()->filter('turbo-frame#'.$id);
            if (0 === $loaded->count()) {
                continue;
            }
            $source = $loaded->getNode(0);
            if (!$source instanceof \DOMElement) {
                continue;
            }
            $frame->parentNode?->replaceChild($document->importNode($source, true), $frame);
        }

        $crawler = new Crawler((string) $document->saveHTML(), $pageUri);
        // The assertions of WebTestCase read the client's crawler; it has no setter.
        new \ReflectionProperty(AbstractBrowser::class, 'crawler')->setValue($client, $crawler);

        return $crawler;
    }

    /**
     * @return list<\DOMElement>
     */
    private function lazyFrames(\DOMDocument $document): array
    {
        $frames = [];
        foreach ($document->getElementsByTagName('turbo-frame') as $frame) {
            if ('lazy' === $frame->getAttribute('loading') && '' !== $frame->getAttribute('src')) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }
}
