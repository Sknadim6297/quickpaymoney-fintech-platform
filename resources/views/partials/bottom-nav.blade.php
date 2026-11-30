@php
    $active = $active ?? '';
@endphp
<nav class="bottom-nav {{ ! empty($appShell) ? 'app-shell' : '' }}" aria-label="Member navigation">
    <a href="{{ route('home') }}" class="nav-item {{ $active === 'home' ? 'active' : '' }}">
        <div class="nav-icon"><i class="bi bi-house-fill" aria-hidden="true"></i></div>
        <span>Home</span>
    </a>
    <a href="{{ route('exchange') }}" class="nav-item {{ $active === 'exchange' ? 'active' : '' }}">
        <div class="nav-icon"><i class="bi bi-arrow-left-right" aria-hidden="true"></i></div>
        <span>Exchange</span>
    </a>
    <a href="{{ route('wallet') }}" class="nav-item {{ in_array($active, ['wallet', 'wallet-deposits', 'wallet-withdrawals', 'wallet-referrals'], true) ? 'active' : '' }}">
        <div class="nav-icon"><i class="bi bi-wallet2" aria-hidden="true"></i></div>
        <span>Wallet</span>
    </a>
    <a href="{{ route('profile') }}" class="nav-item {{ $active === 'profile' ? 'active' : '' }}">
        <div class="nav-icon"><i class="bi bi-person-fill" aria-hidden="true"></i></div>
        <span>Profile</span>
    </a>
</nav>
