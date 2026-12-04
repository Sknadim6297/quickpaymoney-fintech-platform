<?php

namespace Tests\Feature;

use App\Models\ExchangeRequest;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReferralCommissionMigrationMysqlTest extends TestCase
{
    private const DATABASE = 'quickpaymoney_v2_test';
    private const V2_POLICY = 'v2-proportional-sell';

    public function test_mysql_migrations_preserve_legacy_financial_rows_and_retry_partial_ddl(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('This migration integration test requires MySQL or MariaDB.');
        }

        $this->assertSame(self::DATABASE, DB::connection()->getDatabaseName(), 'Refusing to modify a non-test database.');

        try {
            $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);

            $commissionMigration = require database_path('migrations/2026_12_04_100000_add_referral_commission_v2_incremental_accrual.php');
            $qualificationMigration = require database_path('migrations/2026_12_04_110000_add_referral_qualification_policy_version.php');
            $qualificationMigration->down();
            $commissionMigration->down();

            $baseline = $this->createLegacyFinancialBaseline();
            $before = $this->financialSnapshot();

            Schema::table('referral_commissions', function (Blueprint $table): void {
                $table->string('policy_version', 32)->nullable();
            });
            Schema::table('referral_qualifications', function (Blueprint $table): void {
                $table->string('policy_version', 32)->nullable();
            });
            Schema::create('referral_member_sell_progress', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('qualified_user_id');
            });
            Schema::create('referral_sell_accruals', function (Blueprint $table): void {
                $table->id();
            });

            $commissionMigration->up();
            $qualificationMigration->up();
            $commissionMigration->up();
            $qualificationMigration->up();

            $this->assertSame($before, $this->financialSnapshot());
            $this->assertSame(6, DB::table('referral_commissions')->count());
            $this->assertSame('5500.00', (string) DB::table('referral_commissions')->where('status', 'credited')->sum('amount'));
            $this->assertSame('1500.00', (string) DB::table('referral_commissions')->where('status', 'locked')->sum('amount'));
            $this->assertTrue(Schema::hasIndex('referral_commissions', 'referral_commissions_v2_accrual_unique'));
            $this->assertTrue(Schema::hasIndex('referral_sell_accruals', 'referral_sell_accrual_unique'));
            $this->assertTrue(Schema::hasIndex('referral_commissions', 'referral_commissions_legacy_qualification_level_unique'));
            $this->assertTrue(Schema::hasIndex('referral_commissions', 'referral_commissions_legacy_customer_level_unique'));

            $this->assertMysqlNullableUniqueSemantics();
            $this->assertDatabaseDuplicateProtection($baseline);
            $this->assertSame($before, $this->financialSnapshot());
        } finally {
            $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        }
    }

    private function createLegacyFinancialBaseline(): array
    {
        $levels = DB::table('referral_commission_levels')->pluck('id', 'level')->all();
        $scenarios = [
            ['amount' => '1500.00', 'level' => '1', 'status' => 'credited'],
            ['amount' => '1000.00', 'level' => '2', 'status' => 'credited'],
            ['amount' => '1000.00', 'level' => '2', 'status' => 'credited'],
            ['amount' => '1000.00', 'level' => '2', 'status' => 'credited'],
            ['amount' => '1000.00', 'level' => '2', 'status' => 'credited'],
            ['amount' => '1500.00', 'level' => '1', 'status' => 'locked'],
        ];
        $first = null;

        foreach ($scenarios as $scenario) {
            $customer = User::factory()->create();
            $credited = $scenario['status'] === 'credited';
            $beneficiary = User::factory()->create([
                'inr_balance' => $credited ? $scenario['amount'] : '0.00',
            ]);
            $withdrawal = WithdrawalRequest::query()->create([
                'request_reference' => 'MIG-WDR-'.Str::upper(Str::random(12)),
                'user_id' => $customer->id,
                'submission_key' => (string) Str::uuid(),
                'amount' => '1000.00',
                'payout_method' => 'bank',
                'bank_account_holder' => 'Migration Audit',
                'bank_name' => 'Test Bank',
                'bank_account_number' => '123456789',
                'bank_ifsc_code' => 'TEST0000123',
                'status' => 'completed',
                'requested_at' => now(),
                'completed_at' => now(),
            ]);
            $now = now();
            $qualificationId = DB::table('referral_qualifications')->insertGetId([
                'qualified_user_id' => $customer->id,
                'qualifying_withdrawal_id' => $withdrawal->id,
                'cumulative_usdt_equivalent' => '500.00000000',
                'threshold_usdt' => '500.00000000',
                'qualified_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $commissionId = DB::table('referral_commissions')->insertGetId([
                'referral_qualification_id' => $qualificationId,
                'referral_commission_level_id' => $levels[$scenario['level']],
                'beneficiary_user_id' => $beneficiary->id,
                'qualified_user_id' => $customer->id,
                'level' => $scenario['level'],
                'amount' => $scenario['amount'],
                'configuration_snapshot' => json_encode(['level' => $scenario['level'], 'amount' => $scenario['amount']], JSON_THROW_ON_ERROR),
                'triggering_withdrawal_id' => $withdrawal->id,
                'status' => $scenario['status'],
                'qualified_at' => $now,
                'credited_at' => $credited ? $now : null,
                'locked_at' => $credited ? null : $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($credited) {
                $ledgerId = DB::table('inr_ledger_entries')->insertGetId([
                    'user_id' => $beneficiary->id,
                    'source_type' => 'referral_commission',
                    'source_id' => $commissionId,
                    'entry_type' => 'credit',
                    'amount' => $scenario['amount'],
                    'created_at' => $now,
                ]);
                DB::table('referral_commissions')->where('id', $commissionId)->update(['ledger_entry_id' => $ledgerId]);
            }

            $first ??= [
                'commission_id' => $commissionId,
                'qualification_id' => $qualificationId,
                'customer_id' => $customer->id,
                'beneficiary_id' => $beneficiary->id,
                'level' => $scenario['level'],
                'level_id' => $levels[$scenario['level']],
            ];
        }

        return $first;
    }

    private function financialSnapshot(): array
    {
        return [
            'commissions' => $this->rows('referral_commissions', [
                'id', 'referral_qualification_id', 'referral_commission_level_id', 'beneficiary_user_id',
                'qualified_user_id', 'level', 'amount', 'status', 'ledger_entry_id', 'triggering_withdrawal_id',
            ]),
            'balances' => $this->rows('users', ['id', 'inr_balance']),
            'ledger' => $this->rows('inr_ledger_entries', [
                'id', 'user_id', 'source_type', 'source_id', 'entry_type', 'amount',
            ]),
        ];
    }

    private function rows(string $table, array $columns): array
    {
        return DB::table($table)
            ->orderBy('id')
            ->get($columns)
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    private function assertMysqlNullableUniqueSemantics(): void
    {
        DB::statement('CREATE TEMPORARY TABLE referral_nullable_unique_probe (policy_version VARCHAR(32) NULL, member_id BIGINT NOT NULL, UNIQUE KEY nullable_policy_member_unique (policy_version, member_id)) ENGINE=InnoDB');

        try {
            DB::table('referral_nullable_unique_probe')->insert([
                ['policy_version' => null, 'member_id' => 1],
                ['policy_version' => null, 'member_id' => 1],
            ]);
            $this->assertSame(2, DB::table('referral_nullable_unique_probe')->count());
        } finally {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS referral_nullable_unique_probe');
        }
    }

    private function assertDatabaseDuplicateProtection(array $baseline): void
    {
        $legacy = (array) DB::table('referral_commissions')
            ->select([
                'referral_qualification_id', 'referral_commission_level_id', 'beneficiary_user_id',
                'qualified_user_id', 'level', 'amount', 'configuration_snapshot',
                'triggering_withdrawal_id', 'status', 'qualified_at', 'credited_at',
                'locked_at', 'unlocked_at', 'withdrawn_at', 'created_at', 'updated_at',
            ])
            ->where('id', $baseline['commission_id'])
            ->first();

        try {
            DB::table('referral_commissions')->insert([
                ...$legacy,
                'ledger_entry_id' => null,
                'policy_version' => null,
            ]);
            $this->fail('A duplicate legacy commission with NULL policy_version bypassed the database unique keys.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Duplicate entry', $exception->getMessage());
        }

        $exchangeIds = [];
        try {
            foreach ([1, 2] as $index) {
                $exchange = ExchangeRequest::query()->create([
                    'user_id' => $baseline['customer_id'],
                    'request_reference' => 'MIG-SELL-'.Str::upper(Str::random(12)),
                    'submission_key' => (string) Str::uuid(),
                    'rate_plan_key' => 'base',
                    'rate_plan_name' => 'Migration audit',
                    'usdt_amount' => '1.00000000',
                    'exchange_rate' => '100.00000000',
                    'inr_amount' => '100.00',
                    'available_usd_before' => '1.00000000',
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);
                $exchangeIds[] = $exchange->id;
            }

            $firstV2Id = DB::table('referral_commissions')->insertGetId(
                $this->v2Commission($baseline, $exchangeIds[0])
            );
            try {
                DB::table('referral_commissions')->insert($this->v2Commission($baseline, $exchangeIds[0]));
                $this->fail('A duplicate V2 commission for the same exchange was accepted.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Duplicate entry', $exception->getMessage());
            }

            $secondV2Id = DB::table('referral_commissions')->insertGetId(
                $this->v2Commission($baseline, $exchangeIds[1])
            );
            $this->assertNotSame($firstV2Id, $secondV2Id);

            DB::table('referral_sell_accruals')->insert($this->accrual($baseline, $exchangeIds[0], $firstV2Id));
            try {
                DB::table('referral_sell_accruals')->insert($this->accrual($baseline, $exchangeIds[0], $secondV2Id));
                $this->fail('A duplicate V2 accrual for the same exchange/level was accepted.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Duplicate entry', $exception->getMessage());
            }
        } finally {
            if ($exchangeIds !== []) {
                DB::table('referral_sell_accruals')->whereIn('triggering_exchange_request_id', $exchangeIds)->delete();
                DB::table('referral_commissions')->whereIn('triggering_exchange_request_id', $exchangeIds)->delete();
                DB::table('exchange_requests')->whereIn('id', $exchangeIds)->delete();
            }
        }
    }

    private function v2Commission(array $baseline, int $exchangeId): array
    {
        return [
            'referral_qualification_id' => $baseline['qualification_id'],
            'referral_commission_level_id' => $baseline['level_id'],
            'beneficiary_user_id' => $baseline['beneficiary_id'],
            'qualified_user_id' => $baseline['customer_id'],
            'level' => $baseline['level'],
            'amount' => '15.00',
            'configuration_snapshot' => json_encode(['policy_version' => self::V2_POLICY], JSON_THROW_ON_ERROR),
            'policy_version' => self::V2_POLICY,
            'eligible_sell_usdt' => '10.00000000',
            'cumulative_eligible_sell_usdt' => '510.00000000',
            'configured_amount_per_1000_usdt' => '1500.00',
            'configured_rate_per_usdt' => '1.50000000',
            'triggering_exchange_request_id' => $exchangeId,
            'status' => 'credited',
            'qualified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function accrual(array $baseline, int $exchangeId, int $commissionId): array
    {
        return [
            'triggering_exchange_request_id' => $exchangeId,
            'qualified_user_id' => $baseline['customer_id'],
            'beneficiary_user_id' => $baseline['beneficiary_id'],
            'level' => $baseline['level'],
            'referral_commission_id' => $commissionId,
            'eligible_sell_usdt' => '10.00000000',
            'cumulative_sell_usdt' => '510.00000000',
            'configured_amount_per_1000_usdt' => '1500.00',
            'configured_rate_per_usdt' => '1.50000000',
            'incremental_amount_inr' => '15.00',
            'policy_version' => self::V2_POLICY,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
