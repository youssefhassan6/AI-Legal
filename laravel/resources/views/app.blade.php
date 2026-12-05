<!DOCTYPE html>
<html lang="ar" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ config('app.name', 'AI Legal Simulation') }}</title>

        {{-- The nonce comes from App\Http\Middleware\SecurityHeaders. Ziggy
             writes this manifest as an inline <script>, so without the nonce a
             script-src 'self' policy blocks it and every page loses routing. --}}
        @routes(nonce: Vite::cspNonce())
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="antialiased">
        @inertia
    </body>
</html>
