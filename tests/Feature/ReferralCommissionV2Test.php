<?php

namespace Tests\Feature;

use App\Models\BalanceLedgerEntry;
use App\Models\Deposit;
use App\Models\ExchangeRequest;
use App\Models\InrLedgerEntry;
use App\Models\ReferralCommission;
use App\Models\ReferralCommissionLevel;
use App\Models\ReferralMemberSellProgress;
use App\Models\ReferralSellAccrual;
use App\Models\User;
use App\Services\ReferralCommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReferralCommissionV2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('referral.commission_v2_enabled', true);
    }

    public function test_registration_and_deposit_alone_earn_nothing(): void
    {
        [$levelOne, $levelTwo, $levelThree, $member] = $this->referralChain();

        $this->assertSame(0, ReferralCommission::query()->where('qualified_user_id', $member->id)->count());
        $this->assertSame(0, $levelOne->referralCommissions()->count());
        $this->assertSame(0, $levelTwo->referralCommissions()->count());
        $this->assertSame(0, $levelThree->referralCommissions()->count());
    }

    public function test_approved_100_usdt_deposit_alone_earns_nothing(): void
    {
        [, , , $member] = $this->referralChain();
        $deposit = Deposit::query()->create([
            'user_id' => $member->id,
            'deposit_id' => 'V2DEP-'.Str::upper(Str::random(12)),
            'submission_key' => (string) Str::uuid(),
            'amount' => '100.00000000',
            'status' => 'approved',
            'submitted_at' => now(),
            'reviewed_at' => now(),
            'is_demo' => false,
        ]);
        BalanceLedgerEntry::query()->create([
            'user_id' => $member->id,
            'deposit_id' => $deposit->id,
            'entry_type' => 'credit',
            'amount' => '100.00000000',
        ]);

        DB::transaction(fn () => app(ReferralCommissionService::class)->processApprovedDeposit($deposit->fresh()));

        $this->assertSame(0, ReferralCommission::query()->where('qualified_user_id', $member->id)->count());
    }

    public function test_50_and_another_50_usdt_crosses_100_threshold(): void
    {
        [$levelOne, , , $member] = $this->referralChain();

        $this->processSell($this->completedExchange($member, '50.00000000', '5300.00'));
        $this->assertSame('0.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));

        $this->processSell($this->completedExchange($member, '50.00000000', '5300.00'));
        $this->assertSame('150.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
    }

    public function test_500_unlock_and_1000_all_levels_are_proportional(): void
    {
        [$levelOne, $levelTwo, $levelThree, $member] = $this->referralChain();

        $this->processSell($this->completedExchange($member, '500.00000000', '53000.00'));

        $this->assertSame('750.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
        $this->assertSame('credited', ReferralCommission::query()->where('qualified_user_id', $member->id)->where('policy_version', 'v2-proportional-sell')->value('status'));

        $this->processSell($this->completedExchange($member, '500.00000000', '53000.00'));

        $this->assertSame('1500.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
        $this->assertSame('1000.00', $this->formatInr($levelTwo->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
        $this->assertSame('500.00', $this->formatInr($levelThree->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
    }

    public function test_50_and_99_usdt_do_not_qualify(): void
    {
        [, , , $member] = $this->referralChain();

        $this->processSell($this->completedExchange($member, '50.00000000', '5300.00'));
        $this->processSell($this->completedExchange($member, '49.00000000', '5194.00'));

        $this->assertSame(0, ReferralCommission::query()->where('qualified_user_id', $member->id)->count());
        $progress = ReferralMemberSellProgress::query()->where('qualified_user_id', $member->id)->firstOrFail();
        $this->assertSame('99.00000000', (string) $progress->cumulative_eligible_sell_usdt);
        $this->assertNull($progress->qualified_at);
    }

    public function test_exact_100_usdt_creates_default_proportional_commissions(): void
    {
        [$levelOne, $levelTwo, $levelThree, $member] = $this->referralChain();

        $this->processSell($this->completedExchange($member, '100.00000000', '10600.00'));

        $this->assertSame('150.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
        $this->assertSame('100.00', $this->formatInr($levelTwo->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
        $this->assertSame('50.00', $this->formatInr($levelThree->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
    }

    public function test_40_plus_60_qualifies_and_additional_sells_are_incremental(): void
    {
        [$levelOne, , , $member] = $this->referralChain();

        $this->processSell($this->completedExchange($member, '40.00000000', '4240.00'));
        $this->processSell($this->completedExchange($member, '60.00000000', '6360.00'));
        $this->assertSame('150.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));

        $this->processSell($this->completedExchange($member, '100.00000000', '10600.00'));
        $this->assertSame('300.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));

        $this->processSell($this->completedExchange($member, '300.00000000', '31800.00'));
        $this->assertSame('750.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
    }

    public function test_separate_referred_members_keep_independent_progress(): void
    {
        [$levelOne, , , $memberB] = $this->referralChain();
        $memberC = User::factory()->create(['referred_by_user_id' => $levelOne->id]);

        $this->processSell($this->completedExchange($memberB, '60.00000000', '6360.00'));
        $this->processSell($this->completedExchange($memberC, '40.00000000', '4240.00'));
        $this->assertSame('0.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));

        $this->processSell($this->completedExchange($memberB, '40.00000000', '4240.00'));
        $this->assertSame('150.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));

        $this->processSell($this->completedExchange($memberC, '60.00000000', '6360.00'));
        $this->assertSame('300.00', $this->formatInr($levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->sum('amount')));
    }

    public function test_duplicate_and_inactive_level_processing_are_safe(): void
    {
        [$levelOne, $levelTwo, , $member] = $this->referralChain();
        ReferralCommissionLevel::query()->where('level', 2)->update(['is_active' => false]);
        $exchange = $this->completedExchange($member, '100.00000000', '10600.00');

        $this->processSell($exchange);
        $this->processSell($exchange);

        $this->assertSame(1, $levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->count());
        $this->assertSame(2, ReferralSellAccrual::query()->where('triggering_exchange_request_id', $exchange->id)->count());
        $this->assertSame(0, $levelTwo->referralCommissions()->where('policy_version', 'v2-proportional-sell')->count());
    }

    public function test_admin_configured_rate_is_applied_as_per_1000_usdt(): void
    {
        [$levelOne, , , $member] = $this->referralChain();
        ReferralCommissionLevel::query()->where('level', 1)->update(['amount' => '1777.77']);

        $this->processSell($this->completedExchange($member, '100.00000000', '10600.00'));

        $commission = $levelOne->referralCommissions()->where('policy_version', 'v2-proportional-sell')->firstOrFail();
        $this->assertSame('177.78', (string) $commission->amount);
        $this->assertSame('1777.77', (string) $commission->configured_amount_per_1000_usdt);
    }

    private function formatInr(mixed $amount): string
    {
        $value = (string) ($amount ?? '0');
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return $whole.'.'.str_pad(substr($fraction, 0, 2), 2, '0');
    }

    /** @return array{User, User, User, User} */
    private function referralChain(): array
    {
        $levelThree = User::factory()->create();
        $levelTwo = User::factory()->create(['referred_by_user_id' => $levelThree->id]);
        $levelOne = User::factory()->create(['referred_by_user_id' => $levelTwo->id]);
        $member = User::factory()->create(['referred_by_user_id' => $levelOne->id]);

        return [$levelOne, $levelTwo, $levelThree, $member];
    }

    private function completedExchange(User $member, string $usdt, string $inr): ExchangeRequest
    {
        $exchange = ExchangeRequest::query()->create([
            'user_id' => $member->id,
            'request_reference' => 'V2SELL-'.Str::upper(Str::random(12)),
            'submission_key' => (string) Str::uuid(),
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
        return $exchange->fresh();
    }

    private function processSell(ExchangeRequest $exchange): void
    {
        DB::transaction(fn () => app(ReferralCommissionService::class)->processCompletedSell($exchange->fresh()));
    }
}
