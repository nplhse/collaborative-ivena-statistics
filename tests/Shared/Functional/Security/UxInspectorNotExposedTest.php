<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Security;

use App\Tests\Support\Foundry\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Symfony UX Inspector is a development-only tool (issue #701). This guards
 * against registering the bundle outside the dev environment.
 */
final class UxInspectorNotExposedTest extends DatabaseWebTestCase
{
    public function testBundleIsNotRegistered(): void
    {
        $kernel = self::bootKernel();

        $bundles = $kernel->getBundles();

        self::assertArrayNotHasKey('UXInspectorBundle', $bundles);
    }

    public function testInspectorScriptIsNotServed(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/_ux/inspector.js');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testPagesDoNotLoadTheInspector(): void
    {
        $client = self::createClient();
        $client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();

        $content = $client->getResponse()->getContent();
        self::assertNotFalse($content);
        self::assertStringNotContainsString('/_ux/inspector.js', $content);
    }
}
