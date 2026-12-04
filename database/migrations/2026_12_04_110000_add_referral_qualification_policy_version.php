<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const V2_POLICIES = ['v2', 'v2-proportional-sell'];

    public function up(): void
    {
        if (! Schema::hasTable('referral_qualifications')) {
            throw new RuntimeException('The referral_qualifications table must exist before its policy can be versioned.');
        }

        if (! Schema::hasColumn('referral_qualifications', 'policy_version')) {
            Schema::table('referral_qualifications', function (Blueprint $table): void {
                $table->string('policy_version', 32)->nullable()->after('qualified_user_id');
            });
        }

        DB::statement(
            "UPDATE referral_qualifications
             SET policy_version = CASE
                 WHEN qualifying_deposit_id IS NOT NULL THEN 'legacy-deposit'
                 WHEN qualifying_exchange_request_id IS NOT NULL THEN 'legacy-sell'
                 ELSE 'legacy'
             END
             WHERE policy_version IS NULL"
        );

        $policyColumn = collect(Schema::getColumns('referral_qualifications'))
            ->firstWhere('name', 'policy_version');
        if ($policyColumn['nullable']) {
            Schema::table('referral_qualifications', function (Blueprint $table): void {
                $table->string('policy_version', 32)->nullable(false)->change();
            });
        }

        $this->ensureIndex(
            'referral_qualifications',
            'referral_qualifications_qualified_user_id_index',
            ['qualified_user_id'],
            false,
        );
        $this->ensureForeignKey();
        $this->ensureIndex(
            'referral_qualifications',
            'referral_qualifications_member_policy_unique',
            ['qualified_user_id', 'policy_version'],
            true,
        );
        $this->dropIndexIfExists('referral_qualifications', 'referral_qualifications_qualified_user_id_unique', true);
    }

    public function down(): void
    {
        if (Schema::hasTable('referral_qualifications')
            && Schema::hasColumn('referral_qualifications', 'policy_version')) {
            if (DB::table('referral_qualifications')->whereIn('policy_version', self::V2_POLICIES)->exists()) {
                throw new RuntimeException('Referral Commission V2 qualifications exist; refusing to remove them automatically.');
            }

            if (DB::table('referral_qualifications')
                ->select('qualified_user_id')
                ->groupBy('qualified_user_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists()) {
                throw new RuntimeException('Multiple referral qualifications exist for a customer; refusing to restore the legacy unique constraint.');
            }
        }

        if (! Schema::hasTable('referral_qualifications')) {
            return;
        }

        $this->ensureIndex(
            'referral_qualifications',
            'referral_qualifications_qualified_user_id_unique',
            ['qualified_user_id'],
            true,
        );
        $this->ensureForeignKey();
        $this->dropIndexIfExists('referral_qualifications', 'referral_qualifications_member_policy_unique', true);
        $this->dropColumnIfExists('referral_qualifications', 'policy_version');
        $this->dropIndexIfExists('referral_qualifications', 'referral_qualifications_qualified_user_id_index', false);
    }

    private function ensureForeignKey(): void
    {
        foreach (Schema::getForeignKeys('referral_qualifications') as $foreignKey) {
            $sameDefinition = $foreignKey['columns'] === ['qualified_user_id']
                && $foreignKey['foreign_table'] === 'users'
                && $foreignKey['foreign_columns'] === ['id'];
            if ($foreignKey['name'] === 'referral_qualifications_qualified_user_id_foreign' && ! $sameDefinition) {
                throw new RuntimeException('The referral qualification user foreign key exists with a different definition.');
            }
            if ($sameDefinition) {
                return;
            }
        }

        Schema::table('referral_qualifications', function (Blueprint $table): void {
            $table->foreign('qualified_user_id', 'referral_qualifications_qualified_user_id_foreign')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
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
};
