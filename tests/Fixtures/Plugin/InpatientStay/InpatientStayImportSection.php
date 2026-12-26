<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Import\Application\Contracts\ImportDetailSectionProviderInterface;
use App\Import\Application\DTO\ImportDetailSection;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class InpatientStayImportSection implements ImportDetailSectionProviderInterface
{
    public const string TEMPLATE = '@InpatientStayTest/import_section.html.twig';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function section(int $importId): ?ImportDetailSection
    {
        if (!$this->authorizationChecker->isGranted(InpatientStayUiAccess::ROLE)) {
            return null;
        }

        return new ImportDetailSection(self::TEMPLATE, ['importId' => $importId]);
    }
}
