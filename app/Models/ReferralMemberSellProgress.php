<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReferralMemberSellProgress extends Model
{
    use HasFactory;

    protected $fillable = [
        'qualified_user_id',
        'cumulative_eligible_sell_usdt',
        'earning_threshold_usdt',
        'entitled_inr_by_level',
        'withdrawal_threshold_usdt',
        'qualified_at',
    ];

    protected function casts(): array
    {
        return [
            'cumulative_eligible_sell_usdt' => 'decimal:8',
            'earning_threshold_usdt' => 'decimal:8',
            'entitled_inr_by_level' => 'array',
            'withdrawal_threshold_usdt' => 'decimal:8',
            'qualified_at' => 'datetime',
        ];
    }

    public function qualifiedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'qualified_user_id');
    }
}
