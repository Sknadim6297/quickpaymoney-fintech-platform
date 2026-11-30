<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deposit_settings', function (Blueprint $table): void {
            $table->string('token_contract_address', 128)->nullable()->change();
            $table->string('receiving_wallet_address', 128)->nullable()->change();
            $table->string('network_name', 40)->default('TRC20')->change();
            $table->string('blockchain', 80)->default('TRON Network')->change();
        });

        Schema::table('deposits', function (Blueprint $table): void {
            $table->string('token_contract_address', 128)->nullable()->change();
            $table->string('receiving_wallet_address', 128)->nullable()->change();
            $table->string('transaction_hash', 128)->nullable()->change();
        });

        if (Schema::hasTable('deposit_settings')) {
            DB::table('deposit_settings')
                ->where(function ($query): void {
                    $query->where('network_name', 'BEP20')
                        ->orWhere('blockchain', 'BNB Smart Chain')
                        ->orWhereNull('network_name')
                        ->orWhereNull('blockchain');
                })
                ->update([
                    'network_name' => 'TRC20',
                    'blockchain' => 'TRON Network',
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('deposit_settings', function (Blueprint $table): void {
            $table->string('token_contract_address', 42)->nullable()->change();
            $table->string('receiving_wallet_address', 42)->nullable()->change();
            $table->string('network_name', 40)->default('BEP20')->change();
            $table->string('blockchain', 80)->default('BNB Smart Chain')->change();
        });

        Schema::table('deposits', function (Blueprint $table): void {
            $table->string('token_contract_address', 42)->nullable()->change();
            $table->string('receiving_wallet_address', 42)->nullable()->change();
            $table->string('transaction_hash', 66)->nullable()->change();
        });

        if (Schema::hasTable('deposit_settings')) {
            DB::table('deposit_settings')
                ->where('network_name', 'TRC20')
                ->where('blockchain', 'TRON Network')
                ->update([
                    'network_name' => 'BEP20',
                    'blockchain' => 'BNB Smart Chain',
                ]);
        }
    }
};
