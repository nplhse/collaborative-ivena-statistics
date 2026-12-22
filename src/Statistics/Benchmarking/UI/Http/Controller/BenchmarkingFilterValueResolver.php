<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\UI\Http\Controller;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsFilterFactory;
use App\Statistics\UI\Http\Controller\StatisticsFilterInputFactory;
use App\User\Domain\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsTargetedValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Primary filter of the benchmarking page: its hospital scopes need the benchmarking permission (#3029).
 */
#[AsTargetedValueResolver]
final readonly class BenchmarkingFilterValueResolver implements ValueResolverInterface
{
    public function __construct(
        private StatisticsFilterFactory $statisticsFilterFactory,
        private StatisticsFilterInputFactory $statisticsFilterInputFactory,
        private Security $security,
    ) {
    }

    /**
     * @return iterable<int, StatisticsFilter>
     */
    #[\Override]
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $user = $this->security->getUser();
        $domainUser = $user instanceof User ? $user : null;

        yield $this->statisticsFilterFactory->createFromInput(
            $this->statisticsFilterInputFactory->fromQuery($request->query, $domainUser),
            $domainUser,
            HospitalPermission::Benchmarking,
        );
    }
}
