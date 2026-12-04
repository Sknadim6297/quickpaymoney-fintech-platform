<?php

namespace App\Console\Commands;

use App\Models\Deposit;
use App\Models\ExchangeRequest;
use App\Models\ReferralCommission;
use App\Models\ReferralQualification;
use App\Models\User;
use App\Services\ReferralCommissionService;
use App\Support\Decimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReferralReconcileCommand extends Command
{
    protected $signature = 'referral:reconcile
        {--customer-id= : Sponsor/beneficiary customer ID to reconcile}
        {--dry-run : Display proposed actions without modifying the database}
        {--apply : Explicitly apply proposed reconciliation actions}';

    protected $description = 'Read or reconcile referral earnings; V2 applies no historical financial writes';

    public function handle(ReferralCommissionService $referralCommissions): int
    {
        $customerId = trim((string) $this->option('customer-id'));
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run');

        if (! $customerId) {
            $this->error('Specify --customer-id=SPONSOR_CUSTOMER_ID.');
            return self::FAILURE;
        }
        if ($apply && $dryRun) {
            $this->error('Use either --dry-run or --apply, not both.');
            return self::FAILURE;
        }
        if ($apply && (bool) config('referral.commission_v2_enabled', false)) {
            $this->error('Referral Commission V2 reconciliation is read-only. Historical sells cannot be applied automatically.');
            return self::FAILURE;
        }
        if (! $apply) {
            $dryRun = true;
        }

        $sponsor = User::query()->where('customer_id', $customerId)->where('role', 'user')->first();
        if (! $sponsor) {
            $this->error("Sponsor customer {$customerId} was not found.");
            return self::FAILURE;
        }

        $this->info('Sponsor: '.$sponsor->customer_id.' (User '.$sponsor->id.')');
        $this->line($dryRun ? 'Mode: dry-run' : 'Mode: APPLY');

        $referrals = User::query()
            ->where('referred_by_user_id', $sponsor->id)
            ->where('role', 'user')
            ->orderBy('id')
            ->get();

        foreach ($referrals as $member) {
            $deposits = Deposit::query()
                ->where('user_id', $member->id)
                ->where('status', 'approved')
                ->where('is_demo', false)
                ->whereHas('ledgerEntries', fn ($ledger) => $ledger
                    ->where('entry_type', 'credit')
                    ->whereColumn('balance_ledger_entries.deposit_id', 'deposits.id'))
                ->orderBy('reviewed_at')
                ->orderBy('id')
                ->get(['id', 'amount', 'reviewed_at']);

            $depositTotal = '0.00000000';
            $triggeringDeposit = null;
            foreach ($deposits as $deposit) {
                $depositTotal = Decimal::add($depositTotal, (string) $deposit->amount, 8);
                if ($triggeringDeposit === null
                    && Decimal::compare($depositTotal, ReferralCommissionService::REFERRAL_EARNING_THRESHOLD_USDT, 8) >= 0) {
                    $triggeringDeposit = $deposit;
                }
            }

            $sellVolume = $this->sumUsdt($member);

            $qualification = ReferralQualification::query()->where('qualified_user_id', $member->id)->first();
            $commissions = $qualification
                ? ReferralCommission::query()->where('referral_qualification_id', $qualification->id)->get()
                : collect();

            $this->line('');
            $this->line('Referral member: '.$member->customer_id.' (User '.$member->id.')');
            $this->line('Approved genuine deposit total: '.rtrim(rtrim($depositTotal, '0'), '.').' USDT');
            $this->line('Eligible completed exchange volume: '.$this->formatUsdt($sellVolume).' USDT');
            $remaining = Decimal::compare($sellVolume, ReferralCommissionService::REFERRAL_WITHDRAWAL_THRESHOLD_USDT, 8) >= 0
                ? '0.00000000'
                : Decimal::subtract(ReferralCommissionService::REFERRAL_WITHDRAWAL_THRESHOLD_USDT, $sellVolume, 8);
            $this->line('Remaining withdrawal unlock volume: '.$this->formatUsdt($remaining).' USDT');

            $qualified = Decimal::compare($depositTotal, ReferralCommissionService::REFERRAL_EARNING_THRESHOLD_USDT, 8) >= 0;
            if (! $qualified) {
                $this->line('Earning: not qualified');
                continue;
            }

            $this->line('Earning: qualified; triggering deposit: '.($triggeringDeposit?->deposit_id ?? 'existing record'));
            $locked = $commissions->where('status', 'locked')->sum(fn ($commission): string => (string) $commission->amount);
            $available = $commissions->where('status', 'credited')->sum(fn ($commission): string => (string) $commission->amount);
            $this->line('Existing earned/locked/available: '
                .count($commissions).' / '.number_format((float) $locked, 2).' / '.number_format((float) $available, 2).' INR');

            if ($apply && $triggeringDeposit && ! $qualification) {
                DB::transaction(fn () => $referralCommissions->processApprovedDeposit($triggeringDeposit->fresh()));
                $qualification = ReferralQualification::query()->where('qualified_user_id', $member->id)->first();
                $commissions = $qualification
                    ? ReferralCommission::query()->where('referral_qualification_id', $qualification->id)->get()
                    : collect();
                $this->line('Applied: qualifying record and configured locked commissions created.');
            } elseif ($apply && $qualification && $qualification->qualifying_deposit_id && Decimal::compare($sellVolume, ReferralCommissionService::REFERRAL_WITHDRAWAL_THRESHOLD_USDT, 8) >= 0) {
                DB::transaction(function () use ($referralCommissions, $member, $qualification): void {
                    $sales = ExchangeRequest::query()
                        ->completedSell()
                        ->where('user_id', $member->id)
                        ->whereNotNull('referral_eligible_at')
                        ->orderBy('completed_at')
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get(['id', 'completed_at']);
                    $cumulative = '0.00000000';
                    foreach ($sales as $sale) {
                        $cumulative = Decimal::add($cumulative, (string) $sale->usdt_amount, 8);
                        if (Decimal::compare($cumulative, ReferralCommissionService::REFERRAL_WITHDRAWAL_THRESHOLD_USDT, 8) >= 0) {
                            $referralCommissions->processCompletedSell($sale->fresh());
                            return;
                        }
                    }
                });
                $this->line('Applied: withdrawal threshold unlock evaluated.');
            } else {
                $this->line('Proposed: no duplicate financial action.');
            }
        }

        return self::SUCCESS;
    }

    private function sumUsdt(User $member): string
    {
        $total = '0.00000000';
        foreach (ExchangeRequest::query()
            ->completedSell()
            ->where('user_id', $member->id)
            ->whereNotNull('referral_eligible_at')
            ->orderBy('completed_at')
            ->orderBy('id')
            ->get(['usdt_amount']) as $exchange) {
            $total = Decimal::add($total, (string) $exchange->usdt_amount, 8);
        }
        return $total;
    }

    private function formatUsdt(string $amount): string
    {
        return rtrim(rtrim($amount, '0'), '.');
    }
}
