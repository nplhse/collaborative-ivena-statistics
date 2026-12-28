<?php

declare(strict_types=1);

namespace App\Tests\PHPStan\Unit\Rules;

use App\Tests\PHPStan\Rules\ApplicationReadRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ApplicationReadRule>
 */
final class ApplicationReadRuleTest extends RuleTestCase
{
    private const string TIP = 'Read through a repository or query class in Infrastructure; use a contract in Application where Deptrac forbids the dependency.';

    protected function getRule(): Rule
    {
        return new ApplicationReadRule();
    }

    public function testReportsReadsInTheApplicationLayerOnly(): void
    {
        $this->analyse([__DIR__.'/data/application-read.php'], [
            [$this->message('getRepository()'), 19, self::TIP],
            [$this->message('getRepository()'), 20, self::TIP],
            [$this->message('find() on the entity manager'), 21, self::TIP],
            [$this->message('Connection::fetchOne()'), 22, self::TIP],
            [$this->message('Connection::executeQuery()'), 23, self::TIP],
        ]);
    }

    private function message(string $call): string
    {
        return \sprintf('Application services must not read through %s (ADR 009).', $call);
    }
}
