<?php

use Livewire\Component;
use Livewire\Attributes\Layout;


new #[Layout('layouts.guest')] class extends Component
{
    public $email = '';
    public $password = '';
    public $remember = false;

    public function login()
    {
        $this->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (auth()->attempt(['email' => $this->email, 'password' => $this->password], $this->remember)) {
            session()->regenerate();
            return redirect()->intended('/dashboard');
        }

        $this->addError('email', 'The provided credentials are incorrect.');
    }
};
?>
@push('styles')
<style>
    :root {
    --page: #f3f8f4;
    --card: #ffffff;
    --line: #d9e6dd;
    --ink: #0e1d15;
    --muted: #566b5e;
    --pri: #15803d;
    --pri-hover: #166534;
    --on-pri: #ffffff;
    --soft: #e3f4e8;
    --pri-ink: #15803d;
    --side: #0d3b29;
    --side-ink: #d3eadb;
    --side-muted: #8bb59d;
    --side-active: rgba(255, 255, 255, .13);
    --side-line: rgba(255, 255, 255, .1);
    --day: #b45309;
    --day-soft: #fdf0dc;
    --danger: #b91c1c;
    --warn: #b45309;
    color-scheme: light;
    --sidebar-w: 16rem;
    --topbar-h: 4rem;
    }

    :root[data-theme=dark] {
    --page: #0a120e;
    --card: #101b15;
    --line: #21322a;
    --ink: #e5f1e9;
    --muted: #8ea699;
    --pri: #4ade80;
    --pri-hover: #86efac;
    --on-pri: #052e16;
    --soft: rgba(74, 222, 128, .12);
    --pri-ink: #4ade80;
    --side: #07100c;
    --side-ink: #cfe3d7;
    --side-muted: #7d9a8b;
    --side-active: rgba(74, 222, 128, .14);
    --side-line: rgba(255, 255, 255, .07);
    --day: #fbbf24;
    --day-soft: rgba(251, 191, 36, .14);
    --danger: #f87171;
    --warn: #fbbf24;
    color-scheme: dark;
    }

    @media (prefers-color-scheme: dark) {
    :root:not([data-theme=light]) {
        --page: #0a120e;
        --card: #101b15;
        --line: #21322a;
        --ink: #e5f1e9;
        --muted: #8ea699;
        --pri: #4ade80;
        --pri-hover: #86efac;
        --on-pri: #052e16;
        --soft: rgba(74, 222, 128, .12);
        --pri-ink: #4ade80;
        --side: #07100c;
        --side-ink: #cfe3d7;
        --side-muted: #7d9a8b;
        --side-active: rgba(74, 222, 128, .14);
        --side-line: rgba(255, 255, 255, .07);
        --day: #fbbf24;
        --day-soft: rgba(251, 191, 36, .14);
        --danger: #f87171;
        --warn: #fbbf24;
        color-scheme: dark;
    }
    }
    .auth {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    min-height: 100dvh;
    background: var(--page);
    color: var(--ink);
    font: 14px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    }
    .auth-brand {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 2rem;
    padding: 3rem;
    overflow: hidden;
    background: radial-gradient(circle at 15% 10%, rgba(74, 222, 128, 0.2), transparent 45%), radial-gradient(circle at 90% 95%, rgba(74, 222, 128, 0.12), transparent 40%), var(--side);
    color: var(--side-ink);
    }
    .auth-brand .logo {
    display: inline-flex;
    align-items: center;
    gap: 0.75rem;
    color: #fff;
    font-size: 1.1rem;
    font-weight: 600;
    }
    .auth-brand .logo .mark {
    display: grid;
    place-items: center;
    width: 2.5rem;
    height: 2.5rem;
    border-radius: 0.6rem;
    background: var(--pri);
    color: var(--on-pri);
    }
    .auth-brand h2 {
    margin: 0 0 0.75rem;
    max-width: 22ch;
    color: #fff;
    font-size: 2rem;
    line-height: 1.2;
    font-weight: 600;
    }
    .auth-brand p {
    margin: 0;
    max-width: 40ch;
    color: var(--side-muted);
    }
    .auth-brand ul {
    display: grid;
    gap: 0.9rem;
    margin: 2rem 0 0;
    padding: 0;
    list-style: none;
    }
    .auth-brand li {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    }
    .auth-brand li .ic {
    display: grid;
    place-items: center;
    width: 2rem;
    height: 2rem;
    border-radius: 0.5rem;
    background: var(--side-active);
    color: var(--pri);
    }
    .auth-brand small {
    color: var(--side-muted);
    }
    .auth-panel {
    position: relative;
    display: grid;
    place-items: center;
    padding: 2rem 1.25rem;
    }
    .auth-panel .theme-toggle {
    position: absolute;
    top: 1rem;
    right: 1rem;
    }
    .auth-card {
    width: 100%;
    max-width: 26rem;
    }
    .auth-card h1 {
    margin: 0;
    font-size: 1.6rem;
    font-weight: 600;
    }
    .auth-card .lead {
    margin: 0.35rem 0 1.75rem;
    color: var(--muted);
    }
    .auth-card .help {
    margin: 1.5rem 0 0;
    text-align: center;
    color: var(--muted);
    }

    .field {
    margin-bottom: 1rem;
    }
    .field label {
    display: block;
    margin-bottom: 0.35rem;
    font-weight: 500;
    }
    .field .control {
    position: relative;
    }
    .field .error {
    margin: 0.35rem 0 0;
    color: var(--danger);
    font-size: 0.85rem;
    }

    .input {
    width: 100%;
    padding: 0.7rem 0.85rem;
    border: 1px solid var(--line);
    border-radius: 0.6rem;
    background: var(--card);
    color: var(--ink);
    font: inherit;
    }
    .input::placeholder {
    color: var(--muted);
    }
    .input:focus-visible {
    outline: 2px solid var(--pri);
    outline-offset: 1px;
    border-color: var(--pri);
    }
    .input.is-invalid {
    border-color: var(--danger);
    }
    .input.has-toggle {
    padding-right: 2.75rem;
    }

    .reveal {
    position: absolute;
    top: 50%;
    right: 0.4rem;
    transform: translateY(-50%);
    display: grid;
    place-items: center;
    width: 2.1rem;
    height: 2.1rem;
    border: 0;
    border-radius: 0.4rem;
    background: transparent;
    color: var(--muted);
    cursor: pointer;
    }
    .reveal:hover {
    background: var(--soft);
    color: var(--ink);
    }

    .row-between {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    margin-bottom: 1.25rem;
    }

    .check {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    cursor: pointer;
    }
    .check input {
    width: 1rem;
    height: 1rem;
    accent-color: var(--pri);
    }

    .link {
    color: var(--pri-ink);
    font-weight: 500;
    text-decoration: none;
    }
    .link:hover {
    text-decoration: underline;
    }

    .alert {
    margin-bottom: 1rem;
    padding: 0.7rem 0.85rem;
    border-radius: 0.6rem;
    border: 1px solid rgba(185, 28, 28, 0.35);
    background: rgba(185, 28, 28, 0.08);
    color: var(--danger);
    }

    .btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0.5rem;
    padding: 0.75rem 1rem;
    border: 1px solid transparent;
    border-radius: 0.6rem;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
    }
    .btn:focus-visible {
    outline: 2px solid var(--pri);
    outline-offset: 2px;
    }
    .btn-primary {
    background: var(--pri);
    color: var(--on-pri);
    }
    .btn-primary:hover {
    background: var(--pri-hover);
    }
    .btn-block {
    width: 100%;
    }
    .btn-icon {
    width: 2.4rem;
    height: 2.4rem;
    padding: 0;
    background: transparent;
    color: var(--ink);
    border-color: var(--line);
    }
    .btn-icon:hover {
    background: var(--soft);
    }
    .btn[disabled] {
    opacity: 0.7;
    cursor: progress;
    }

    .theme-toggle .moon {
    display: inline;
    }

    .theme-toggle .sun {
    display: none;
    }

    :root[data-theme=dark] .theme-toggle .moon {
    display: none;
    }
    :root[data-theme=dark] .theme-toggle .sun {
    display: inline;
    }

    .spinner {
    width: 1rem;
    height: 1rem;
    border: 2px solid currentColor;
    border-right-color: transparent;
    border-radius: 50%;
    animation: spin 0.7s linear infinite;
    }

    @keyframes spin {
    to {
        transform: rotate(360deg);
    }
    }
    @media (max-width: 62rem) {
    .auth {
        grid-template-columns: 1fr;
    }
    .auth-brand {
        padding: 1.5rem;
    }
    .auth-brand h2 {
        font-size: 1.4rem;
    }
    .auth-brand ul, .auth-brand small {
        display: none;
    }
    }

    :root{padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px)}
    html{scroll-padding-top:env(safe-area-inset-top,0px)}
    .auth{min-height:calc(100dvh - env(safe-area-inset-top,0px) - env(safe-area-inset-bottom,0px))}
    body{margin:0;background:var(--page)}
    .demo{margin-top:1rem;padding:.6rem .8rem;border:1px dashed var(--line);border-radius:.6rem;color:var(--muted);font-size:.85rem}
    .demo code{color:var(--ink)}
    .ok{margin-bottom:1rem;padding:.7rem .85rem;border-radius:.6rem;border:1px solid var(--pri);background:var(--soft);color:var(--pri-ink)}
