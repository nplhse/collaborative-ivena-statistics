<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore;

use App\Allocation\Application\Explore\ExploreShowUrlResolver;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assignment;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Domain\Entity\SecondaryTransport;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

final class ExploreShowUrlResolverTest extends TestCase
{
    private const string PUBLIC_ID = '11111111-1111-4111-8111-111111111111';

    #[DataProvider('supportedEntityProvider')]
    public function testResolveUrlForSupportedEntities(object $entity, string $expectedRoute): void
    {
        $resolver = new ExploreShowUrlResolver($this->urlGenerator());

        $url = $resolver->resolveUrl($entity);

        self::assertSame('/'.$expectedRoute.'/'.self::PUBLIC_ID, $url);
    }

    public function testResolveUrlReturnsNullForNullEntity(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::never())->method('generate');
        $resolver = new ExploreShowUrlResolver($urlGenerator);

        $url = $resolver->resolveUrl(null);

        self::assertNull($url);
    }

    public function testResolveUrlReturnsNullForUnsupportedEntity(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::never())->method('generate');
        $raw = new IndicationRaw();
        $raw->setPublicId(Uuid::fromString(self::PUBLIC_ID));
        $resolver = new ExploreShowUrlResolver($urlGenerator);

        $url = $resolver->resolveUrl($raw);

        self::assertNull($url);
    }

    public function testResolveUrlReturnsNullWhenPublicIdIsMissing(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::never())->method('generate');
        $resolver = new ExploreShowUrlResolver($urlGenerator);

        $url = $resolver->resolveUrl(new Department());

        self::assertNull($url);
    }

    public function testResolveUrlFollowsParentClassForDoctrineProxies(): void
    {
        $proxy = new class extends Department {};
        $proxy->setPublicId(Uuid::fromString(self::PUBLIC_ID));
        $resolver = new ExploreShowUrlResolver($this->urlGenerator());

        $url = $resolver->resolveUrl($proxy);

        self::assertSame('/app_explore_department_show/'.self::PUBLIC_ID, $url);
    }

    public function testResolveUrlForClassGeneratesShowUrl(): void
    {
        $resolver = new ExploreShowUrlResolver($this->urlGenerator());

        $url = $resolver->resolveUrlForClass(Department::class, Uuid::fromString(self::PUBLIC_ID));

        self::assertSame('/app_explore_department_show/'.self::PUBLIC_ID, $url);
    }

    public function testResolveUrlForClassAcceptsPublicIdString(): void
    {
        $resolver = new ExploreShowUrlResolver($this->urlGenerator());

        $url = $resolver->resolveUrlForClass(IndicationNormalized::class, self::PUBLIC_ID);

        self::assertSame('/app_explore_indication_show/'.self::PUBLIC_ID, $url);
    }

    public function testResolveUrlForClassReturnsNullForUnsupportedClass(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::never())->method('generate');
        $resolver = new ExploreShowUrlResolver($urlGenerator);

        $url = $resolver->resolveUrlForClass(\stdClass::class, self::PUBLIC_ID);

        self::assertNull($url);
    }

    public function testResolveUrlReturnsNullForUnknownClass(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::never())->method('generate');
        $resolver = new ExploreShowUrlResolver($urlGenerator);

        $url = $resolver->resolveUrl(new \stdClass());

        self::assertNull($url);
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function supportedEntityProvider(): iterable
    {
        yield 'allocation' => [new Allocation()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_allocation_show'];
        yield 'assignment' => [new Assignment()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_assignment_show'];
        yield 'department' => [new Department()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_department_show'];
        yield 'dispatch area' => [new DispatchArea()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_dispatch_area_show'];
        yield 'hospital' => [new Hospital()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_hospital_show'];
        yield 'indication group' => [new IndicationGroup()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_indication_group_show'];
        yield 'indication' => [new IndicationNormalized()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_indication_show'];
        yield 'infection' => [new Infection()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_infection_show'];
        yield 'mci case' => [new MciCase()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_mci_case_show'];
        yield 'occasion' => [new Occasion()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_occasion_show'];
        yield 'secondary transport' => [new SecondaryTransport()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_secondary_transport_show'];
        yield 'speciality' => [new Speciality()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_speciality_show'];
        yield 'state' => [new State()->setPublicId(Uuid::fromString(self::PUBLIC_ID)), 'app_explore_state_show'];
    }

    /**
     * Builds "/<route>/<publicId>" so the URL proves the route and the public id.
     */
    private function urlGenerator(): UrlGeneratorInterface
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => '/'.$route.'/'.$params['publicId'],
        );

        return $urlGenerator;
    }
}
