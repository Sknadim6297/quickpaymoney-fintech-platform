<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('referral_qualifications', function (Blueprint $table): void {
            $table->foreignId('qualifying_deposit_id')->nullable()->unique()->constrained('deposits')->restrictOnDelete();
            $table->decimal('earning_threshold_usdt', 20, 8)->nullable();
            $table->decimal('withdrawal_threshold_usdt', 20, 8)->nullable();
            $table->foreignId('unlock_exchange_request_id')->nullable()->constrained('exchange_requests')->restrictOnDelete();
            $table->timestamp('unlocked_at')->nullable();
        });

        Schema::table('referral_commissions', function (Blueprint $table): void {
            $table->foreignId('triggering_deposit_id')->nullable()->constrained('deposits')->restrictOnDelete();
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('unlocked_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE referral_commissions MODIFY status ENUM('pending','locked','credited','reversed','withdrawn') NOT NULL DEFAULT 'pending'");
        } else {
            Schema::table('referral_commissions', function (Blueprint $table): void {
                $table->string('status', 32)->default('pending')->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('referral_commissions')->whereIn('status', ['locked', 'withdrawn'])->exists()) {
            throw new RuntimeException('Locked or withdrawn referral commission history exists; refusing to remove its source columns.');
        }

        Schema::table('referral_commissions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('triggering_deposit_id');
            $table->dropColumn(['locked_at', 'unlocked_at', 'withdrawn_at']);
        });

        Schema::table('referral_qualifications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('qualifying_deposit_id');
            $table->dropColumn([
                'earning_threshold_usdt',
                'withdrawal_threshold_usdt',
                'unlock_exchange_request_id',
                'unlocked_at',
            ]);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE referral_commissions MODIFY status ENUM('pending','credited','reversed') NOT NULL DEFAULT 'pending'");
        }
    }
};
