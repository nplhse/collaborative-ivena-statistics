<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Twig;

use App\Allocation\Application\Explore\ExploreShowUrlResolver;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\UI\Twig\ExploreEntityLinkExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

final class ExploreEntityLinkExtensionTest extends TestCase
{
    private const string PUBLIC_ID = '11111111-1111-4111-8111-111111111111';

    public function testExploreEntityUrlDelegatesToResolver(): void
    {
        $department = $this->department('Cardiology');
        $extension = $this->extension();

        $url = $extension->exploreEntityUrl($department);

        self::assertSame('/explore/department/'.self::PUBLIC_ID, $url);
    }

    public function testExploreEntityLinkRendersAnchorForResolvableEntity(): void
    {
        $department = $this->department('Cardiology');
        $extension = $this->extension();

        $html = $extension->exploreEntityLink($department);

        self::assertSame('<a href="/explore/department/'.self::PUBLIC_ID.'">Cardiology</a>', $html);
    }

    public function testExploreEntityLinkAppliesClassAndCustomLabel(): void
    {
        $department = $this->department('Cardiology');
        $extension = $this->extension();

        $html = $extension->exploreEntityLink($department, [
            'label' => 'Dept',
            'class' => 'link-secondary',
            'target' => '_top',
        ]);

        self::assertSame('<a href="/explore/department/'.self::PUBLIC_ID.'" class="link-secondary" target="_top">Dept</a>', $html);
    }

    public function testExploreEntityLinkEscapesLabelAndClass(): void
    {
        $department = $this->department('A <b>bold</b> name');
        $extension = $this->extension();

        $html = $extension->exploreEntityLink($department, ['class' => 'x"onclick']);

        self::assertSame('<a href="/explore/department/'.self::PUBLIC_ID.'" class="x&quot;onclick">A &lt;b&gt;bold&lt;/b&gt; name</a>', $html);
    }

    public function testExploreEntityLinkRendersPlainTextWhenEntityHasNoDestination(): void
    {
        $raw = new IndicationRaw();
        $raw->setName('Raw indication');
        $raw->setPublicId(Uuid::fromString(self::PUBLIC_ID));
        $extension = $this->extension();

        $html = $extension->exploreEntityLink($raw);

        self::assertSame('Raw indication', $html);
    }

    public function testExploreEntityLinkRendersDefaultFallbackForNullEntity(): void
    {
        $extension = $this->extension();

        $html = $extension->exploreEntityLink(null);

        self::assertSame('—', $html);
    }

    public function testExploreEntityLinkRendersCustomFallbackForNullEntity(): void
    {
        $extension = $this->extension();

        $html = $extension->exploreEntityLink(null, ['empty' => 'n/a']);

        self::assertSame('n/a', $html);
    }

    public function testExploreEntityLinkUsesTheFallbackAsLabelForAnEntityWithoutName(): void
    {
        $entity = new \stdClass();
        $extension = $this->extension();

        $html = $extension->exploreEntityLink($entity, ['empty' => 'n/a']);

        self::assertSame('n/a', $html);
    }

    private function extension(): ExploreEntityLinkExtension
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => match ($route) {
                'app_explore_department_show' => '/explore/department/'.($params['publicId'] ?? ''),
                default => throw new \InvalidArgumentException($route),
            },
        );

        return new ExploreEntityLinkExtension(new ExploreShowUrlResolver($urlGenerator));
    }

    private function department(string $name): Department
    {
        $department = new Department();
        $department->setName($name);
        $department->setPublicId(Uuid::fromString(self::PUBLIC_ID));

        return $department;
    }
}
