<?php

declare(strict_types=1);

namespace App\Tests\PHPStan\Unit\Rules;

use App\Tests\PHPStan\Rules\SortDirectionOrderByRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<SortDirectionOrderByRule>
 */
final class SortDirectionOrderByRuleTest extends RuleTestCase
{
    private const string TIP = 'Use \SortDirection::Ascending or \SortDirection::Descending; map request values with App\Shared\Infrastructure\Doctrine\SortDirections::fromString().';

    protected function getRule(): Rule
    {
        return new SortDirectionOrderByRule();
    }

    public function testReportsStringDirections(): void
    {
        $this->analyse([__DIR__.'/data/order-by-direction.php'], [
            [$this->message('orderBy', 'string'), 9, self::TIP],
            [$this->message('addOrderBy', 'string'), 10, self::TIP],
            [$this->message('orderBy', 'string'), 11, self::TIP],
            [$this->message('orderBy', 'string'), 12, self::TIP],
        ]);
    }

    private function message(string $method, string $type): string
    {
        return sprintf('Pass a \SortDirection as direction to QueryBuilder::%s(), not %s; strings are deprecated in Doctrine ORM 3.8.', $method, $type);
    }
}
