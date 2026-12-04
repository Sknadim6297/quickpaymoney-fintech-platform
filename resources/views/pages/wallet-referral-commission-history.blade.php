@extends('layouts.app')

@section('title', 'Quick PayMoney | Referral Commissions')

@section('font')
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
@endsection

@section('styles')
    <link href="{{ versioned_asset('assets/css/index.css') }}" rel="stylesheet">
    <link href="{{ versioned_asset('assets/css/portal.css') }}" rel="stylesheet">
    <link href="{{ versioned_asset('assets/css/profile-dashboard.css') }}" rel="stylesheet">
    <link href="{{ versioned_asset('assets/css/style.css') }}" rel="stylesheet">
    <link href="{{ versioned_asset('assets/css/member-wallet.css') }}" rel="stylesheet">
@endsection

@section('content')
    <div class="main-wrapper">
        @include('partials.home-header')

        <main class="content-area app-shell profile-dashboard wallet-area">
            <a class="profile-back-link" href="{{ route('wallet') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back to My Wallet</a>
            <h1 class="wallet-title">Referral Commissions</h1>

            <section class="portal-card wallet-history-card" id="referral-commission-history" aria-labelledby="referral-commission-history-title">
                <div class="wallet-section-heading">
                    <h2 id="referral-commission-history-title"><i class="bi bi-people" aria-hidden="true"></i> INR Commission Credits</h2>
                    <a class="wallet-details-link" href="{{ route('profile.referrals') }}">Referrals</a>
                </div>
                @forelse ($referralCredits as $credit)
                    <article class="wallet-history-item">
                        <div class="wallet-history-main">
                            <div><span class="wallet-history-label">Transaction type</span><strong>Referral Commission</strong></div>
                            <div><span class="wallet-history-label">Referral level</span><strong>Level {{ $credit->referralCommission->level }}</strong></div>
                            <div><span class="wallet-history-label">Amount (INR)</span><strong>{{ \App\Support\Money::formatInr((string) $credit->amount) }}</strong></div>
                            <div><span class="wallet-history-label">Credit date</span><strong>{{ $credit->created_at->timezone(config('app.timezone'))->format('M j, Y · H:i') }}</strong></div>
                            <div><span class="wallet-history-label">Transaction reference</span><strong class="wallet-history-wrap">Ledger #{{ $credit->id }}</strong></div>
                        </div>
                        <div class="wallet-history-footer">
                            <span class="portal-badge credited">Credited</span>
                            <a class="wallet-details-link" href="{{ route('profile.referrals') }}">Referral details <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        </div>
                    </article>
                @empty
                    <p class="wallet-empty">No referral commissions have been credited to your INR wallet yet.</p>
                @endforelse
                @if ($referralCredits->hasPages())
                    <div class="wallet-pagination">{{ $referralCredits->links() }}</div>
                @endif
            </section>
        </main>

        @include('partials.bottom-nav', ['active' => 'wallet-referrals', 'appShell' => true])
    </div>
@endsection
