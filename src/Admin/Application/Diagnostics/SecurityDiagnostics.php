<?php

declare(strict_types=1);

namespace App\Admin\Application\Diagnostics;

use App\User\Application\Contract\TwoFactorStatusInterface;
use App\User\Domain\Enum\TwoFactorUnavailableReason;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The security lines of the system diagnostics page (#2728): two-factor authentication, the obligation for
 * administrators and the sign-in lock. Configuration only: no key, no fingerprint and no data about single accounts.
 */
final readonly class SecurityDiagnostics
{
    public function __construct(
        private TwoFactorStatusInterface $twoFactor,
        #[Autowire(param: 'app.security.account_lock.enabled')]
        private bool $accountLockEnabled,
    ) {
    }

    /**
     * @return list<DiagnosticItem>
     */
    public function items(): array
    {
        $reason = $this->twoFactor->unavailableReason();

        return [
            $this->twoFactorItem($reason),
            $this->obligationItem(!$reason instanceof TwoFactorUnavailableReason),
            new DiagnosticItem(
                $this->message('label.security.account_lock'),
                $this->message($this->accountLockEnabled ? 'value.on' : 'value.off'),
                DiagnosticStatus::Info,
            ),
        ];
    }

    private function twoFactorItem(?TwoFactorUnavailableReason $reason): DiagnosticItem
    {
        $label = $this->message('label.security.two_factor');
        if (!$reason instanceof TwoFactorUnavailableReason) {
            return new DiagnosticItem($label, $this->message('value.available'), DiagnosticStatus::Ok);
        }

        // The demo environment shares its accounts, so two-factor authentication is off there on purpose (ADR 023).
        return new DiagnosticItem(
            $label,
            $this->message('value.two_factor_unavailable.'.$reason->value),
            TwoFactorUnavailableReason::DemoMode === $reason ? DiagnosticStatus::Info : DiagnosticStatus::Warning,
        );
    }

    private function obligationItem(bool $twoFactorAvailable): DiagnosticItem
    {
        $label = $this->message('label.security.two_factor_required_for_admins');
        if (!$this->twoFactor->isRequiredForAdminsConfigured()) {
            return new DiagnosticItem($label, $this->message('value.off'), DiagnosticStatus::Info);
        }

        return $twoFactorAvailable
            ? new DiagnosticItem($label, $this->message('value.on'), DiagnosticStatus::Info)
            : new DiagnosticItem($label, $this->message('value.on_without_effect'), DiagnosticStatus::Warning);
    }

    private function message(string $key): TranslatableMessage
    {
        return new TranslatableMessage('diagnostics.'.$key, [], 'admin');
    }
}
