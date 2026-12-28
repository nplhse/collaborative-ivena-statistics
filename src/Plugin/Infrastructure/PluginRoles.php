<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use App\Plugin\Contract\PluginRole;
use App\Plugin\Contract\PluginRolesInterface;
use App\Shared\Application\Plugin\PluginRoleLabelsInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The `roles()` of the registered plugin bundles (#2887).
 */
#[AsAlias(PluginRoleLabelsInterface::class)]
final readonly class PluginRoles implements PluginRoleLabelsInterface
{
    /**
     * @param array<string, class-string> $bundles
     */
    public function __construct(
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
    ) {
    }

    #[\Override]
    public function labels(): array
    {
        $labels = [];
        foreach (self::declaredBy($this->bundles) as $roles) {
            foreach ($roles as $role) {
                $labels[$role->name] = $role->label;
            }
        }

        return $labels;
    }

    /**
     * @param iterable<class-string> $bundles
     *
     * @return array<class-string, list<PluginRole>> by bundle class
     */
    public static function declaredBy(iterable $bundles): array
    {
        $declared = [];
        foreach ($bundles as $class) {
            if (is_a($class, PluginRolesInterface::class, true)) {
                $declared[$class] = $class::roles();
            }
        }

        return $declared;
    }
}
