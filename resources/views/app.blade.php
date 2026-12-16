<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" style="color-scheme: light">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
        {{-- Always the light theme, whatever the phone or browser uses (owner's task of December 16). --}}
        <meta name="color-scheme" content="light">

        {{-- An old "system" / "dark" choice saved on this device becomes "light" before anything is drawn. --}}
        <script>
            (function() {
                document.documentElement.classList.remove('dark');
                try {
                    if (localStorage.getItem('appearance') !== 'light') {
                        localStorage.setItem('appearance', 'light');
                    }
                } catch (e) {}
                document.cookie = 'appearance=light;path=/;max-age=31536000;SameSite=Lax';
            })();
        </script>

        <style>
            html {
                background-color: oklch(1 0 0);
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/icons/icon-192.png">
        <link rel="manifest" href="/manifest.webmanifest">
        <meta name="theme-color" content="#0E7490">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="{{ config('app.name') }}">


        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
