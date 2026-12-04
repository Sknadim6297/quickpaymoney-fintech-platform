<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class ReferralQualification extends Model
{
    protected $fillable = [
        'qualified_user_id',
        'policy_version',
        'qualifying_withdrawal_id',
        'qualifying_exchange_request_id',
        'qualifying_deposit_id',
        'cumulative_usdt_equivalent',
        'threshold_usdt',
        'earning_threshold_usdt',
        'withdrawal_threshold_usdt',
        'unlock_exchange_request_id',
        'qualified_at',
        'unlocked_at',
    ];

    protected function casts(): array
    {
        return [
            'cumulative_usdt_equivalent' => 'decimal:8',
            'threshold_usdt' => 'decimal:8',
            'earning_threshold_usdt' => 'decimal:8',
            'withdrawal_threshold_usdt' => 'decimal:8',
            'qualified_at' => 'datetime',
            'unlocked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $qualification): void {
            if ($qualification->policy_version === null) {
                $qualification->policy_version = $qualification->qualifying_deposit_id !== null
                    ? 'legacy-deposit'
                    : ($qualification->qualifying_exchange_request_id !== null ? 'legacy-sell' : 'legacy');
            }
        });

        static::updating(function (self $qualification): void {
            foreach ([
                'qualified_user_id',
                'policy_version',
                'qualifying_withdrawal_id',
                'qualifying_exchange_request_id',
                'qualifying_deposit_id',
                'cumulative_usdt_equivalent',
                'threshold_usdt',
                'earning_threshold_usdt',
                'withdrawal_threshold_usdt',
                'qualified_at',
            ] as $attribute) {
                if ($qualification->isDirty($attribute)) {
                    throw new LogicException('Referral qualification earning details are immutable.');
                }
            }
            if ($qualification->isDirty('unlock_exchange_request_id')
                && $qualification->getRawOriginal('unlock_exchange_request_id') !== null) {
                throw new LogicException('A referral commission unlock reference cannot be changed once recorded.');
            }
            if ($qualification->isDirty('unlocked_at')
                && $qualification->getRawOriginal('unlocked_at') !== null) {
                throw new LogicException('A referral commission unlock timestamp cannot be changed once recorded.');
            }
        });
        static::deleting(fn () => throw new LogicException('Referral qualification records are immutable.'));
    }

    public function qualifiedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'qualified_user_id');
    }

    public function qualifyingWithdrawal(): BelongsTo
    {
        return $this->belongsTo(WithdrawalRequest::class, 'qualifying_withdrawal_id');
    }

    public function qualifyingExchangeRequest(): BelongsTo
    {
        return $this->belongsTo(ExchangeRequest::class, 'qualifying_exchange_request_id');
    }

    public function qualifyingDeposit(): BelongsTo
    {
        return $this->belongsTo(Deposit::class, 'qualifying_deposit_id');
    }

    public function unlockExchangeRequest(): BelongsTo
    {
        return $this->belongsTo(ExchangeRequest::class, 'unlock_exchange_request_id');
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(ReferralCommission::class);
    }
}
