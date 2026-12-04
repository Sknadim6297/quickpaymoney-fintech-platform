<?php

namespace App\Http\Controllers;

use App\Models\Deposit;
use App\Models\WithdrawalRequest;
use App\Services\ReferralCommissionService;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WalletController extends Controller
{
    public function __invoke(Request $request, ReferralCommissionService $referralCommissions): View
    {
        $user = $request->user('web');
        abort_unless($user?->role === 'user', 403);

        $spendableInr = (string) $user->inr_balance;
        $canWithdraw = Decimal::compare($spendableInr, '0', 2) > 0;
        $referralEarnings = $referralCommissions->beneficiaryEarningsSummary($user);
        $displayedInrBalance = Decimal::add($spendableInr, $referralEarnings['locked_commission'], 2);

        return view('pages.wallet', [
            'user' => $user,
            'canWithdraw' => $canWithdraw,
            'spendableInr' => $spendableInr,
            'displayedInrBalance' => $displayedInrBalance,
            'referralEarnings' => $referralEarnings,
        ]);
    }

    public function deposits(Request $request): View
    {
        $user = $request->user('web');
        abort_unless($user?->role === 'user', 403);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(Deposit::STATUSES)],
        ]);

        $deposits = $user->deposits()
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('deposit_id', 'like', '%'.$search.'%')
                        ->orWhere('transaction_reference', 'like', '%'.$search.'%')
                        ->orWhere('transaction_hash', 'like', '%'.$search.'%');
                });
            })
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->latest('submitted_at')
            ->paginate(10)
            ->withQueryString();

        return view('pages.wallet-deposit-history', [
            'user' => $user,
            'deposits' => $deposits,
        ]);
    }

    public function withdrawals(Request $request): View
    {
        $user = $request->user('web');
        abort_unless($user?->role === 'user', 403);

        $filters = $request->validate([
            'withdrawal_status' => ['nullable', Rule::in(WithdrawalRequest::STATUSES)],
        ]);

        $withdrawals = $user->withdrawalRequests()
            ->when($filters['withdrawal_status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->latest('requested_at')
            ->paginate(10)
            ->withQueryString();

        return view('pages.wallet-withdrawal-history', [
            'user' => $user,
            'withdrawals' => $withdrawals,
        ]);
    }

    public function referralCommissions(Request $request): View
    {
        $user = $request->user('web');
        abort_unless($user?->role === 'user', 403);

        $referralCredits = $user->inrLedgerEntries()
            ->where('source_type', 'referral_commission')
            ->where('entry_type', 'credit')
            ->whereHas('referralCommission', fn ($query) => $query->where('status', 'credited'))
            ->with('referralCommission')
            ->latest('created_at')
            ->paginate(10)
            ->withQueryString();

        return view('pages.wallet-referral-commission-history', [
            'user' => $user,
            'referralCredits' => $referralCredits,
        ]);
    }
}
