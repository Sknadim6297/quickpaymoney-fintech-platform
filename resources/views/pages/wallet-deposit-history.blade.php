@extends('layouts.app')

@section('title', 'Quick PayMoney | Deposit History')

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
            <h1 class="wallet-title">Deposit History</h1>

            <section class="portal-card wallet-history-card" id="deposit-history" aria-labelledby="deposit-history-title">
                <div class="wallet-section-heading">
                    <h2 id="deposit-history-title"><i class="bi bi-arrow-down-left-circle" aria-hidden="true"></i> USDT Deposits</h2>
                    <a class="wallet-details-link" href="{{ route('deposit.create') }}">Add Funds</a>
                </div>
                <form class="wallet-filters" method="GET" action="{{ route('wallet.deposits') }}" role="search">
                    <label class="visually-hidden" for="wallet-search">Search deposit ID or transaction hash</label>
                    <input class="portal-input" id="wallet-search" type="search" name="search" value="{{ request('search') }}" maxlength="150" placeholder="Search deposit ID or transaction hash">
                    <label class="visually-hidden" for="wallet-deposit-status">Filter deposits by status</label>
                    <select class="portal-input" id="wallet-deposit-status" name="status">
                        <option value="">All deposit statuses</option>
                        @foreach (\App\Models\Deposit::STATUSES as $status)
                            <option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst($status) }}</option>
                        @endforeach
                    </select>
                    <button class="wallet-filter-button" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span>Filter</span></button>
                </form>

                @forelse ($deposits as $deposit)
                    <article class="wallet-history-item">
                        <div class="wallet-history-main">
                            <div><span class="wallet-history-label">Deposit ID</span><strong>{{ $deposit->deposit_id }}</strong></div>
                            <div><span class="wallet-history-label">Amount (USDT)</span><strong>{{ \App\Support\Money::formatUsdt((string) $deposit->amount) }} USDT{{ $deposit->is_demo ? ' (DEMO)' : '' }}</strong></div>
                            <div><span class="wallet-history-label">Network</span><strong>{{ $deposit->network_name ?? '—' }}</strong></div>
                            <div><span class="wallet-history-label">{{ $deposit->transaction_hash ? 'Transaction Hash' : 'Transaction' }}</span><strong class="wallet-history-wrap">{{ $deposit->transaction_hash ?? $deposit->transaction_reference ?? 'Not submitted' }}</strong></div>
                            <div><span class="wallet-history-label">Date</span><strong>{{ $deposit->submitted_at->format('M j, Y · H:i') }}</strong></div>
                        </div>
                        <div class="wallet-history-footer">
                            <span class="portal-badge {{ $deposit->status }}">{{ $deposit->customerStatusLabel() }}</span>
                            <a class="wallet-details-link" href="{{ route('deposits.show', $deposit) }}">Details <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                        </div>
                        @if ($deposit->status === 'rejected' && $deposit->rejection_reason)
                            <p class="wallet-history-note">{{ $deposit->rejection_reason }}</p>
                        @endif
                    </article>
                @empty
                    <p class="wallet-empty">{{ request()->filled('search') || request()->filled('status') ? 'No matching deposits.' : 'No deposits yet.' }}</p>
                @endforelse
                @if ($deposits->hasPages())
                    <div class="wallet-pagination">{{ $deposits->links() }}</div>
                @endif
            </section>
        </main>

        @include('partials.bottom-nav', ['active' => 'wallet-deposits', 'appShell' => true])
    </div>
@endsection
