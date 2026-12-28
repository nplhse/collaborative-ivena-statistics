<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure\DependencyInjection;

use App\Plugin\Contract\PluginRole;
use App\Plugin\Infrastructure\PluginRoles;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Checks the roles the plugin bundles declare and lets ROLE_ADMIN inherit those that ask for it (#2887). A bundle cannot
 * do the latter with prependExtensionConfig(): the entry for ROLE_ADMIN in security.yaml replaces a prepended one.
 */
final readonly class PluginRolesPass implements CompilerPassInterface
{
    public const string PATTERN = '/^ROLE_[A-Z][A-Z0-9_]*$/';

    private const string HIERARCHY = 'security.role_hierarchy.roles';
    private const string ADMIN = 'ROLE_ADMIN';

    /**
     * @param list<string> $applicationRoles
     */
    public function __construct(
        private array $applicationRoles,
    ) {
    }

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');
        $declared = PluginRoles::declaredBy($bundles);

        $problems = $this->problems($declared);
        if ([] !== $problems) {
            throw new \RuntimeException(implode(' ', $problems));
        }

        $inherited = [];
        foreach ($declared as $roles) {
            foreach ($roles as $role) {
                if ($role->inheritedByAdmin) {
                    $inherited[] = $role->name;
                }
            }
        }
        if ([] === $inherited) {
            return;
        }

        /** @var array<string, list<string>> $hierarchy */
        $hierarchy = $container->getParameter(self::HIERARCHY);
        $hierarchy[self::ADMIN] = [...$hierarchy[self::ADMIN] ?? [], ...$inherited];
        $container->setParameter(self::HIERARCHY, $hierarchy);
    }

    /**
     * @param array<class-string, list<PluginRole>> $declared by bundle class
     *
     * @return list<string> one message per problem
     */
    private function problems(array $declared): array
    {
        $problems = [];
        $bundleByRole = [];
        foreach ($declared as $bundle => $roles) {
            foreach ($roles as $role) {
                if (1 !== preg_match(self::PATTERN, $role->name)) {
                    $problems[] = \sprintf('The role "%s" of %s is invalid: it must match %s.', $role->name, $bundle, self::PATTERN);
                } elseif (\in_array($role->name, $this->applicationRoles, true)) {
                    $problems[] = \sprintf('The role "%s" of %s is a role of the application.', $role->name, $bundle);
                } elseif (isset($bundleByRole[$role->name])) {
                    $problems[] = \sprintf('The role "%s" is declared more than once: %s, %s.', $role->name, $bundleByRole[$role->name], $bundle);
                }
                $bundleByRole[$role->name] ??= $bundle;
            }
        }

        return $problems;
    }
}
