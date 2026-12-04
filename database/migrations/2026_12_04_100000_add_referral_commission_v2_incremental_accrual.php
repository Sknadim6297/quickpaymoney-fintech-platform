<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const V2_POLICY = 'v2-proportional-sell';
    private const LEGACY_QUALIFICATION_INDEX = 'referral_commissions_legacy_qualification_level_unique';
    private const LEGACY_CUSTOMER_INDEX = 'referral_commissions_legacy_customer_level_unique';

    public function up(): void
    {
        $this->ensureProgressTable();
        $this->ensureAccrualTable();
        $this->ensureCommissionColumns();

        $this->ensureGeneratedColumn(
            'legacy_referral_qualification_id',
            'CASE WHEN COALESCE(policy_version, \'\') <> \''.self::V2_POLICY.'\' THEN referral_qualification_id ELSE NULL END'
        );
        $this->ensureGeneratedColumn(
            'legacy_qualified_user_id',
            'CASE WHEN COALESCE(policy_version, \'\') <> \''.self::V2_POLICY.'\' THEN qualified_user_id ELSE NULL END'
        );
        $this->ensureIndex(
            'referral_commissions',
            self::LEGACY_QUALIFICATION_INDEX,
            ['legacy_referral_qualification_id', 'level'],
            true,
        );
        $this->ensureIndex(
            'referral_commissions',
            self::LEGACY_CUSTOMER_INDEX,
            ['legacy_qualified_user_id', 'level'],
            true,
        );

        $this->ensureIndex(
            'referral_commissions',
            'referral_commissions_referral_qualification_id_index',
            ['referral_qualification_id'],
            false,
        );
        $this->ensureForeignKey(
            'referral_commissions',
            'referral_commissions_referral_qualification_id_foreign',
            ['referral_qualification_id'],
            'referral_qualifications',
            ['id'],
        );

        $this->dropIndexIfExists('referral_commissions', 'referral_commissions_qualification_level_unique', true);
        $this->dropIndexIfExists('referral_commissions', 'referral_commissions_customer_level_unique', true);

        $this->ensureIndex(
            'referral_commissions',
            'referral_commissions_v2_accrual_unique',
            ['policy_version', 'triggering_exchange_request_id', 'qualified_user_id', 'beneficiary_user_id', 'level'],
            true,
        );
        $this->ensureIndex(
            'referral_commissions',
            'referral_commissions_v2_member_index',
            ['policy_version', 'qualified_user_id', 'beneficiary_user_id', 'level'],
            false,
        );
    }

    public function down(): void
    {
        if ($this->hasPolicyRows('referral_commissions', ['v2', self::V2_POLICY])
            || $this->hasRows('referral_sell_accruals')
            || $this->hasRows('referral_member_sell_progress')) {
            throw new RuntimeException('Referral Commission V2 history exists; refusing to remove it automatically.');
        }

        Schema::dropIfExists('referral_sell_accruals');
        Schema::dropIfExists('referral_member_sell_progress');

        if (! Schema::hasTable('referral_commissions')) {
            return;
        }

        $this->ensureIndex(
            'referral_commissions',
            'referral_commissions_qualification_level_unique',
            ['referral_qualification_id', 'level'],
            true,
        );
        $this->ensureIndex(
            'referral_commissions',
            'referral_commissions_customer_level_unique',
            ['qualified_user_id', 'level'],
            true,
        );

        $this->dropIndexIfExists('referral_commissions', 'referral_commissions_v2_accrual_unique', true);
        $this->dropIndexIfExists('referral_commissions', 'referral_commissions_v2_member_index', false);
        $this->dropIndexIfExists('referral_commissions', self::LEGACY_QUALIFICATION_INDEX, true);
        $this->dropIndexIfExists('referral_commissions', self::LEGACY_CUSTOMER_INDEX, true);

        $this->dropColumnIfExists('referral_commissions', 'legacy_referral_qualification_id');
        $this->dropColumnIfExists('referral_commissions', 'legacy_qualified_user_id');
        foreach ([
            'policy_version',
            'eligible_sell_usdt',
            'cumulative_eligible_sell_usdt',
            'configured_amount_per_1000_usdt',
            'configured_rate_per_usdt',
        ] as $column) {
            $this->dropColumnIfExists('referral_commissions', $column);
        }
    }

    private function ensureProgressTable(): void
    {
        if (! Schema::hasTable('referral_member_sell_progress')) {
            Schema::create('referral_member_sell_progress', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('qualified_user_id');
                $table->decimal('cumulative_eligible_sell_usdt', 20, 8)->default('0.00000000');
                $table->decimal('earning_threshold_usdt', 20, 8)->default('100.00000000');
                $table->json('entitled_inr_by_level')->nullable();
                $table->decimal('withdrawal_threshold_usdt', 20, 8)->default('500.00000000');
                $table->timestamp('qualified_at')->nullable();
                $table->timestamps();
            });
        }

        $this->assertTableHasId('referral_member_sell_progress');
        $this->ensureColumn('referral_member_sell_progress', 'qualified_user_id', fn (Blueprint $table) => $table->unsignedBigInteger('qualified_user_id'), true);
        $this->ensureColumn('referral_member_sell_progress', 'cumulative_eligible_sell_usdt', fn (Blueprint $table) => $table->decimal('cumulative_eligible_sell_usdt', 20, 8)->default('0.00000000'));
        $this->ensureColumn('referral_member_sell_progress', 'earning_threshold_usdt', fn (Blueprint $table) => $table->decimal('earning_threshold_usdt', 20, 8)->default('100.00000000'));
        $this->ensureColumn('referral_member_sell_progress', 'entitled_inr_by_level', fn (Blueprint $table) => $table->json('entitled_inr_by_level')->nullable());
        $this->ensureColumn('referral_member_sell_progress', 'withdrawal_threshold_usdt', fn (Blueprint $table) => $table->decimal('withdrawal_threshold_usdt', 20, 8)->default('500.00000000'));
        $this->ensureColumn('referral_member_sell_progress', 'qualified_at', fn (Blueprint $table) => $table->timestamp('qualified_at')->nullable());
        $this->ensureColumn('referral_member_sell_progress', 'created_at', fn (Blueprint $table) => $table->timestamp('created_at')->nullable());
        $this->ensureColumn('referral_member_sell_progress', 'updated_at', fn (Blueprint $table) => $table->timestamp('updated_at')->nullable());

        $this->ensureIndex(
            'referral_member_sell_progress',
            'referral_member_sell_progress_qualified_user_unique',
            ['qualified_user_id'],
            true,
        );
        $this->ensureIndex(
            'referral_member_sell_progress',
            'referral_progress_volume_qualified_index',
            ['cumulative_eligible_sell_usdt', 'qualified_at'],
            false,
        );
        $this->ensureForeignKey(
            'referral_member_sell_progress',
            'referral_member_sell_progress_qualified_user_foreign',
            ['qualified_user_id'],
            'users',
            ['id'],
        );
    }

    private function ensureAccrualTable(): void
    {
        if (! Schema::hasTable('referral_sell_accruals')) {
            Schema::create('referral_sell_accruals', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('triggering_exchange_request_id');
                $table->unsignedBigInteger('qualified_user_id');
                $table->unsignedBigInteger('beneficiary_user_id');
                $table->unsignedTinyInteger('level');
                $table->unsignedBigInteger('referral_commission_id');
                $table->decimal('eligible_sell_usdt', 20, 8);
                $table->decimal('cumulative_sell_usdt', 20, 8);
                $table->decimal('configured_amount_per_1000_usdt', 20, 2);
                $table->decimal('configured_rate_per_usdt', 20, 8);
                $table->decimal('incremental_amount_inr', 20, 2);
                $table->string('policy_version', 32);
                $table->timestamps();
            });
        }

        $this->assertTableHasId('referral_sell_accruals');
        $this->ensureColumn('referral_sell_accruals', 'triggering_exchange_request_id', fn (Blueprint $table) => $table->unsignedBigInteger('triggering_exchange_request_id'), true);
        $this->ensureColumn('referral_sell_accruals', 'qualified_user_id', fn (Blueprint $table) => $table->unsignedBigInteger('qualified_user_id'), true);
        $this->ensureColumn('referral_sell_accruals', 'beneficiary_user_id', fn (Blueprint $table) => $table->unsignedBigInteger('beneficiary_user_id'), true);
        $this->ensureColumn('referral_sell_accruals', 'level', fn (Blueprint $table) => $table->unsignedTinyInteger('level'), true);
        $this->ensureColumn('referral_sell_accruals', 'referral_commission_id', fn (Blueprint $table) => $table->unsignedBigInteger('referral_commission_id'), true);
        $this->ensureColumn('referral_sell_accruals', 'eligible_sell_usdt', fn (Blueprint $table) => $table->decimal('eligible_sell_usdt', 20, 8), true);
        $this->ensureColumn('referral_sell_accruals', 'cumulative_sell_usdt', fn (Blueprint $table) => $table->decimal('cumulative_sell_usdt', 20, 8), true);
        $this->ensureColumn('referral_sell_accruals', 'configured_amount_per_1000_usdt', fn (Blueprint $table) => $table->decimal('configured_amount_per_1000_usdt', 20, 2), true);
        $this->ensureColumn('referral_sell_accruals', 'configured_rate_per_usdt', fn (Blueprint $table) => $table->decimal('configured_rate_per_usdt', 20, 8), true);
        $this->ensureColumn('referral_sell_accruals', 'incremental_amount_inr', fn (Blueprint $table) => $table->decimal('incremental_amount_inr', 20, 2), true);
        $this->ensureColumn('referral_sell_accruals', 'policy_version', fn (Blueprint $table) => $table->string('policy_version', 32), true);
        $this->ensureColumn('referral_sell_accruals', 'created_at', fn (Blueprint $table) => $table->timestamp('created_at')->nullable());
        $this->ensureColumn('referral_sell_accruals', 'updated_at', fn (Blueprint $table) => $table->timestamp('updated_at')->nullable());

        $this->ensureIndex(
            'referral_sell_accruals',
            'referral_sell_accrual_unique',
            ['triggering_exchange_request_id', 'qualified_user_id', 'beneficiary_user_id', 'level'],
            true,
        );
        $this->ensureIndex(
            'referral_sell_accruals',
            'referral_sell_accruals_referral_commission_unique',
            ['referral_commission_id'],
            true,
        );
        $this->ensureIndex('referral_sell_accruals', 'referral_sell_accruals_qualified_user_index', ['qualified_user_id'], false);
        $this->ensureIndex('referral_sell_accruals', 'referral_sell_accruals_beneficiary_user_index', ['beneficiary_user_id'], false);

        $this->ensureForeignKey('referral_sell_accruals', 'referral_sell_accruals_exchange_foreign', ['triggering_exchange_request_id'], 'exchange_requests', ['id']);
        $this->ensureForeignKey('referral_sell_accruals', 'referral_sell_accruals_qualified_user_foreign', ['qualified_user_id'], 'users', ['id']);
        $this->ensureForeignKey('referral_sell_accruals', 'referral_sell_accruals_beneficiary_user_foreign', ['beneficiary_user_id'], 'users', ['id']);
        $this->ensureForeignKey('referral_sell_accruals', 'referral_sell_accruals_referral_commission_foreign', ['referral_commission_id'], 'referral_commissions', ['id']);
    }

    private function ensureCommissionColumns(): void
    {
        $this->ensureColumn('referral_commissions', 'policy_version', fn (Blueprint $table) => $table->string('policy_version', 32)->nullable()->after('configuration_snapshot'));
        $this->ensureColumn('referral_commissions', 'eligible_sell_usdt', fn (Blueprint $table) => $table->decimal('eligible_sell_usdt', 20, 8)->nullable()->after('policy_version'));
        $this->ensureColumn('referral_commissions', 'cumulative_eligible_sell_usdt', fn (Blueprint $table) => $table->decimal('cumulative_eligible_sell_usdt', 20, 8)->nullable()->after('eligible_sell_usdt'));
        $this->ensureColumn('referral_commissions', 'configured_amount_per_1000_usdt', fn (Blueprint $table) => $table->decimal('configured_amount_per_1000_usdt', 20, 2)->nullable()->after('cumulative_eligible_sell_usdt'));
        $this->ensureColumn('referral_commissions', 'configured_rate_per_usdt', fn (Blueprint $table) => $table->decimal('configured_rate_per_usdt', 20, 8)->nullable()->after('configured_amount_per_1000_usdt'));
    }

    private function ensureColumn(string $tableName, string $columnName, Closure $definition, bool $mustBeEmpty = false): void
    {
        if (Schema::hasColumn($tableName, $columnName)) {
            return;
        }

        if ($mustBeEmpty && DB::table($tableName)->exists()) {
            throw new RuntimeException("Cannot repair {$tableName}.{$columnName}: the partial table already contains rows.");
        }

        Schema::table($tableName, function (Blueprint $table) use ($definition): void {
            $definition($table);
        });
    }

    private function ensureGeneratedColumn(string $columnName, string $expression): void
    {
        if (Schema::hasColumn('referral_commissions', $columnName)) {
            return;
        }

        Schema::table('referral_commissions', function (Blueprint $table) use ($columnName, $expression): void {
            $table->unsignedBigInteger($columnName)->virtualAs($expression);
        });
    }

    private function ensureIndex(string $tableName, string $indexName, array $columns, bool $unique): void
    {
        $indexes = Schema::getIndexes($tableName);
        foreach ($indexes as $index) {
            if ($index['name'] === $indexName) {
                if ($index['columns'] !== $columns || $index['unique'] !== $unique) {
                    throw new RuntimeException("Index {$indexName} exists with a different definition.");
                }

                return;
            }
        }

        foreach ($indexes as $index) {
            if ($index['columns'] === $columns && $index['unique'] === $unique) {
                return;
            }
        }

        Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName, $unique): void {
            if ($unique) {
                $table->unique($columns, $indexName);
            } else {
                $table->index($columns, $indexName);
            }
        });
    }

    private function ensureForeignKey(string $tableName, string $keyName, array $columns, string $foreignTable, array $foreignColumns): void
    {
        foreach (Schema::getForeignKeys($tableName) as $foreignKey) {
            $sameDefinition = $foreignKey['columns'] === $columns
                && $foreignKey['foreign_table'] === $foreignTable
                && $foreignKey['foreign_columns'] === $foreignColumns;
            if ($foreignKey['name'] === $keyName && ! $sameDefinition) {
                throw new RuntimeException("Foreign key {$keyName} exists with a different definition.");
            }
            if ($sameDefinition) {
                return;
            }
        }

        Schema::table($tableName, function (Blueprint $table) use ($keyName, $columns, $foreignTable, $foreignColumns): void {
            $table->foreign($columns, $keyName)
                ->references($foreignColumns)
                ->on($foreignTable)
                ->restrictOnDelete();
        });
    }

    private function dropIndexIfExists(string $tableName, string $indexName, bool $unique): void
    {
        if (! Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($indexName, $unique): void {
            if ($unique) {
                $table->dropUnique($indexName);
            } else {
                $table->dropIndex($indexName);
            }
        });
    }

    private function dropColumnIfExists(string $tableName, string $columnName): void
    {
        if (Schema::hasColumn($tableName, $columnName)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($columnName));
        }
    }

    private function assertTableHasId(string $tableName): void
    {
        if (! Schema::hasColumn($tableName, 'id')) {
            throw new RuntimeException("Cannot repair {$tableName}: its primary key is missing.");
        }
    }

    private function hasPolicyRows(string $tableName, array $policies): bool
    {
        return Schema::hasTable($tableName)
            && Schema::hasColumn($tableName, 'policy_version')
            && DB::table($tableName)->whereIn('policy_version', $policies)->exists();
    }

    private function hasRows(string $tableName): bool
    {
        return Schema::hasTable($tableName) && DB::table($tableName)->exists();
    }
};
