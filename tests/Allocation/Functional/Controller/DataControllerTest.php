<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller;

use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class DataControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;

    public function testOverviewIsDisplayed(): void
    {
        $client = $this->createClientAsParticipant();

        $client->request(Request::METHOD_GET, '/explore');

        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Explore Data');
        self::assertSelectorTextContains('h1', 'Explore Data');
    }
}
