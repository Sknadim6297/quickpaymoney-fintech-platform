<?php

namespace Tests\Feature;

use App\Models\BalanceLedgerEntry;
use App\Models\Deposit;
use App\Models\ExchangeRequest;
use App\Models\InrLedgerEntry;
use App\Models\ReferralCommission;
use App\Models\ReferralQualification;
use App\Models\User;
use App\Services\ReferralCommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReferralDepositEarningTest extends TestCase
{
    use RefreshDatabase;

    public function test_49_usdt_real_approved_deposit_does_not_earn(): void
    {
        [$sponsor, $member] = $this->chain();
        $deposit = $this->approvedDeposit($member, '49.00000000');

        $this->processDeposit($deposit);

        $this->assertSame(0, ReferralQualification::query()->count());
        $this->assertSame(0, ReferralCommission::query()->count());
        $this->assertSame('0.00', $sponsor->fresh()->inr_balance);
    }

    public function test_exact_50_usdt_earns_locked_commissions(): void
    {
        [$levelOne, , , $member] = $this->fourLevelChain();
        $deposit = $this->approvedDeposit($member, '50.00000000');

        $this->processDeposit($deposit);

        $commission = ReferralCommission::query()->where('beneficiary_user_id', $levelOne->id)->sole();
        $this->assertSame('locked', $commission->status);
        $this->assertSame('0.00', $levelOne->fresh()->inr_balance);
        $this->assertNull($commission->ledger_entry_id);
        $this->assertSame('50.00000000', $commission->qualification->cumulative_usdt_equivalent);
    }

    public function test_cumulative_20_plus_30_earns_exactly_once(): void
    {
        [$levelOne, , , $member] = $this->fourLevelChain();

        $this->processDeposit($this->approvedDeposit($member, '20.00000000'));
        $this->processDeposit($this->approvedDeposit($member, '30.00000000'));
        $this->processDeposit($this->approvedDeposit($member, '30.00000000'));

        $this->assertSame(1, ReferralQualification::query()->where('qualified_user_id', $member->id)->count());
        $this->assertSame(1, ReferralCommission::query()->where('qualified_user_id', $member->id)->where('beneficiary_user_id', $levelOne->id)->count());
    }

    public function test_demo_and_pending_or_rejected_deposits_never_earn(): void
    {
        [, , , $member] = $this->fourLevelChain();

        $demo = $this->approvedDeposit($member, '500.00000000', true);
        $this->processDeposit($demo);

        $pending = $this->deposit($member, '500.00000000', 'pending');
        $rejected = $this->deposit($member, '500.00000000', 'rejected');
        $this->processDeposit($pending);
        $this->processDeposit($rejected);

        $this->assertSame(0, ReferralQualification::query()->count());
        $this->assertSame(0, ReferralCommission::query()->count());
    }

    public function test_repeated_deposit_processing_is_idempotent(): void
    {
        [, , , $member] = $this->fourLevelChain();
        $deposit = $this->approvedDeposit($member, '100.00000000');

        $this->processDeposit($deposit);
        $this->processDeposit($deposit->fresh());

        $this->assertSame(1, ReferralQualification::query()->where('qualified_user_id', $member->id)->count());
        $this->assertSame(3, ReferralCommission::query()->where('qualified_user_id', $member->id)->count());
    }

    public function test_inactive_level_creates_no_commission_and_hierarchy_is_preserved(): void
    {
        [$levelOne, $levelTwo, $levelThree, $member] = $this->fourLevelChain();
        \App\Models\ReferralCommissionLevel::query()->where('level', 2)->update(['is_active' => false]);

        $this->processDeposit($this->approvedDeposit($member, '100.00000000'));

        $this->assertSame([1, 3], ReferralCommission::query()->where('qualified_user_id', $member->id)->orderBy('level')->pluck('level')->all());
        $this->assertSame('1500.00', ReferralCommission::query()->where('beneficiary_user_id', $levelOne->id)->value('amount'));
        $this->assertSame('500.00', ReferralCommission::query()->where('beneficiary_user_id', $levelThree->id)->value('amount'));
        $this->assertSame(0, ReferralCommission::query()->where('beneficiary_user_id', $levelTwo->id)->count());
    }

    public function test_100_usdt_exchange_keeps_commission_locked_and_withdrawal_does_not_double_count(): void
    {
        [$levelOne, , , $member] = $this->fourLevelChain();
        $this->processDeposit($this->approvedDeposit($member, '100.00000000'));
        $exchange = $this->completedExchange($member, '100.00000000', '10600.00');

        $this->processExchange($exchange);

        $commission = ReferralCommission::query()->where('beneficiary_user_id', $levelOne->id)->sole();
        $this->assertSame('locked', $commission->status);
        $this->assertNull($commission->ledger_entry_id);
        $this->assertSame('0.00', $levelOne->fresh()->inr_balance);
    }

    public function test_exact_500_usdt_exchange_unlocks_once(): void
    {
        [$levelOne, , , $member] = $this->fourLevelChain();
        $this->processDeposit($this->approvedDeposit($member, '100.00000000'));
        $first = $this->completedExchange($member, '200.00000000', '21200.00');
        $second = $this->completedExchange($member, '300.00000000', '31800.00');

        $this->processExchange($first);
        $this->processExchange($second);
        $this->processExchange($second->fresh());

        $commission = ReferralCommission::query()->where('beneficiary_user_id', $levelOne->id)->sole();
        $this->assertSame('credited', $commission->status);
        $this->assertNotNull($commission->ledger_entry_id);
        $this->assertSame('1500.00', $levelOne->fresh()->inr_balance);
        $this->assertSame(3, InrLedgerEntry::query()->where('source_type', 'referral_commission')->count());
    }

    public function test_existing_500_sell_volume_unlocks_deposit_commission_immediately(): void
    {
        [$levelOne, , , $member] = $this->fourLevelChain();
        $this->completedExchange($member, '500.00000000', '53000.00');

        $this->processDeposit($this->approvedDeposit($member, '100.00000000'));

        $commission = ReferralCommission::query()->where('beneficiary_user_id', $levelOne->id)->sole();
        $this->assertSame('credited', $commission->status);
        $this->assertSame('1500.00', $levelOne->fresh()->inr_balance);
    }

    public function test_production_equivalent_scenario_remains_locked_at_100_usdt_sell_volume(): void
    {
        [$levelOne, , , $member] = $this->fourLevelChain();
        $this->processDeposit($this->approvedDeposit($member, '100.00000000'));
        $exchange = $this->completedExchange($member, '100.00000000', '10600.00');
        $this->processExchange($exchange);

        $this->assertSame('1500.00', ReferralCommission::query()->where('beneficiary_user_id', $levelOne->id)->value('amount'));
        $this->assertSame('locked', ReferralCommission::query()->where('beneficiary_user_id', $levelOne->id)->value('status'));
        $this->assertSame('0.00', $levelOne->fresh()->inr_balance);
    }

    public function test_wallet_and_referral_dashboard_show_consistent_locked_commission_progress(): void
    {
        [$levelOne, , , $member] = $this->fourLevelChain();
        $this->processDeposit($this->approvedDeposit($member, '100.00000000'));
        $this->processExchange($this->completedExchange($member, '100.00000000', '10600.00'));

        $summary = app(ReferralCommissionService::class)->beneficiaryEarningsSummary($levelOne->fresh());
        $this->assertSame('1500.00', $summary['total_earned']);
        $this->assertSame('1500.00', $summary['locked_commission']);
        $this->assertSame('0.00', $summary['available_commission']);
        $this->assertSame('100.00000000', $summary['unlock_progress_usdt']);
        $this->assertSame('400.00000000', $summary['unlock_remaining_usdt']);
        $this->assertSame(20, $summary['unlock_progress_percent']);
        $this->assertTrue($summary['has_locked_commission']);

        $this->actingAs($levelOne, 'web')
            ->get(route('wallet'))
            ->assertOk()
            ->assertSee('INR Balance')
            ->assertSee('₹1,500.00')
            ->assertSee('Includes ₹1,500.00 locked')
            ->assertSee('Withdrawable ₹0.00')
            ->assertSee('Referral Earnings')
            ->assertSee('Total Referral Earnings')
            ->assertSee('Locked Referral Commission')
            ->assertSee('Available Referral Commission')
            ->assertSee('Withdrawal Unlock Progress')
            ->assertSee('100 / 500 USDT (20%)')
            ->assertSee('Remaining Eligible Sell Volume')
            ->assertSee('400 USDT')
            ->assertSee('shown in your INR balance, but it cannot be withdrawn')
            ->assertSee('disabled', false);

        $this->get(route('profile.referrals'))
            ->assertOk()
            ->assertSee('Total commission earned')
            ->assertSee('₹1,500.00')
            ->assertSee('Locked commission')
            ->assertSee('Available commission')
            ->assertSee('₹0.00');

        $this->assertSame('0.00', $levelOne->fresh()->inr_balance);
        $this->assertSame(0, \App\Models\WithdrawalRequest::query()->where('user_id', $levelOne->id)->count());
    }

    private function chain(): array
    {
        $levelOne = User::factory()->create();
        $member = User::factory()->create(['referred_by_user_id' => $levelOne->id]);
        return [$levelOne, $member];
    }

    private function fourLevelChain(): array
    {
        $levelThree = User::factory()->create();
        $levelTwo = User::factory()->create(['referred_by_user_id' => $levelThree->id]);
        $levelOne = User::factory()->create(['referred_by_user_id' => $levelTwo->id]);
        $member = User::factory()->create(['referred_by_user_id' => $levelOne->id]);
        return [$levelOne, $levelTwo, $levelThree, $member];
    }

    private function deposit(User $member, string $amount, string $status, bool $demo = false): Deposit
    {
        $deposit = Deposit::query()->create([
            'deposit_id' => 'DEP'.now()->format('Ymd').str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT),
            'user_id' => $member->id,
            'submission_key' => (string) Str::uuid(),
            'amount' => $amount,
            'transaction_reference' => 'TX-'.$member->id.'-'.Str::random(20),
            'status' => $status,
            'submitted_at' => now(),
            'reviewed_at' => $status === 'approved' ? now() : null,
            'is_demo' => $demo,
        ]);

        if ($status === 'approved' && ! $demo) {
            BalanceLedgerEntry::query()->create([
                'user_id' => $member->id,
                'deposit_id' => $deposit->id,
                'entry_type' => 'credit',
                'amount' => $amount,
            ]);
        }
        return $deposit;
    }

    private function approvedDeposit(User $member, string $amount, bool $demo = false): Deposit
    {
        return $this->deposit($member, $amount, 'approved', $demo);
    }

    private function processDeposit(Deposit $deposit): void
    {
        DB::transaction(fn () => app(ReferralCommissionService::class)->processApprovedDeposit($deposit->fresh()));
    }

    private function completedExchange(User $member, string $usdt, string $inr): ExchangeRequest
    {
        $exchange = ExchangeRequest::query()->create([
            'user_id' => $member->id,
            'request_reference' => 'SELL-'.$member->id.'-'.Str::random(12),
            'rate_plan_name' => 'Test',
            'usdt_amount' => $usdt,
            'exchange_rate' => '106.00000000',
            'inr_amount' => $inr,
            'available_usd_before' => $usdt,
            'status' => 'pending',
        ]);
        DB::table('exchange_requests')->where('id', $exchange->id)->update([
            'status' => 'completed',
            'completed_at' => now(),
            'referral_eligible_at' => now(),
        ]);
        BalanceLedgerEntry::query()->create([
            'user_id' => $member->id,
            'source_type' => 'exchange_request',
            'source_id' => $exchange->id,
            'entry_type' => 'debit',
            'amount' => $usdt,
        ]);
        InrLedgerEntry::query()->create([
            'user_id' => $member->id,
            'source_type' => 'exchange_request',
            'source_id' => $exchange->id,
            'entry_type' => 'credit',
            'amount' => $inr,
        ]);
        return $exchange;
    }

    private function processExchange(ExchangeRequest $exchange): void
    {
        DB::transaction(fn () => app(ReferralCommissionService::class)->processCompletedSell($exchange->fresh()));
    }
}
