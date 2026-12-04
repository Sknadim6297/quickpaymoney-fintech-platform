<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReferralSellAccrual extends Model
{
    use HasFactory;

    protected $fillable = [
        'triggering_exchange_request_id',
        'qualified_user_id',
        'beneficiary_user_id',
        'level',
        'referral_commission_id',
        'eligible_sell_usdt',
        'cumulative_sell_usdt',
        'configured_amount_per_1000_usdt',
        'configured_rate_per_usdt',
        'incremental_amount_inr',
        'policy_version',
    ];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'eligible_sell_usdt' => 'decimal:8',
            'cumulative_sell_usdt' => 'decimal:8',
            'configured_amount_per_1000_usdt' => 'decimal:2',
            'configured_rate_per_usdt' => 'decimal:8',
            'incremental_amount_inr' => 'decimal:2',
        ];
    }

    public function exchange(): BelongsTo
    {
        return $this->belongsTo(ExchangeRequest::class, 'triggering_exchange_request_id');
    }

    public function commission(): BelongsTo
    {
        return $this->belongsTo(ReferralCommission::class, 'referral_commission_id');
    }
}
