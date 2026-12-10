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
                background: #f3f4f2;
                color: #1f2937;
                font-family: Arial, sans-serif;
            }

            .document-sheet {
                width: min(100% - 2rem, 8.5in);
                min-height: 10in;
                margin: 2rem auto;
                background: #fff;
                box-shadow: 0 12px 35px rgb(15 23 42 / 12%);
            }

            .document-brand-bar {
                height: 0.55rem;
                background: linear-gradient(90deg, #176b4d 0 76%, #d8a535 76% 100%);
            }

            .document-page-content {
                padding: 2rem 2.25rem 1.5rem;
            }

            .document-table {
                width: 100%;
                border-collapse: collapse;
            }

            .document-table th {
                background: #f3f6f2;
                color: #456154;
                font-size: 0.7rem;
                font-weight: 700;
                letter-spacing: 0.08em;
                padding: 0.65rem 0.55rem;
                text-align: left;
                text-transform: uppercase;
            }

            .document-table td {
                border-bottom: 1px solid #e5e9e5;
                padding: 0.7rem 0.55rem;
                vertical-align: top;
            }

            .document-total {
                background: #f7f5eb;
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
                    <div class="flex flex-col gap-1">
                        <p class="text-xl font-bold tracking-tight text-brand">{{ $branch->name }}</p>
                        @if ($branch->address)
                            <p class="text-sm text-muted">{{ $branch->address }}</p>
                        @endif
                        <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted">
                            @if ($branch->phone)
                                <span>{{ $branch->phone }}</span>
                            @endif
                            @if ($branch->email)
                                <span>{{ $branch->email }}</span>
                            @endif
                        </div>
                    </div>
                    <p class="text-right text-xs font-semibold tracking-[0.16em] text-muted">COCO CAVANA RESORT</p>
                </header>

                @yield('document')

                <footer class="mt-10 border-t border-border pt-4 text-center text-xs text-muted">
                    {{ $branch->name }}
                    @if ($branch->phone || $branch->email)
                        · Contact
                        {{ collect([$branch->phone, $branch->email])->filter()->implode(' · ') }}
                    @endif
                </footer>
            </div>
        </main>
    </body>
</html>