</style>
@endpush
<main class="auth">
    <section class="auth-brand">
        <div class="logo">
            <span class="mark">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="4" y="3" width="16" height="18" rx="1.5"/>
                    <path d="M9 8h.01M15 8h.01M9 12h.01M15 12h.01M10 21v-4h4v4"/>
                </svg>
            </span>
            Resort ERP
        </div>
        <div>
            <h2>Run your resort from one place</h2>
            <p>Reservations, rooms, rates and guest billing for every branch.</p>
            <ul>
                <li>
                    <span class="ic">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="5" width="18" height="16" rx="2"/>
                            <path d="M3 10h18M8 3v4M16 3v4"/>
                        </svg>
                    </span>
                    Night and day-stay bookings
                </li>
                <li>
                    <span class="ic">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/>
                            <path d="M9 8h6M9 12h6"/>
                        </svg>
                    </span>
                    One folio for every charge
                </li>
                <li>
                    <span class="ic">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="4" y="3" width="16" height="18" rx="1.5"/>
                            <path d="M9 8h.01M15 8h.01M9 12h.01M15 12h.01M10 21v-4h4v4"/>
                        </svg>
                    </span>
                    Multiple branches, one login
                </li>
            </ul>
        </div>
        <small>&copy; 2026 Resort ERP</small>
    </section>
    <section class="auth-panel">
        <button type="button" class="btn btn-icon theme-toggle" id="tt" aria-label="Toggle dark mode">
            <span class="moon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>
                </svg>
            </span>
            <span class="sun">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="4"/>
                    <path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>
                </svg>
            </span>
        </button>
        <form class="auth-card" id="f" wire:submit.prevent="login" novalidate>
            <h1>Welcome back</h1><p class="lead">Sign in to continue to your dashboard.</p>
            <div id="msg" hidden></div>
            <div class="field">
                <label for="email">Email</label><input id="email" type="email" class="input @error('email') is-invalid @enderror" autocomplete="username" placeholder="you@resort.com" wire:model="email" required>
                @error('email')
                    <p class="error">{{ $message }}</p>
                @enderror
            </div>
            <div class="field">
                <label for="pw">Password</label>
                <div class="control">
                    <input id="pw" type="password" class="input has-toggle @error('password') is-invalid @enderror" autocomplete="current-password" placeholder="Your password" wire:model="password" required>
                    <button type="button" class="reveal" id="rv" aria-label="Show password" aria-pressed="false">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>
                @error('password')
                    <p class="error">{{ $message }}</p>
                @enderror
            </div>
            <div class="row-between">
                <label class="check" for="remember">
                    <input type="checkbox" id="remember" wire:model="remember"> Remember me
                </label>
                <a class="link" href="#login">Forgot password?</a>
            </div>
            <button type="submit" class="btn btn-primary btn-block" id="sb">
                <span class="spinner" id="sp" hidden></span>
                <span id="st">Sign in</span>
            </button>
            <p class="help">Need access? Ask your branch manager to add you.</p>
            <p class="demo">Demo account: <code>demo@resort.test</code> / <code>password</code>. Anything else shows the error state.</p>
        </form>
    </section>
    
    <script>
        const $=s=>document.querySelector(s),root=document.documentElement;

        try{
            const t=localStorage.getItem('theme');if(t)root.dataset.theme=t
        }catch(e){}

        $('#tt').onclick=()=>{
            const d=root.dataset.theme==='dark'||(!root.dataset.theme&&matchMedia('(prefers-color-scheme: dark)').matches),n=d?'light':'dark';
            root.dataset.theme=n;
            try{
                localStorage.setItem('theme',n)
            }catch(e){}
        };

        $('#rv').onclick=()=>{
            const p=$('#pw'),s=p.type==='password';
            p.type=s?'text':'password';
            $('#rv').setAttribute('aria-pressed',s);
            $('#rv').setAttribute('aria-label',s?'Hide password':'Show password')
        };
    </script>
</main>