<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\UI\Http\Controller;

use App\Shared\Application\RateLimit\ClientRateLimit;
use App\Shared\Infrastructure\Monitoring\Metrics\ExportMetrics;
use App\Statistics\AnalysisExplorer\Application\AnalysisRunnerRegistry;
use App\Statistics\AnalysisExplorer\Application\AnalysisViewConfigNormalizer;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCellSuppressor;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerComparisonGate;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerReferenceComparisonPolicy;
use App\Statistics\AnalysisExplorer\Application\ExplorerAnalysisQueryFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigMapper;
use App\Statistics\AnalysisExplorer\Application\ExplorerResultsTableExportBuilder;
use App\Statistics\AnalysisExplorer\Domain\Exception\InvalidExplorerConfigException;
use App\Statistics\AnalysisExplorer\Domain\Exception\UnsupportedAnalysisException;
use App\Statistics\GenericAnalysis\Application\Contract\AnalysisExportServiceInterface;
use App\User\Domain\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class AnalysisExplorerExportController extends AbstractController
{
    private const string CSRF_TOKEN_ID = 'explorer_export_csv';

    public function __construct(
        private readonly ClientRateLimit $clientRateLimit,
        private readonly ExplorerReferenceComparisonPolicy $referenceComparisonPolicy,
        private readonly ExplorerConfigMapper $configMapper,
        private readonly AnalysisViewConfigNormalizer $configNormalizer,
        private readonly ExplorerAnalysisQueryFactory $queryFactory,
        private readonly AnalysisRunnerRegistry $runnerRegistry,
        private readonly ExplorerResultsTableExportBuilder $exportBuilder,
        private readonly AnalysisExportServiceInterface $exportService,
        private readonly LoggerInterface $logger,
        private readonly ExplorerComparisonGate $comparisonGate,
        private readonly ExplorerCellSuppressor $cellSuppressor,
        private readonly ?ExportMetrics $exportMetrics = null,
    ) {
    }

    #[Route(
        '/statistics/analysis/explorer/export/table.csv',
        name: 'app_stats_analysis_explorer_export_csv',
        methods: ['POST'],
    )]
    #[IsGranted('ROLE_USER')]
    public function exportTableCsv(
        Request $request,
        #[CurrentUser] ?User $user,
        #[Autowire(service: 'limiter.analysis_explorer_export')]
        RateLimiterFactory $analysisExplorerExportLimiter,
    ): Response {
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Invalid CSRF token.');
        }

        $userKey = $user instanceof User && null !== $user->getId()
            ? (string) $user->getId()
            : 'anon';
        if (!$this->clientRateLimit->acceptUserAndIp($analysisExplorerExportLimiter, 'analysis_explorer_export', $userKey, $request)) {
            throw new TooManyRequestsHttpException(message: 'Too many export requests. Please try again later.');
        }

        $appliedConfigState = $request->request->getString('appliedConfigState');
        if ('' === $appliedConfigState) {
            throw new BadRequestHttpException('Missing applied configuration state.');
        }

        try {
            /** @var array<string, mixed> $state */
            $state = json_decode($appliedConfigState, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('Invalid applied configuration state.');
        }

        try {
            $config = $this->configMapper->viewConfigFromState($state, $user);
        } catch (InvalidExplorerConfigException|\ValueError) {
            // #1796: a tampered state answers like an unsupported analysis, without naming the value.
            return new Response('Unsupported analysis configuration.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // The posted state comes from the client: the comparison is checked again for this viewer (#1346).
        $normalizedConfig = $this->referenceComparisonPolicy->effective($this->configNormalizer->normalize($config), $user)->config;

        try {
            $query = $this->queryFactory->create($normalizedConfig, $user);
            $result = $this->runnerRegistry->run($normalizedConfig, $query);
            // The same comparison rule as the page (#1859): a withheld result exports its header and a notice.
            $withheld = [] !== $result->rows && $this->comparisonGate->isWithheld($query, $user);
            // The small-cell rule (#1859) on what is shown: hidden cells are null and carry their text.
            $result = $withheld ? $result : $this->cellSuppressor->apply($query, $result, $user);
        } catch (UnsupportedAnalysisException) {
            return new Response('Unsupported analysis configuration.', Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $exception) {
            $this->logger->error('Analysis Explorer CSV export failed.', [
                'exception' => $exception,
            ]);
            $this->exportMetrics?->count(ExportMetrics::EXPLORER_TABLE, ExportMetrics::FAILED);

            return new Response('Analysis export failed.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $document = $withheld
            ? $this->exportBuilder->buildWithheld($normalizedConfig, $result)
            : $this->exportBuilder->build($normalizedConfig, $result);

        $response = $this->exportService->exportTable($document, 'csv', $result->title);

        return $this->exportMetrics?->trackStream($response, ExportMetrics::EXPLORER_TABLE) ?? $response;
    }

    public static function csrfTokenId(): string
    {
        return self::CSRF_TOKEN_ID;
    }
}
