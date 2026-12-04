<?php

namespace App\Services;

use App\Models\ExchangeRate;
use App\Models\BalanceLedgerEntry;
use App\Models\Deposit;
use App\Models\InrLedgerEntry;
use App\Models\ReferralCommission;
use App\Models\ReferralCommissionLevel;
use App\Models\ReferralMemberSellProgress;
use App\Models\ReferralQualification;
use App\Models\ReferralSellAccrual;
use App\Models\ExchangeRequest;
use App\Models\User;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class ReferralCommissionService
{
    public const QUALIFICATION_THRESHOLD_USDT = '500.00000000';
    public const REFERRAL_EARNING_THRESHOLD_USDT = '50.00000000';
    public const REFERRAL_WITHDRAWAL_THRESHOLD_USDT = '500.00000000';
    public const REFERRAL_V2_EARNING_THRESHOLD_USDT = '100.00000000';
    public const REFERRAL_V2_POLICY_VERSION = 'v2-proportional-sell';

    public function activeBaseRate(): ?string
    {
        $rate = ExchangeRate::query()
            ->where('plan_key', 'base')
            ->where('pair', 'USDT_INR')
            ->where('is_active', true)
            ->lockForUpdate()
            ->value('rate');

        if ($rate === null || Decimal::compare((string) $rate, '0.00000000', 8) <= 0) {
            return null;
        }

        return (string) $rate;
    }

    /**
     * Sponsor/beneficiary referral earnings and withdrawal-unlock progress for wallet/dashboard UI.
     *
     * Locked commissions never modify spendable INR (`users.inr_balance`). Unlock progress is based on
     * eligible completed sell volume of referred members who currently hold locked commissions for this user.
     *
     * @return array{
     *     total_earned: string,
     *     locked_commission: string,
     *     available_commission: string,
     *     unlock_threshold_usdt: string,
     *     unlock_progress_usdt: string,
     *     unlock_remaining_usdt: string,
     *     unlock_progress_percent: int,
     *     has_locked_commission: bool
     * }
     */
    public function beneficiaryEarningsSummary(User $beneficiary): array
    {
        $totalEarned = $this->formatInrTotal($beneficiary->referralCommissions()
            ->whereIn('status', ['locked', 'credited', 'pending'])
            ->selectRaw('COALESCE(SUM(amount), 0) as total_earned')
            ->value('total_earned'));
        $lockedCommission = $this->formatInrTotal($beneficiary->referralCommissions()
            ->where('status', 'locked')
            ->selectRaw('COALESCE(SUM(amount), 0) as total_locked')
            ->value('total_locked'));
        $availableCommission = $this->formatInrTotal($beneficiary->referralCommissions()
            ->where('status', 'credited')
            ->selectRaw('COALESCE(SUM(amount), 0) as total_available')
            ->value('total_available'));

        $threshold = self::REFERRAL_WITHDRAWAL_THRESHOLD_USDT;
        $lockingMemberIds = $beneficiary->referralCommissions()
            ->where('status', 'locked')
            ->distinct()
            ->pluck('qualified_user_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        $progressUsdt = '0.00000000';
        if ($lockingMemberIds !== []) {
            $eligibleVolumes = ExchangeRequest::query()
                ->completedSell()
                ->whereIn('user_id', $lockingMemberIds)
                ->whereNotNull('referral_eligible_at')
                ->groupBy('user_id')
                ->selectRaw('user_id')
                ->selectRaw('COALESCE(SUM(usdt_amount), 0) as eligible_sell_volume')
                ->pluck('eligible_sell_volume', 'user_id');

            foreach ($lockingMemberIds as $memberId) {
                $memberVolume = $this->formatUsdtTotal($eligibleVolumes[$memberId] ?? '0');
                if (Decimal::compare($memberVolume, $progressUsdt, 8) > 0) {
                    $progressUsdt = $memberVolume;
                }
            }
        } elseif (Decimal::compare($availableCommission, '0.00', 2) > 0) {
            $progressUsdt = $threshold;
        }

        $progressUsdt = $this->formatUsdtTotal($progressUsdt);
        if (Decimal::compare($progressUsdt, $threshold, 8) >= 0) {
            $progressUsdt = $threshold;
            $remainingUsdt = '0.00000000';
            $percent = 100;
        } else {
            $remainingUsdt = Decimal::subtract($threshold, $progressUsdt, 8);
            $percent = (int) round((float) Decimal::divideToScale($progressUsdt, $threshold, 8, 8, 8) * 100);
        }

        return [
            'total_earned' => $totalEarned,
            'locked_commission' => $lockedCommission,
            'available_commission' => $availableCommission,
            'unlock_threshold_usdt' => $threshold,
            'unlock_progress_usdt' => $progressUsdt,
            'unlock_remaining_usdt' => $remainingUsdt,
            'unlock_progress_percent' => max(0, min(100, $percent)),
            'has_locked_commission' => Decimal::compare($lockedCommission, '0.00', 2) > 0,
        ];
    }

    public function processCompletedSell(ExchangeRequest $exchange): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Referral qualification must run inside the sell conversion transaction.');
        }

        if ($exchange->status !== 'completed'
            || $exchange->completed_at === null
            || $exchange->referral_eligible_at === null
            || $exchange->available_usd_before === null
            || Decimal::compare((string) $exchange->usdt_amount, '0.00000000', 8) <= 0) {
            return;
        }

        if ((bool) config('referral.commission_v2_enabled', false)) {
            $this->processV2CompletedSell($exchange);
        } else {
            $this->processLegacyCompletedSellUnlock($exchange);
        }
    }

    private function processV2CompletedSell(ExchangeRequest $exchange): void
    {
        $lockedExchange = ExchangeRequest::query()
            ->completedSell()
            ->whereKey($exchange->id)
            ->lockForUpdate()
            ->firstOrFail();

        $qualifiedUser = User::query()->whereKey($lockedExchange->user_id)->lockForUpdate()->firstOrFail();
        if ($qualifiedUser->referred_by_user_id === null) {
            return;
        }

        $progress = ReferralMemberSellProgress::query()
            ->where('qualified_user_id', $qualifiedUser->id)
            ->lockForUpdate()
            ->first();

        if ($progress === null) {
            $progress = ReferralMemberSellProgress::query()->create([
                'qualified_user_id' => $qualifiedUser->id,
                'cumulative_eligible_sell_usdt' => '0.00000000',
                'earning_threshold_usdt' => self::REFERRAL_V2_EARNING_THRESHOLD_USDT,
                'entitled_inr_by_level' => [],
                'withdrawal_threshold_usdt' => self::REFERRAL_WITHDRAWAL_THRESHOLD_USDT,
            ]);
            $progress = ReferralMemberSellProgress::query()->whereKey($progress->id)->lockForUpdate()->firstOrFail();
        }

        $sellVolume = (string) $lockedExchange->usdt_amount;
        $cumulative = Decimal::add((string) $progress->cumulative_eligible_sell_usdt, $sellVolume, 8);

        if ($progress->qualified_at === null
            && Decimal::compare($cumulative, self::REFERRAL_V2_EARNING_THRESHOLD_USDT, 8) >= 0) {
            $progress->qualified_at = $lockedExchange->completed_at;
        }

        $progress->cumulative_eligible_sell_usdt = $cumulative;

        $entitledByLevel = is_array($progress->entitled_inr_by_level)
            ? $progress->entitled_inr_by_level
            : [];

        $levels = ReferralCommissionLevel::query()->orderBy('level')->lockForUpdate()->get()->keyBy('level');
        $visited = [(int) $qualifiedUser->id => true];
        $uplineId = $qualifiedUser->referred_by_user_id;

        for ($levelNumber = 1; $levelNumber <= 3 && $uplineId !== null; $levelNumber++) {
            $uplineId = (int) $uplineId;
            if (isset($visited[$uplineId])) {
                break;
            }
            $visited[$uplineId] = true;

            $beneficiary = User::query()->whereKey($uplineId)->lockForUpdate()->first();
            if ($beneficiary === null) {
                break;
            }

            $level = $levels->get($levelNumber);
            if ($level?->is_active
                && $beneficiary->role === 'user'
                && $beneficiary->account_status === 'active'
                && Decimal::compare($cumulative, self::REFERRAL_V2_EARNING_THRESHOLD_USDT, 8) >= 0) {
                $configuredAmount = (string) $level->amount;
                $perUsdt = Decimal::divideToScale($configuredAmount, '1000.00000000', 2, 8, 8);
                $newEntitlement = Decimal::multiplyToCents($cumulative, $perUsdt);
                $previousEntitlement = (string) ($entitledByLevel[(string) $levelNumber] ?? '0.00');
                $incremental = Decimal::compare($newEntitlement, $previousEntitlement, 2) > 0
                    ? Decimal::subtract($newEntitlement, $previousEntitlement, 2)
                    : '0.00';

                if (Decimal::compare($incremental, '0.00', 2) > 0) {
                    $this->createV2LockedAccrual(
                        $progress,
                        $lockedExchange,
                        $beneficiary,
                        $qualifiedUser,
                        $level,
                        $cumulative,
                        $sellVolume,
                        $configuredAmount,
                        $perUsdt,
                        $incremental,
                    );
                }

                $entitledByLevel[(string) $levelNumber] = $newEntitlement;
            }

            $uplineId = $beneficiary->referred_by_user_id;
        }

        $progress->entitled_inr_by_level = $entitledByLevel;
        $progress->save();

        if (Decimal::compare($cumulative, self::REFERRAL_WITHDRAWAL_THRESHOLD_USDT, 8) >= 0) {
            $v2Qualification = ReferralQualification::query()
                ->where('qualified_user_id', $qualifiedUser->id)
                ->where('policy_version', self::REFERRAL_V2_POLICY_VERSION)
                ->lockForUpdate()
                ->first();
            if ($v2Qualification !== null
                && $v2Qualification->qualifying_deposit_id === null) {
                if ($v2Qualification->unlocked_at === null) {
                    $this->unlockCommissions(
                        $qualifiedUser,
                        $v2Qualification,
                        (int) $lockedExchange->id,
                        $lockedExchange->completed_at,
                    );
                } else {
                    $this->creditV2LockedCommissions(
                        $v2Qualification,
                        (int) $lockedExchange->id,
                        $lockedExchange->completed_at,
                    );
                }
            }
        }

        $this->processLegacyCompletedSellUnlock($lockedExchange);
    }

    private function processLegacyCompletedSellUnlock(ExchangeRequest $exchange): void
    {
        $qualifiedUser = User::query()
            ->whereKey($exchange->user_id)
            ->lockForUpdate()
            ->firstOrFail();
        $qualification = ReferralQualification::query()
            ->where('qualified_user_id', $qualifiedUser->id)
            ->whereNotNull('qualifying_deposit_id')
            ->where('policy_version', '!=', self::REFERRAL_V2_POLICY_VERSION)
            ->lockForUpdate()
            ->first();
        if ($qualification === null || $qualification->unlocked_at !== null) {
            return;
        }

        $sales = ExchangeRequest::query()
            ->completedSell()
            ->where('user_id', $qualifiedUser->id)
            ->whereNotNull('referral_eligible_at')
            ->orderBy('completed_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'usdt_amount', 'completed_at']);

        $cumulative = '0.00000000';
        foreach ($sales as $completedSell) {
            $cumulative = Decimal::add($cumulative, (string) $completedSell->usdt_amount, 8);
            if (Decimal::compare($cumulative, self::REFERRAL_WITHDRAWAL_THRESHOLD_USDT, 8) >= 0) {
                $this->unlockCommissions($qualifiedUser, $qualification, (int) $completedSell->id, $completedSell->completed_at);
                return;
            }
        }
    }

    public function processApprovedDeposit(Deposit $deposit): void
    {
        if ((bool) config('referral.commission_v2_enabled', false)) {
            return;
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Referral earning must run inside the deposit approval transaction.');
        }

        if ($deposit->status !== 'approved'
            || $deposit->is_demo
            || ! BalanceLedgerEntry::query()->where('deposit_id', $deposit->id)->where('entry_type', 'credit')->exists()) {
            return;
        }

        $lockedDeposit = Deposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
        $qualifiedUser = User::query()->whereKey($lockedDeposit->user_id)->lockForUpdate()->firstOrFail();
        if ($qualifiedUser->referred_by_user_id === null) {
            return;
        }
        if (ReferralQualification::query()->where('qualified_user_id', $qualifiedUser->id)->where('policy_version', '!=', self::REFERRAL_V2_POLICY_VERSION)->lockForUpdate()->exists()) {
            return;
        }

        $depositIds = Deposit::query()
            ->where('user_id', $qualifiedUser->id)
            ->where('status', 'approved')
            ->where('is_demo', false)
            ->whereHas('ledgerEntries', fn ($ledger) => $ledger
                ->where('entry_type', 'credit')
                ->whereColumn('balance_ledger_entries.deposit_id', 'deposits.id'))
            ->orderBy('reviewed_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'amount', 'reviewed_at']);

        $cumulative = '0.00000000';
        $triggeringDepositId = null;
        $qualifiedAt = null;
        foreach ($depositIds as $approvedDeposit) {
            $cumulative = Decimal::add($cumulative, (string) $approvedDeposit->amount, 8);
            if (Decimal::compare($cumulative, self::REFERRAL_EARNING_THRESHOLD_USDT, 8) >= 0) {
                $triggeringDepositId = (int) $approvedDeposit->id;
                $qualifiedAt = $approvedDeposit->reviewed_at ?? now();
                break;
            }
        }

        if ($triggeringDepositId === null || $qualifiedAt === null) {
            return;
        }

        $qualification = ReferralQualification::query()->create([
            'qualified_user_id' => $qualifiedUser->id,
            'policy_version' => 'legacy-deposit',
            'qualifying_deposit_id' => $triggeringDepositId,
            'cumulative_usdt_equivalent' => $cumulative,
            'threshold_usdt' => self::REFERRAL_EARNING_THRESHOLD_USDT,
            'earning_threshold_usdt' => self::REFERRAL_EARNING_THRESHOLD_USDT,
            'withdrawal_threshold_usdt' => self::REFERRAL_WITHDRAWAL_THRESHOLD_USDT,
            'qualified_at' => $qualifiedAt,
        ]);

        $levels = ReferralCommissionLevel::query()->orderBy('level')->lockForUpdate()->get()->keyBy('level');
        $this->createLockedUplineCommissions(
            $qualifiedUser,
            $qualification,
            $levels,
            $triggeringDepositId,
            $qualifiedAt,
        );

        $this->unlockIfWithdrawalThresholdAlreadyReached($qualifiedUser, $qualification);
    }

    /**
     * @param  Collection<int, ReferralCommissionLevel>  $levels
     */
    private function createLockedUplineCommissions(
        User $qualifiedUser,
        ReferralQualification $qualification,
        Collection $levels,
        int $triggeringDepositId,
        CarbonInterface $qualifiedAt,
    ): void {
        $visited = [(int) $qualifiedUser->id => true];
        $uplineId = $qualifiedUser->referred_by_user_id;

        $maxLevel = (int) $levels->keys()->max();
        for ($levelNumber = 1; $levelNumber <= $maxLevel && $uplineId !== null; $levelNumber++) {
            $uplineId = (int) $uplineId;
            if (isset($visited[$uplineId])) {
                break;
            }
            $visited[$uplineId] = true;

            $upline = User::query()->whereKey($uplineId)->lockForUpdate()->first();
            if ($upline === null) {
                break;
            }

            $level = $levels->get($levelNumber);
            if ($level?->is_active && $upline->role === 'user' && $upline->account_status === 'active') {
                $this->createLockedCommission(
                    $qualification,
                    $upline,
                    $qualifiedUser,
                    $level,
                    $triggeringDepositId,
                    $qualifiedAt,
                );
            }

            $uplineId = $upline->referred_by_user_id;
        }
    }

    private function createLockedCommission(
        ReferralQualification $qualification,
        User $beneficiary,
        User $qualifiedUser,
        ReferralCommissionLevel $level,
        int $triggeringDepositId,
        CarbonInterface $qualifiedAt,
    ): void {
        $amount = (string) $level->amount;
        if (Decimal::compare($amount, '0.00', 2) <= 0) {
            return;
        }

        ReferralCommission::query()->create([
            'referral_qualification_id' => $qualification->id,
            'referral_commission_level_id' => $level->id,
            'beneficiary_user_id' => $beneficiary->id,
            'qualified_user_id' => $qualifiedUser->id,
            'level' => $level->level,
            'amount' => $amount,
            'configuration_snapshot' => [
                'level' => $level->level,
                'amount' => $amount,
                'active' => $level->is_active,
                'updated_at' => $level->updated_at?->toISOString(),
            ],
            'triggering_deposit_id' => $triggeringDepositId,
            'status' => 'locked',
            'qualified_at' => $qualifiedAt,
            'locked_at' => now(),
        ]);
    }

    private function createV2LockedAccrual(
        ReferralMemberSellProgress $progress,
        ExchangeRequest $exchange,
        User $beneficiary,
        User $qualifiedUser,
        ReferralCommissionLevel $level,
        string $cumulative,
        string $eligibleSell,
        string $configuredAmount,
        string $perUsdt,
        string $incremental,
    ): void {
        $accrualExists = ReferralSellAccrual::query()
            ->where('triggering_exchange_request_id', $exchange->id)
            ->where('qualified_user_id', $qualifiedUser->id)
            ->where('beneficiary_user_id', $beneficiary->id)
            ->where('level', $level->level)
            ->exists();
        if ($accrualExists) {
            return;
        }

        $qualification = ReferralQualification::query()
            ->where('qualified_user_id', $qualifiedUser->id)
            ->where('policy_version', self::REFERRAL_V2_POLICY_VERSION)
            ->lockForUpdate()
            ->first();
        if ($qualification === null) {
            $qualification = ReferralQualification::query()->create([
                'qualified_user_id' => $qualifiedUser->id,
                'policy_version' => self::REFERRAL_V2_POLICY_VERSION,
                'qualifying_exchange_request_id' => $exchange->id,
                'cumulative_usdt_equivalent' => Decimal::compare($cumulative, self::REFERRAL_V2_EARNING_THRESHOLD_USDT, 8) >= 0
                    ? $cumulative
                    : self::REFERRAL_V2_EARNING_THRESHOLD_USDT,
                'threshold_usdt' => self::REFERRAL_V2_EARNING_THRESHOLD_USDT,
                'earning_threshold_usdt' => self::REFERRAL_V2_EARNING_THRESHOLD_USDT,
                'withdrawal_threshold_usdt' => self::REFERRAL_WITHDRAWAL_THRESHOLD_USDT,
                'qualified_at' => $exchange->completed_at,
            ]);
        }

        $commission = ReferralCommission::query()->create([
            'referral_qualification_id' => $qualification->id,
            'referral_commission_level_id' => $level->id,
            'beneficiary_user_id' => $beneficiary->id,
            'qualified_user_id' => $qualifiedUser->id,
            'level' => $level->level,
            'amount' => $incremental,
            'configuration_snapshot' => [
                'policy_version' => self::REFERRAL_V2_POLICY_VERSION,
                'level' => $level->level,
                'amount_per_1000_usdt' => $configuredAmount,
                'rate_per_usdt' => $perUsdt,
                'active' => $level->is_active,
                'updated_at' => $level->updated_at?->toISOString(),
            ],
            'policy_version' => self::REFERRAL_V2_POLICY_VERSION,
            'eligible_sell_usdt' => $eligibleSell,
            'cumulative_eligible_sell_usdt' => $cumulative,
            'configured_amount_per_1000_usdt' => $configuredAmount,
            'configured_rate_per_usdt' => $perUsdt,
            'triggering_exchange_request_id' => $exchange->id,
            'status' => 'locked',
            'qualified_at' => $exchange->completed_at,
            'locked_at' => now(),
        ]);

        ReferralSellAccrual::query()->create([
            'triggering_exchange_request_id' => $exchange->id,
            'qualified_user_id' => $qualifiedUser->id,
            'beneficiary_user_id' => $beneficiary->id,
            'level' => $level->level,
            'referral_commission_id' => $commission->id,
            'eligible_sell_usdt' => $eligibleSell,
            'cumulative_sell_usdt' => $cumulative,
            'configured_amount_per_1000_usdt' => $configuredAmount,
            'configured_rate_per_usdt' => $perUsdt,
            'incremental_amount_inr' => $incremental,
            'policy_version' => self::REFERRAL_V2_POLICY_VERSION,
        ]);
    }

    private function unlockIfWithdrawalThresholdAlreadyReached(
        User $qualifiedUser,
        ReferralQualification $qualification,
    ): void {
        $sales = ExchangeRequest::query()
            ->completedSell()
            ->where('user_id', $qualifiedUser->id)
            ->whereNotNull('referral_eligible_at')
            ->orderBy('completed_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'usdt_amount', 'completed_at']);

        $cumulative = '0.00000000';
        foreach ($sales as $completedSell) {
            $cumulative = Decimal::add($cumulative, (string) $completedSell->usdt_amount, 8);
            if (Decimal::compare($cumulative, self::REFERRAL_WITHDRAWAL_THRESHOLD_USDT, 8) >= 0) {
                $this->unlockCommissions(
                    $qualifiedUser,
                    $qualification,
                    (int) $completedSell->id,
                    $completedSell->completed_at,
                );
                return;
            }
        }
    }

    private function formatInrTotal(mixed $amount): string
    {
        return $this->formatScaledTotal($amount, 2);
    }

    private function formatUsdtTotal(mixed $amount): string
    {
        return $this->formatScaledTotal($amount, 8);
    }

    private function formatScaledTotal(mixed $amount, int $scale): string
    {
        $value = is_numeric($amount) ? (string) $amount : '0';
        if (! str_contains($value, '.')) {
            return $value.'.'.str_repeat('0', $scale);
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return $whole.'.'.str_pad(substr($fraction, 0, $scale), $scale, '0');
    }

    private function creditV2LockedCommissions(
        ReferralQualification $qualification,
        int $triggeringExchangeId,
        CarbonInterface $creditedAt,
    ): void {
        $commissions = ReferralCommission::query()
            ->where('referral_qualification_id', $qualification->id)
            ->where('policy_version', self::REFERRAL_V2_POLICY_VERSION)
            ->where('status', 'locked')
            ->lockForUpdate()
            ->get();

        foreach ($commissions as $commission) {
            if ($commission->ledger_entry_id !== null) {
                continue;
            }

            $beneficiary = User::query()->whereKey($commission->beneficiary_user_id)->lockForUpdate()->firstOrFail();
            $amount = (string) $commission->amount;

            $ledgerEntry = InrLedgerEntry::query()->create([
                'user_id' => $beneficiary->id,
                'actor_user_id' => null,
                'source_type' => 'referral_commission',
                'source_id' => $commission->id,
                'entry_type' => 'credit',
                'amount' => $amount,
            ]);

            $beneficiary->forceFill([
                'inr_balance' => Decimal::add((string) $beneficiary->inr_balance, $amount, 2),
            ])->save();

            $commission->forceFill([
                'ledger_entry_id' => $ledgerEntry->id,
                'triggering_exchange_request_id' => $commission->triggering_exchange_request_id,
                'status' => 'credited',
                'credited_at' => $creditedAt,
                'unlocked_at' => $creditedAt,
            ])->save();
        }
    }

    private function unlockCommissions(
        User $qualifiedUser,
        ReferralQualification $qualification,
        int $triggeringExchangeId,
        CarbonInterface $unlockedAt,
    ): void {
        $lockedQualification = ReferralQualification::query()
            ->whereKey($qualification->id)
            ->lockForUpdate()
            ->firstOrFail();
        if ($lockedQualification->unlocked_at !== null) {
            return;
        }

        $lockedQualification->forceFill([
            'unlock_exchange_request_id' => $triggeringExchangeId,
            'unlocked_at' => $unlockedAt,
        ])->save();

        $commissions = ReferralCommission::query()
            ->where('referral_qualification_id', $lockedQualification->id)
            ->where('status', 'locked')
            ->lockForUpdate()
            ->get();

        foreach ($commissions as $commission) {
            if ($commission->ledger_entry_id !== null) {
                continue;
            }

            $beneficiary = User::query()->whereKey($commission->beneficiary_user_id)->lockForUpdate()->firstOrFail();
            $amount = (string) $commission->amount;

            $ledgerEntry = InrLedgerEntry::query()->create([
                'user_id' => $beneficiary->id,
                'actor_user_id' => null,
                'source_type' => 'referral_commission',
                'source_id' => $commission->id,
                'entry_type' => 'credit',
                'amount' => $amount,
            ]);

            $beneficiary->forceFill([
                'inr_balance' => Decimal::add((string) $beneficiary->inr_balance, $amount, 2),
            ])->save();

            $commission->forceFill([
                'ledger_entry_id' => $ledgerEntry->id,
                'triggering_exchange_request_id' => $commission->triggering_exchange_request_id ?? $triggeringExchangeId,
                'status' => 'credited',
                'credited_at' => $unlockedAt,
                'unlocked_at' => $unlockedAt,
            ])->save();
        }
    }
}
