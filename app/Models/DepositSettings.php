<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DepositSettings extends Model
{
    /**
     * Singleton primary key assigned by the application. The column is not AUTO_INCREMENT.
     * MySQL and MariaDB return 0 from LAST_INSERT_ID() for that insert, which makes a reload look for the wrong row.
     */
    public $incrementing = false;

    protected $fillable = [
        'id',
        'qr_path',
        'logo_path',
        'recipient_name',
        'instructions',
        'network_name',
        'blockchain',
        'token_contract_address',
        'receiving_wallet_address',
        'minimum_amount',
        'is_enabled',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'minimum_amount' => 'decimal:8',
            'is_enabled' => 'boolean',
        ];
    }

    public static function isManagedQrPath(?string $path): bool
    {
        return is_string($path) && preg_match('~\Adeposits/qr/[A-Za-z0-9._-]+\z~D', $path) === 1;
    }

    public static function isManagedLogoPath(?string $path): bool
    {
        return is_string($path) && preg_match('~\Adeposits/logos/[A-Za-z0-9._-]+\z~D', $path) === 1;
    }

    public function hasActivePaymentSettings(bool $qrImageAvailable = false): bool
    {
        return $this->depositsAreEnabled();
    }

    public function depositsAreEnabled(): bool
    {
        return (bool) $this->is_enabled;
    }

    public function hasActiveTrc20Settings(bool $logoImageAvailable = false, bool $qrImageAvailable = false): bool
    {
        return $this->depositsAreEnabled();
    }

    public function canAcceptSafeDeposits(): bool
    {
        return $this->depositsAreEnabled()
            && filled($this->receiving_wallet_address);
    }

    /**
     * @return list<string>
     */
    public function unsafeDepositReasons(): array
    {
        if (! $this->depositsAreEnabled()) {
            return ['Deposits are disabled in admin deposit settings.'];
        }

        $reasons = [];

        if (! filled($this->receiving_wallet_address)) {
            $reasons[] = 'Receiving wallet address is missing.';
        }

        return $reasons;
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
