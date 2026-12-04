@extends('layouts.app')

@section('title', 'Quick PayMoney | My Wallet')

@section('font')
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
@endsection

@section('styles')
    <link href="{{ asset('assets/css/index.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/portal.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/profile-dashboard.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/wallet.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/style.css') }}" rel="stylesheet">
@endsection

@section('content')
    <div class="main-wrapper">
        @include('partials.home-header')

        <main class="content-area app-shell profile-dashboard wallet-area">
            <h1 class="wallet-title">My Wallet</h1>

            <section class="profile-balance-panel wallet-balances" aria-label="Wallet balances">
                <article class="profile-balance-card wallet-balance-card">
                    <span class="profile-balance-icon"><i class="bi bi-currency-dollar" aria-hidden="true"></i></span>
                    <span class="profile-balance-label">USD Balance</span>
                    <strong>{{ \App\Support\Money::formatUsd((string) $user->balance) }}</strong>
                </article>
                <article class="profile-balance-card wallet-balance-card wallet-inr-card">
                    <span class="profile-balance-icon"><i class="bi bi-currency-rupee" aria-hidden="true"></i></span>
                    <span class="profile-balance-label">INR Balance</span>
                    <strong>{{ \App\Support\Money::formatInr($displayedInrBalance) }}</strong>
                    @if ($referralEarnings['has_locked_commission'])
                        <small class="wallet-balance-note">Includes {{ \App\Support\Money::formatInr($referralEarnings['locked_commission']) }} locked · Withdrawable {{ \App\Support\Money::formatInr($spendableInr) }}</small>
                    @endif
                </article>
                @if ((float) $user->demo_usdt_balance > 0)
                    <article class="profile-balance-card wallet-balance-card">
                        <span class="profile-balance-icon"><i class="bi bi-flask" aria-hidden="true"></i></span>
                        <span class="profile-balance-label">DEMO USDT (not withdrawable or exchangeable)</span>
                        <strong>{{ \App\Support\Money::formatUsdt((string) $user->demo_usdt_balance) }}</strong>
                    </article>
                @endif
            </section>

            <section class="wallet-referral-earnings" aria-labelledby="wallet-referral-earnings-title">
                <header class="wallet-section-heading">
                    <h2 id="wallet-referral-earnings-title"><i class="bi bi-people-fill" aria-hidden="true"></i> Referral Earnings</h2>
                </header>
                <div class="wallet-referral-metrics" aria-label="Referral commission summary">
                    <article class="wallet-referral-metric">
                        <span>Total Referral Earnings</span>
                        <strong>{{ \App\Support\Money::formatInr($referralEarnings['total_earned']) }}</strong>
                    </article>
                    <article class="wallet-referral-metric wallet-referral-metric-locked">
                        <span>Locked Referral Commission</span>
                        <strong>{{ \App\Support\Money::formatInr($referralEarnings['locked_commission']) }}</strong>
                    </article>
                    <article class="wallet-referral-metric">
                        <span>Available Referral Commission</span>
                        <strong>{{ \App\Support\Money::formatInr($referralEarnings['available_commission']) }}</strong>
                    </article>
                </div>
                <div class="wallet-referral-unlock" aria-label="Withdrawal unlock progress">
                    <div class="wallet-referral-unlock-row">
                        <span>Withdrawal Unlock Progress</span>
                        <strong>{{ \App\Support\Money::formatUsdt($referralEarnings['unlock_progress_usdt']) }} / {{ \App\Support\Money::formatUsdt($referralEarnings['unlock_threshold_usdt']) }} USDT ({{ $referralEarnings['unlock_progress_percent'] }}%)</strong>
                    </div>
                    <progress
                        class="wallet-referral-progress"
                        max="{{ $referralEarnings['unlock_threshold_usdt'] }}"
                        value="{{ $referralEarnings['unlock_progress_usdt'] }}"
                        aria-label="Referral commission unlock progress"
                    >{{ \App\Support\Money::formatUsdt($referralEarnings['unlock_progress_usdt']) }} / {{ \App\Support\Money::formatUsdt($referralEarnings['unlock_threshold_usdt']) }} USDT</progress>
                    <div class="wallet-referral-unlock-row">
                        <span>Remaining Eligible Sell Volume</span>
                        <strong>{{ \App\Support\Money::formatUsdt($referralEarnings['unlock_remaining_usdt']) }} USDT</strong>
                    </div>
                    @if ($referralEarnings['has_locked_commission'])
                        <p class="wallet-inline-notice">Locked referral commission is shown in your INR balance, but it cannot be withdrawn until unlock progress reaches 500 USDT.</p>
                    @endif
                </div>
                <a class="wallet-referral-dashboard-link" href="{{ route('profile.referrals') }}">
                    <span>Open Referral Dashboard</span>
                    <i class="bi bi-arrow-right" aria-hidden="true"></i>
                </a>
            </section>

            <div class="profile-primary-actions wallet-primary-actions">
                <a class="profile-action-button profile-bank-action" href="{{ route('deposit.create') }}">
                    <i class="bi bi-plus-circle" aria-hidden="true"></i><span>Add Funds</span><i class="bi bi-arrow-right" aria-hidden="true"></i>
                </a>
                @if ($canWithdraw)
                    <a class="profile-action-button profile-sell-action wallet-withdraw-action" href="{{ route('wallet.withdrawals.create') }}">
                        <i class="bi bi-bank" aria-hidden="true"></i><span>Withdraw INR</span><i class="bi bi-arrow-right" aria-hidden="true"></i>
                    </a>
                @else
                    <button class="profile-action-button wallet-disabled-action" type="button" disabled>
                        <i class="bi bi-bank" aria-hidden="true"></i><span>Withdraw INR</span><i class="bi bi-arrow-right" aria-hidden="true"></i>
                    </button>
                    @if ($referralEarnings['has_locked_commission'])
                        <p class="wallet-inline-notice">Your INR balance includes locked referral commission. Withdrawal unlocks at 500 USDT eligible sell volume.</p>
                    @else
                        <p class="wallet-inline-notice">No INR balance available for withdrawal.</p>
                    @endif
                @endif
            </div>

            <nav class="wallet-history-nav" aria-label="Wallet history">
                <a class="wallet-history-nav-item" href="{{ route('wallet.deposits') }}">
                    <span class="wallet-history-nav-icon"><i class="bi bi-arrow-down-left-circle" aria-hidden="true"></i></span>
                    <span class="wallet-history-nav-copy"><strong>Deposit History</strong><small>USDT deposits and transaction IDs</small></span>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </a>
                <a class="wallet-history-nav-item" href="{{ route('wallet.withdrawals.index') }}">
                    <span class="wallet-history-nav-icon"><i class="bi bi-arrow-up-right-circle" aria-hidden="true"></i></span>
                    <span class="wallet-history-nav-copy"><strong>Withdrawal History</strong><small>INR withdrawal requests</small></span>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </a>
                <a class="wallet-history-nav-item" href="{{ route('wallet.referral-commissions') }}">
                    <span class="wallet-history-nav-icon"><i class="bi bi-people" aria-hidden="true"></i></span>
                    <span class="wallet-history-nav-copy"><strong>Referral Commissions</strong><small>INR credits from referrals</small></span>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </a>
                <a class="wallet-history-nav-item" href="{{ route('profile.exchanges') }}">
                    <span class="wallet-history-nav-icon"><i class="bi bi-arrow-left-right" aria-hidden="true"></i></span>
                    <span class="wallet-history-nav-copy"><strong>Exchange History</strong><small>Sell requests and status</small></span>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </a>
            </nav>

            <p class="portal-status" role="status" data-pin-success-message hidden></p>
        </main>

        @include('partials.wallet-pin-modal', ['user' => $user, 'maskedEmail' => mb_substr($user->email, 0, 1).'***@'.substr(strstr($user->email, '@'), 1)])
        @include('partials.bottom-nav', ['active' => 'wallet', 'appShell' => true])
    </div>
@endsection
