<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>@yield('title') | {{ $branch->name }}</title>
        @vite(['resources/css/app.css'])
        <style>
            @page {
                size: letter;
                margin: 0.45in;
            }

            body {
                margin: 0;
                background: #edf0f3;
                color: #283548;
                font-family: Arial, sans-serif;
            }

            .document-sheet {
                --document-ink: #243248;
                --document-muted: #657184;
                --document-navy: #203552;
                --document-gold: #a8844b;
                --document-border: #d9dfe7;

                width: min(100% - 2rem, 8.5in);
                min-height: 10in;
                margin: 2rem auto;
                background: #fff;
                box-shadow: 0 12px 35px rgb(15 23 42 / 12%);
            }

            .document-brand-bar {
                height: 0.28rem;
                background: linear-gradient(90deg, #203552 0 92%, #a8844b 92% 100%);
            }

            .document-page-content {
                padding: 2rem 2.25rem 1.5rem;
            }

            .document-sheet .text-ink {
                color: var(--document-ink) !important;
            }

            .document-sheet .text-muted {
                color: var(--document-muted) !important;
            }

            .document-sheet .text-brand {
                color: var(--document-gold) !important;
            }

            .document-sheet .bg-brand-soft {
                background: #f3efe7 !important;
            }

            .document-sheet .border-border {
                border-color: var(--document-border) !important;
            }

            .document-sheet h1,
            .document-sheet h2,
            .document-wordmark {
                color: var(--document-navy);
                font-family: Georgia, "Times New Roman", serif;
                font-weight: 600;
            }

            .document-sheet h1 {
                letter-spacing: -0.02em;
            }

            .document-wordmark {
                font-size: 1.2rem;
                line-height: 1.25;
            }

            .document-identity {
                display: flex;
                align-items: center;
                gap: 1rem;
            }

            .document-logo {
                display: flex;
                width: 1.65in;
                height: 0.78in;
                flex: 0 0 auto;
                align-items: center;
                justify-content: center;
            }

            .document-logo img {
                display: block;
                max-width: 100%;
                max-height: 100%;
                object-fit: contain;
            }

            .document-logo-placeholder {
                display: flex;
                width: 0.7in;
                height: 0.7in;
                align-items: center;
                justify-content: center;
                border: 1px solid var(--document-gold);
                color: var(--document-navy);
                font-family: Georgia, "Times New Roman", serif;
                font-size: 1.15rem;
                font-weight: 700;
                letter-spacing: 0.08em;
            }

            .document-header-details {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 0.4rem 1rem;
                margin-top: 0.65rem;
            }

            .document-header-detail {
                display: flex;
                min-width: 0;
                flex-direction: column;
                gap: 0.15rem;
                border-inline-start: 2px solid var(--document-gold);
                padding-inline-start: 0.55rem;
            }

            .document-header-detail-address {
                grid-column: 1 / -1;
            }

            .document-header-detail-label {
                color: var(--document-navy);
                font-size: 0.62rem;
                font-weight: 700;
                letter-spacing: 0.07em;
                text-transform: uppercase;
            }

            .document-header-detail-value {
                overflow-wrap: anywhere;
                color: var(--document-muted);
                font-size: 0.7rem;
                line-height: 1.35;
            }

            .document-footer {
                margin-top: 2rem;
                border-top: 1px solid var(--document-border);
                padding-top: 1rem;
                color: var(--document-muted);
                font-size: 0.7rem;
            }

            .document-footer-details {
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 0.65rem 1rem;
                margin-top: 0.25rem;
            }

            .document-footer-detail {
                display: flex;
                min-width: 0;
                flex-direction: column;
                gap: 0.15rem;
                border-inline-start: 2px solid var(--document-gold);
                padding-inline-start: 0.55rem;
            }

            .document-footer-detail-address {
                grid-column: 1 / -1;
            }

            .document-footer-detail-label {
                color: var(--document-navy);
                font-size: 0.62rem;
                font-weight: 700;
                letter-spacing: 0.07em;
                text-transform: uppercase;
            }

            .document-footer-detail-value {
                overflow-wrap: anywhere;
                color: var(--document-muted);
                font-size: 0.65rem;
                line-height: 1.35;
            }

            .document-table {
                width: 100%;
                border-collapse: collapse;
            }

            .document-table th {
                background: #edf1f5;
                color: #3e4c61;
                font-size: 0.7rem;
                font-weight: 700;
                letter-spacing: 0.08em;
                padding: 0.65rem 0.55rem;
                text-align: left;
                text-transform: uppercase;
            }

            .document-table tbody tr:nth-child(even) td {
                background: #fafbfd;
            }

            .document-table td {
                border-bottom: 1px solid #e3e7ed;
                padding: 0.7rem 0.55rem;
                vertical-align: top;
            }

            .document-total {
                border-inline-start: 3px solid #a8844b;
                background: #f5f2eb;
            }

            .document-toolbar .phase1-button-primary {
                background: #203552;
            }

            .document-toolbar .phase1-button-primary:hover {
                background: #304968;
            }

            .document-toolbar .phase1-button-secondary {
                border-color: #cbd3dd;
                background: #fff;
            }

            @media print {
                body {
                    background: #fff;
                    print-color-adjust: exact;
                    -webkit-print-color-adjust: exact;
                }

                .document-toolbar {
                    display: none !important;
                }

                .document-sheet {
                    width: auto;
                    min-height: 0;
                    margin: 0;
                    box-shadow: none;
                }

                .document-page-content {
                    padding: 0;
                }

                .document-keep-together {
                    break-inside: avoid;
                }

                .document-footer {
                    break-inside: avoid;
                }
            }

            @media screen and (max-width: 640px) {
                .document-header-details {
                    grid-template-columns: 1fr;
                }

                .document-header-detail-address {
                    grid-column: auto;
                }

                .document-footer-details {
                    grid-template-columns: repeat(2, minmax(0, 1fr));
                }
            }
        </style>
    </head>
    <body>
        <div class="document-toolbar mx-auto flex w-full max-w-4xl items-center justify-between gap-3 px-4 py-4">
            <a class="phase1-button phase1-button-secondary" href="@yield('back-url', route('dashboard'))">@yield('back-label', 'Back')</a>
            <button class="phase1-button phase1-button-primary" type="button" onclick="window.print()">Print / Save as PDF</button>
        </div>

        <main class="document-sheet">
            <div class="document-brand-bar"></div>
            <div class="document-page-content">
                <header class="mb-8 flex items-start justify-between gap-6 border-b border-border pb-5">
                    <div class="flex min-w-0 flex-col gap-1">
                        <p class="document-wordmark">{{ $branch->name }}</p>
                        @if ($branch->address || $branch->phone || $branch->email)
                            <div class="document-header-details">
                                @if ($branch->address)
                                    <div class="document-header-detail document-header-detail-address">
                                        <span class="document-header-detail-label">Address</span>
                                        <span class="document-header-detail-value">{{ $branch->address }}</span>
                                    </div>
                                @endif
                                @if ($branch->phone)
                                    <div class="document-header-detail">
                                        <span class="document-header-detail-label">Phone</span>
                                        <span class="document-header-detail-value">{{ $branch->phone }}</span>
                                    </div>
                                @endif
                                @if ($branch->email)
                                    <div class="document-header-detail">
                                        <span class="document-header-detail-label">Email</span>
                                        <span class="document-header-detail-value">{{ $branch->email }}</span>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                    <div class="document-logo">
                        @if ($branch->logo_path)
                            <img src="{{ asset('storage/'.$branch->logo_path) }}" alt="{{ $branch->name }} logo">
                        @else
                            <span class="document-logo-placeholder">{{ strtoupper(substr($branch->code, 0, 3)) }}</span>
                        @endif
                    </div>
                </header>

                @yield('document')

                @php
                    $branchSocialLinks = collect([
                        'Facebook' => $branch->facebook_url,
                        'Instagram' => $branch->instagram_url,
                        'TikTok' => $branch->tiktok_url,
                        'Messenger' => $branch->messenger_url,
                        'WhatsApp' => $branch->whatsapp_url,
                        'Viber' => $branch->viber_url,
                    ])->filter();
                @endphp
                @if ($branchSocialLinks->isNotEmpty())
                    <footer class="document-footer" aria-label="Branch social media links">
                        <div class="document-footer-details">
                            @foreach ($branchSocialLinks as $label => $url)
                                <div class="document-footer-detail">
                                    <span class="document-footer-detail-label">{{ $label }}</span>
                                    <span class="document-footer-detail-value">{{ $url }}</span>
                                </div>
                            @endforeach
                        </div>
                    </footer>
                @endif
            </div>
        </main>
    </body>
</html>
