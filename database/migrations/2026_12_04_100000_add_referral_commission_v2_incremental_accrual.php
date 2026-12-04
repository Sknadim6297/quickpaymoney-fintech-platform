<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('referral_member_sell_progress')) {
            Schema::create('referral_member_sell_progress', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('qualified_user_id')->unique()->constrained('users')->restrictOnDelete();
                $table->decimal('cumulative_eligible_sell_usdt', 20, 8)->default('0.00000000');
                $table->decimal('earning_threshold_usdt', 20, 8)->default('100.00000000');
                $table->json('entitled_inr_by_level')->nullable();
                $table->decimal('withdrawal_threshold_usdt', 20, 8)->default('500.00000000');
                $table->timestamp('qualified_at')->nullable();
                $table->timestamps();
                $table->index(['cumulative_eligible_sell_usdt', 'qualified_at'], 'referral_progress_volume_qualified_index');
            });
        }

        if (! Schema::hasTable('referral_sell_accruals')) {
            Schema::create('referral_sell_accruals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('triggering_exchange_request_id')->constrained('exchange_requests')->restrictOnDelete();
                $table->foreignId('qualified_user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('beneficiary_user_id')->constrained('users')->restrictOnDelete();
                $table->unsignedTinyInteger('level');
                $table->foreignId('referral_commission_id')->unique()->constrained('referral_commissions')->restrictOnDelete();
                $table->decimal('eligible_sell_usdt', 20, 8);
                $table->decimal('cumulative_sell_usdt', 20, 8);
                $table->decimal('configured_amount_per_1000_usdt', 20, 2);
                $table->decimal('configured_rate_per_usdt', 20, 8);
                $table->decimal('incremental_amount_inr', 20, 2);
                $table->string('policy_version', 32);
                $table->timestamps();
                $table->unique(
                    ['triggering_exchange_request_id', 'qualified_user_id', 'beneficiary_user_id', 'level'],
                    'referral_sell_accrual_unique'
                );
            });
        }

        Schema::table('referral_commissions', function (Blueprint $table): void {
            if (! Schema::hasColumn('referral_commissions', 'policy_version')) {
                $table->string('policy_version', 32)->nullable()->after('configuration_snapshot');
            }
            if (! Schema::hasColumn('referral_commissions', 'eligible_sell_usdt')) {
                $table->decimal('eligible_sell_usdt', 20, 8)->nullable()->after('policy_version');
            }
            if (! Schema::hasColumn('referral_commissions', 'cumulative_eligible_sell_usdt')) {
                $table->decimal('cumulative_eligible_sell_usdt', 20, 8)->nullable()->after('eligible_sell_usdt');
            }
            if (! Schema::hasColumn('referral_commissions', 'configured_amount_per_1000_usdt')) {
                $table->decimal('configured_amount_per_1000_usdt', 20, 2)->nullable()->after('cumulative_eligible_sell_usdt');
            }
            if (! Schema::hasColumn('referral_commissions', 'configured_rate_per_usdt')) {
                $table->decimal('configured_rate_per_usdt', 20, 8)->nullable()->after('configured_amount_per_1000_usdt');
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE referral_commissions DROP FOREIGN KEY referral_commissions_referral_qualification_id_foreign');
        }
        Schema::table('referral_commissions', function (Blueprint $table): void {
            $table->dropUnique('referral_commissions_qualification_level_unique');
            $table->dropUnique('referral_commissions_customer_level_unique');
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE referral_commissions ADD INDEX referral_commissions_referral_qualification_id_index (referral_qualification_id)');
            DB::statement('ALTER TABLE referral_commissions ADD CONSTRAINT referral_commissions_referral_qualification_id_foreign FOREIGN KEY (referral_qualification_id) REFERENCES referral_qualifications(id)');
        }

        Schema::table('referral_commissions', function (Blueprint $table): void {
            $table->unique(
                ['policy_version', 'triggering_exchange_request_id', 'qualified_user_id', 'beneficiary_user_id', 'level'],
                'referral_commissions_v2_accrual_unique'
            );
            $table->index(['policy_version', 'qualified_user_id', 'beneficiary_user_id', 'level'], 'referral_commissions_v2_member_index');
        });
    }

    public function down(): void
    {
        if (DB::table('referral_commissions')->where('policy_version', 'v2')->exists()) {
            throw new RuntimeException('Referral Commission V2 history exists; refusing to remove it automatically.');
        }

        Schema::dropIfExists('referral_sell_accruals');
        Schema::dropIfExists('referral_member_sell_progress');

        Schema::table('referral_commissions', function (Blueprint $table): void {
            $table->dropUnique('referral_commissions_v2_accrual_unique');
            $table->dropIndex('referral_commissions_v2_member_index');
            $table->dropColumn([
                'policy_version',
                'eligible_sell_usdt',
                'cumulative_eligible_sell_usdt',
                'configured_amount_per_1000_usdt',
                'configured_rate_per_usdt',
            ]);
        });

        Schema::table('referral_commissions', function (Blueprint $table): void {
            $table->unique(['referral_qualification_id', 'level'], 'referral_commissions_qualification_level_unique');
            $table->unique(['qualified_user_id', 'level'], 'referral_commissions_customer_level_unique');
        });
    }
};
