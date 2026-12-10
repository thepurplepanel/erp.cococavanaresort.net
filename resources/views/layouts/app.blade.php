<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>{{ $title ?? config('app.name') }}</title>

        <script>
            try {
                const savedTheme = localStorage.getItem('theme');

                if (savedTheme === 'light' || savedTheme === 'dark') {
                    document.documentElement.dataset.theme = savedTheme;
                }
            } catch (error) {
                console.warn('Unable to read the saved theme preference.', error);
            }
        </script>
        @vite(['resources/css/app.css', 'resources/js/app.js', 'resources/css/panel.min.css'])

        @livewireStyles
        <link href="https://cdn.jsdelivr.net/npm/flowbite@5.0.0/dist/flowbite.min.css" rel="stylesheet" />
        <script src="https://cdn.jsdelivr.net/npm/flowbite@5.0.0/dist/flowbite.min.js"></script>

    </head>
    <body>
        <x-panel.sidebar />

        <div id="main">
            <x-panel.header :title="$title ?? null" />

            <main id="content">
                {{ $slot }}
            </main>
        </div>

        @livewireScripts
    </body>
</html>
