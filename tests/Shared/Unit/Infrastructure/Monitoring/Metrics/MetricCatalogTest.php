<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Metrics;

use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricDefinition;
use PHPUnit\Framework\TestCase;

/**
 * Guards the rule of #974: metric attributes are bounded and never name a person, an object, a URL or free text.
 */
final class MetricCatalogTest extends TestCase
{
    /** Attribute names that would carry personal data or ids. */
    private const array FORBIDDEN_ATTRIBUTE_PARTS = ['id', 'user', 'name', 'email', 'mail', 'url', 'path', 'ip', 'hospital', 'message', 'text', 'username'];

    public function testEveryMetricIsFoundByItsName(): void
    {
        foreach (MetricCatalog::all() as $name => $definition) {
            self::assertSame($name, $definition->name);
            self::assertSame($definition, MetricCatalog::find($name));
            self::assertMatchesRegularExpression('/^[a-z][a-z_]*(\.[a-z_]+)+$/', $name);
        }
    }

    public function testAttributesAreBoundedAndCarryNoPersonalData(): void
    {
        foreach (MetricCatalog::all() as $definition) {
            foreach ($definition->attributes as $attribute => $allowed) {
                foreach (explode('_', $attribute) as $part) {
                    self::assertNotContains($part, self::FORBIDDEN_ATTRIBUTE_PARTS, \sprintf('%s.%s', $definition->name, $attribute));
                }
                if (MetricDefinition::CODE_IDENTIFIER === $allowed) {
                    continue;
                }
                self::assertNotSame([], $allowed);
                foreach ($allowed as $value) {
                    self::assertMatchesRegularExpression('/^[a-z][a-z_]*$/', $value, \sprintf('%s.%s', $definition->name, $attribute));
                }
            }
        }
    }

    public function testUnknownMetricsAreNotFound(): void
    {
        self::assertNull(MetricCatalog::find('user.signed_in'));
    }
}
