<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\Application\Diagnostics;

use App\Admin\Application\Diagnostics\DiagnosticItem;
use App\Admin\Application\Diagnostics\DiagnosticStatus;
use App\Admin\Application\Diagnostics\SecurityDiagnostics;
use App\User\Application\Contract\TwoFactorStatusInterface;
use App\User\Domain\Enum\TwoFactorUnavailableReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

#[CoversClass(SecurityDiagnostics::class)]
final class SecurityDiagnosticsTest extends TestCase
{
    /**
     * @return iterable<string, array{?TwoFactorUnavailableReason, string, DiagnosticStatus}>
     */
    public static function twoFactor(): iterable
    {
        yield 'available' => [null, 'diagnostics.value.available', DiagnosticStatus::Ok];
        yield 'key missing or invalid' => [TwoFactorUnavailableReason::MissingKey, 'diagnostics.value.two_factor_unavailable.missing_key', DiagnosticStatus::Warning];
        yield 'sodium missing' => [TwoFactorUnavailableReason::MissingSodium, 'diagnostics.value.two_factor_unavailable.missing_sodium', DiagnosticStatus::Warning];
        // Off on purpose in the demo environment, whose accounts are shared.
        yield 'demo environment' => [TwoFactorUnavailableReason::DemoMode, 'diagnostics.value.two_factor_unavailable.demo_mode', DiagnosticStatus::Info];
    }

    #[DataProvider('twoFactor')]
    public function testTwoFactorLineNamesTheReasonAndRatesIt(?TwoFactorUnavailableReason $reason, string $value, DiagnosticStatus $status): void
    {
        $item = $this->items($reason, false, false)[0];

        self::assertSame([$value, $status], [$this->key($item->value), $item->status]);
    }

    /**
     * @return iterable<string, array{?TwoFactorUnavailableReason, bool, string, DiagnosticStatus}>
     */
    public static function obligation(): iterable
    {
        yield 'on and available' => [null, true, 'diagnostics.value.on', DiagnosticStatus::Info];
        yield 'off' => [null, false, 'diagnostics.value.off', DiagnosticStatus::Info];
        yield 'on without a key' => [TwoFactorUnavailableReason::MissingKey, true, 'diagnostics.value.on_without_effect', DiagnosticStatus::Warning];
        yield 'off without a key' => [TwoFactorUnavailableReason::MissingKey, false, 'diagnostics.value.off', DiagnosticStatus::Info];
    }

    #[DataProvider('obligation')]
    public function testObligationLineWarnsWhenItHasNoEffect(?TwoFactorUnavailableReason $reason, bool $required, string $value, DiagnosticStatus $status): void
    {
        $item = $this->items($reason, $required, false)[1];

        self::assertSame([$value, $status], [$this->key($item->value), $item->status]);
    }

    public function testAccountLockLineShowsWhetherItIsOn(): void
    {
        self::assertSame('diagnostics.value.on', $this->key($this->items(null, true, true)[2]->value));
        self::assertSame('diagnostics.value.off', $this->key($this->items(null, true, false)[2]->value));
        self::assertSame(DiagnosticStatus::Info, $this->items(null, true, false)[2]->status);
    }

    public function testLinesAreTwoFactorObligationAndAccountLock(): void
    {
        $labels = array_map(fn (DiagnosticItem $item): string => $this->key($item->label), $this->items(null, true, false));

        self::assertSame([
            'diagnostics.label.security.two_factor',
            'diagnostics.label.security.two_factor_required_for_admins',
            'diagnostics.label.security.account_lock',
        ], $labels);
    }

    /**
     * @return list<DiagnosticItem>
     */
    private function items(?TwoFactorUnavailableReason $reason, bool $requiredForAdmins, bool $accountLock): array
    {
        $status = new readonly class($reason, $requiredForAdmins) implements TwoFactorStatusInterface {
            public function __construct(private ?TwoFactorUnavailableReason $reason, private bool $required)
            {
            }

            #[\Override]
            public function unavailableReason(): ?TwoFactorUnavailableReason
            {
                return $this->reason;
            }

            #[\Override]
            public function isRequiredForAdminsConfigured(): bool
            {
                return $this->required;
            }
        };

        return new SecurityDiagnostics($status, $accountLock)->items();
    }

    private function key(string|TranslatableMessage $text): string
    {
        return $text instanceof TranslatableMessage ? $text->getMessage() : $text;
    }
}
