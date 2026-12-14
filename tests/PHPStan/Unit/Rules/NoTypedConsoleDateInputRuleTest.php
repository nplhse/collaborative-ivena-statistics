<?php

declare(strict_types=1);

namespace App\Tests\PHPStan\Unit\Rules;

use App\Tests\PHPStan\Rules\NoTypedConsoleDateInputRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<NoTypedConsoleDateInputRule>
 */
final class NoTypedConsoleDateInputRuleTest extends RuleTestCase
{
    private const string TIP = "Declare it as ?string and parse it with new DatePoint(\$value, reference: \$this->clock->now()) or createFromFormat('!Y-m-d', \$value). See docs/03-development/testing.md (Time in code and tests).";

    protected function getRule(): Rule
    {
        return new NoTypedConsoleDateInputRule($this->createReflectionProvider());
    }

    public function testReportsDateTypedConsoleInputOnly(): void
    {
        $this->analyse([__DIR__.'/data/console-date-input.php'], [
            [$this->message('option', 'date'), 12, self::TIP],
            [$this->message('argument', 'day'), 15, self::TIP],
            [$this->message('option', 'until'), 24, self::TIP],
        ]);
    }

    private function message(string $kind, string $name): string
    {
        return sprintf('Console %s $%s is typed as a date; outside the framework Application (e.g. in CommandTester tests) Symfony resolves relative values from the system time, not from the Symfony clock.', $kind, $name);
    }
}
