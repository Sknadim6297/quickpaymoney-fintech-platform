<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('referral_qualifications', 'policy_version')) {
            Schema::table('referral_qualifications', function (Blueprint $table): void {
                $table->string('policy_version', 32)->nullable()->after('qualified_user_id');
            });
        }

        DB::statement('UPDATE referral_qualifications SET policy_version = CASE WHEN qualifying_deposit_id IS NOT NULL THEN \'legacy-deposit\' WHEN qualifying_exchange_request_id IS NOT NULL THEN \'legacy-sell\' ELSE \'legacy\' END WHERE policy_version IS NULL');

        $indexes = DB::getDriverName() === 'mysql'
            ? collect(DB::select('SHOW INDEX FROM referral_qualifications'))->pluck('Key_name')->unique()
            : collect(['referral_qualifications_qualified_user_id_unique']);
        if ($indexes->contains('referral_qualifications_qualified_user_id_unique')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement('ALTER TABLE referral_qualifications DROP FOREIGN KEY referral_qualifications_qualified_user_id_foreign');
            }
            Schema::table('referral_qualifications', function (Blueprint $table): void {
                $table->dropUnique('referral_qualifications_qualified_user_id_unique');
                $table->index('qualified_user_id', 'referral_qualifications_qualified_user_id_index');
            });
            if (DB::getDriverName() === 'mysql') {
                DB::statement('ALTER TABLE referral_qualifications ADD CONSTRAINT referral_qualifications_qualified_user_id_foreign FOREIGN KEY (qualified_user_id) REFERENCES users(id)');
            }
        }

        $indexes = DB::getDriverName() === 'mysql'
            ? collect(DB::select('SHOW INDEX FROM referral_qualifications'))->pluck('Key_name')->unique()
            : collect([]);
        if (! $indexes->contains('referral_qualifications_member_policy_unique')) {
            Schema::table('referral_qualifications', function (Blueprint $table): void {
                $table->unique(['qualified_user_id', 'policy_version'], 'referral_qualifications_member_policy_unique');
            });
        }
    }

    public function down(): void
    {
        if (DB::table('referral_qualifications')->where('policy_version', 'v2-proportional-sell')->exists()) {
            throw new RuntimeException('Referral Commission V2 qualifications exist; refusing to remove them automatically.');
        }

        Schema::table('referral_qualifications', function (Blueprint $table): void {
            $table->dropUnique('referral_qualifications_member_policy_unique');
            $table->unique('qualified_user_id', 'referral_qualifications_qualified_user_id_unique');
            $table->dropColumn('policy_version');
        });
    }
};
