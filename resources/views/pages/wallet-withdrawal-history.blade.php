@extends('layouts.app')

@section('title', 'Quick PayMoney | Withdrawal History')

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
            <h1 class="wallet-title">Withdrawal History</h1>

            <section class="portal-card wallet-history-card" id="withdrawal-history" aria-labelledby="withdrawal-history-title">
                <div class="wallet-section-heading">
                    <h2 id="withdrawal-history-title"><i class="bi bi-arrow-up-right-circle" aria-hidden="true"></i> INR Withdrawals</h2>
                    <a class="wallet-details-link" href="{{ route('wallet.withdrawals.create') }}">Withdraw INR</a>
                </div>
                <form class="wallet-filters wallet-withdrawal-filter" method="GET" action="{{ route('wallet.withdrawals.index') }}">
                    <label class="visually-hidden" for="wallet-withdrawal-status">Filter withdrawals by status</label>
                    <select class="portal-input" id="wallet-withdrawal-status" name="withdrawal_status">
                        <option value="">All withdrawal statuses</option>
                        @foreach (\App\Models\WithdrawalRequest::STATUSES as $status)
                            <option value="{{ $status }}" @selected(request('withdrawal_status') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                    <button class="wallet-filter-button" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i><span>Filter</span></button>
                </form>

                @forelse ($withdrawals as $withdrawal)
                    <article class="wallet-history-item">
                        <div class="wallet-history-main">
                            <div><span class="wallet-history-label">Reference ID</span><strong>{{ $withdrawal->request_reference }}</strong></div>
                            <div><span class="wallet-history-label">Amount (INR)</span><strong>{{ \App\Support\Money::formatInr((string) $withdrawal->amount) }}</strong></div>
                            <div><span class="wallet-history-label">Payment Method</span><strong>{{ $withdrawal->payout_method === 'bank' ? 'Bank Account' : 'Cash' }}</strong></div>
                            @if ($withdrawal->payout_method === 'bank')
                                <div><span class="wallet-history-label">Bank</span><strong>{{ $withdrawal->bank_name }} · account {{ str_repeat('•', max(0, mb_strlen((string) $withdrawal->bank_account_number) - 4)).substr((string) $withdrawal->bank_account_number, -4) }}</strong></div>
                            @endif
                            <div><span class="wallet-history-label">Requested Date</span><strong>{{ $withdrawal->requested_at->format('M j, Y · H:i') }}</strong></div>
                        </div>
                        <div class="wallet-history-footer">
                            <span class="portal-badge {{ $withdrawal->status }}">{{ ucfirst($withdrawal->status) }}</span>
                            <a class="wallet-details-link" href="{{ route('wallet.withdrawals.show', $withdrawal) }}">Details <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                            @if ($withdrawal->status === 'completed')
                                <a class="wallet-details-link" href="{{ route('wallet.withdrawals.invoice', $withdrawal) }}">Download Invoice <i class="bi bi-download" aria-hidden="true"></i></a>
                            @endif
                        </div>
                    </article>
                @empty
                    <p class="wallet-empty">{{ request()->filled('withdrawal_status') ? 'No matching withdrawals.' : 'No withdrawal requests yet.' }}</p>
                @endforelse
                @if ($withdrawals->hasPages())
                    <div class="wallet-pagination">{{ $withdrawals->links() }}</div>
                @endif
            </section>
        </main>

        @include('partials.bottom-nav', ['active' => 'wallet-withdrawals', 'appShell' => true])
    </div>
@endsection
