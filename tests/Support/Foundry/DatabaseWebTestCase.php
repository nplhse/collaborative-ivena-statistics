<?php

declare(strict_types=1);

namespace App\Tests\Support\Foundry;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
abstract class DatabaseWebTestCase extends WebTestCase
{
}
